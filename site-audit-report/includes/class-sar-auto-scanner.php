<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SAR_Auto_Scanner {

	protected $max_pages;
	protected $max_posts;
	protected $pages   = array(); // Per-page scan results.
	protected $issues  = array(); // Flat list of detected issues.
	protected $tracking = array();
	protected $global_schema = array();
	protected $global_schema_cards = array();
	protected $home_url;
	protected $home_html = null;
	protected $home_headers = array();

	public function __construct( $max_pages = 100, $max_posts = 200 ) {
		$this->max_pages = max( 1, (int) $max_pages );
		$this->max_posts = max( 1, (int) $max_posts );
		$this->home_url  = home_url( '/' );
	}

	public function run() {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore
		}

		$urls = $this->collect_urls();

		foreach ( $urls as $post_id => $url ) {
			$page = $this->scan_page( $url, $post_id );
			if ( $page ) {
				$this->pages[] = $page;
			}
		}

		$this->detect_tracking();
		$this->detect_global_schema();
		$robots   = $this->check_robots();
		$sitemap  = $this->check_sitemap();
		$broken   = $this->check_broken_links();
		$indexing = $this->check_indexing();
		$ssl      = $this->check_ssl();

		return $this->build_report_data( $robots, $sitemap, $broken, $indexing, $ssl );
	}

	/* ---------------- Crawl ---------------- */

	protected function collect_urls() {
		$urls = array();

		foreach ( array( 'page' => $this->max_pages, 'post' => $this->max_posts ) as $post_type => $limit ) {
			$posts = get_posts(
				array(
					'post_type'      => $post_type,
					'post_status'    => 'publish',
					'posts_per_page' => $limit,
					'orderby'        => 'menu_order date',
					'order'          => 'ASC',
					'fields'         => 'ids',
				)
			);
			foreach ( $posts as $post_id ) {
				$permalink = get_permalink( $post_id );
				if ( $permalink ) {
					$urls[ $post_id ] = $permalink;
				}
			}
		}
		return $urls;
	}

	protected function dom( $html ) {
		$doc = new DOMDocument();
		libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();
		return $doc;
	}

	protected function scan_page( $url, $post_id ) {
		$start = microtime( true );
		$resp  = wp_remote_get(
			$url,
			array(
				'timeout'    => 15,
				'user-agent' => 'SiteAuditReportBot/1.0 (+WordPress)',
			)
		);
		$load_time = round( microtime( true ) - $start, 2 );

		$page = array(
			'post_id'    => $post_id,
			'post_type'  => get_post_type( $post_id ),
			'title_text' => get_the_title( $post_id ),
			'url'        => $url,
			'path'       => wp_parse_url( $url, PHP_URL_PATH ),
		);

		if ( is_wp_error( $resp ) ) {
			$this->add_issue( $page['title_text'], $url, __( 'Page failed to load: ', 'site-audit-report' ) . $resp->get_error_message(), 'critical', 'link_ux', __( 'Check server/DNS availability for this URL.', 'site-audit-report' ) );
			return array_merge( $page, $this->empty_page_result() );
		}

		$code = wp_remote_retrieve_response_code( $resp );
		if ( $code >= 400 ) {
			$this->add_issue( $page['title_text'], $url, sprintf( __( 'Page returned HTTP %d.', 'site-audit-report' ), $code ), 'critical', 'link_ux', __( 'Fix the broken page or add a redirect.', 'site-audit-report' ) );
			return array_merge( $page, $this->empty_page_result() );
		}

		$html    = wp_remote_retrieve_body( $resp );
		$headers = wp_remote_retrieve_headers( $resp );
		$doc     = $this->dom( $html );

		$title_tags   = $doc->getElementsByTagName( 'title' );
		$title        = $title_tags->length ? trim( $title_tags->item( 0 )->textContent ) : '';
		$meta_desc    = $this->get_description( $doc, $post_id );
		$canonical    = $this->get_link_href( $doc, 'canonical' );
		$og_title     = $this->get_meta_content( $doc, 'og:title', 'property' );
		$viewport     = $this->get_meta_content( $doc, 'viewport' );
		$twitter_card = $this->get_meta_content( $doc, 'twitter:card' );
		$hreflang     = $this->has_hreflang( $doc );
		$h1_count     = $doc->getElementsByTagName( 'h1' )->length;
		$schema_types = $this->extract_schema_types( $doc );
		$page_size_kb = round( strlen( $html ) / 1024, 1 );
		$encoding     = isset( $headers['content-encoding'] ) ? $headers['content-encoding'] : '';
		$compressed   = $encoding && ( false !== strpos( $encoding, 'gzip' ) || false !== strpos( $encoding, 'br' ) );

		$images      = $doc->getElementsByTagName( 'img' );
		$missing_alt = 0;
		foreach ( $images as $img ) {
			if ( '' === trim( $img->getAttribute( 'alt' ) ) ) {
				$missing_alt++;
			}
		}

		$internal_links = $this->extract_internal_links( $doc );

		// Link & UX issues.
		if ( ! $viewport ) {
			$this->add_issue( $page['title_text'], $url, __( 'No mobile viewport meta tag found.', 'site-audit-report' ), 'medium', 'link_ux', __( 'Add <meta name="viewport" content="width=device-width, initial-scale=1"> to the page head.', 'site-audit-report' ) );
		}
		if ( 0 === $h1_count ) {
			$this->add_issue( $page['title_text'], $url, __( 'No H1 heading found.', 'site-audit-report' ), 'medium', 'link_ux', __( 'Add one clear H1 heading to the page.', 'site-audit-report' ) );
		} elseif ( $h1_count > 1 ) {
			$this->add_issue( $page['title_text'], $url, sprintf( __( '%d H1 headings found (should be 1).', 'site-audit-report' ), $h1_count ), 'low', 'link_ux', __( 'Reduce to a single H1; demote the others to H2/H3.', 'site-audit-report' ) );
		}
		if ( $missing_alt > 0 ) {
			$this->add_issue( $page['title_text'], $url, sprintf( __( '%d image(s) missing alt text.', 'site-audit-report' ), $missing_alt ), 'low', 'link_ux', __( 'Add descriptive alt text to every image.', 'site-audit-report' ) );
		}

		// Performance issues.
		if ( $load_time > 3 ) {
			$this->add_issue( $page['title_text'], $url, sprintf( __( 'Slow response time: %ss.', 'site-audit-report' ), $load_time ), 'high', 'performance', __( 'Enable caching or investigate slow server/database response.', 'site-audit-report' ) );
		} elseif ( $load_time > 1.5 ) {
			$this->add_issue( $page['title_text'], $url, sprintf( __( 'Response time could be faster: %ss.', 'site-audit-report' ), $load_time ), 'low', 'performance', __( 'Consider a caching plugin or CDN.', 'site-audit-report' ) );
		}
		if ( ! $compressed ) {
			$this->add_issue( $page['title_text'], $url, __( 'No gzip/brotli compression detected.', 'site-audit-report' ), 'low', 'performance', __( 'Enable gzip/brotli compression at the server or CDN level.', 'site-audit-report' ) );
		}
		if ( $page_size_kb > 1500 ) {
			$this->add_issue( $page['title_text'], $url, sprintf( __( 'Large page weight: %sKB.', 'site-audit-report' ), $page_size_kb ), 'medium', 'performance', __( 'Compress/resize images and defer non-critical scripts.', 'site-audit-report' ) );
		}

		// SEO issues (used for stats/recommendations, not shown in link_ux/performance tables).
		if ( ! $title ) {
			$this->add_issue( $page['title_text'], $url, __( 'Missing title tag.', 'site-audit-report' ), 'high', 'seo', __( 'Add a unique, descriptive title tag.', 'site-audit-report' ) );
		}
		if ( ! $meta_desc ) {
			$this->add_issue( $page['title_text'], $url, __( 'Missing meta description.', 'site-audit-report' ), 'medium', 'seo', __( 'Write a unique 50-160 character meta description.', 'site-audit-report' ) );
		}
		if ( ! $canonical ) {
			$this->add_issue( $page['title_text'], $url, __( 'Missing canonical tag.', 'site-audit-report' ), 'medium', 'seo', __( 'Add a self-referencing rel=canonical link tag.', 'site-audit-report' ) );
		}
		if ( ! $og_title ) {
			$this->add_issue( $page['title_text'], $url, __( 'Missing Open Graph tags.', 'site-audit-report' ), 'medium', 'seo', __( 'Add og:title, og:description, and og:image tags.', 'site-audit-report' ) );
		}

		return array_merge(
			$page,
			array(
				'title'          => $title,
				'meta_desc'      => $meta_desc,
				'canonical'      => (bool) $canonical,
				'og'             => (bool) $og_title,
				'viewport'       => (bool) $viewport,
				'twitter_card'   => (bool) $twitter_card,
				'hreflang'       => $hreflang,
				'h1_count'       => $h1_count,
				'missing_alt'    => $missing_alt,
				'schema_types'   => $schema_types,
				'load_time'      => $load_time,
				'page_size_kb'   => $page_size_kb,
				'compressed'     => $compressed,
				'internal_links' => $internal_links,
				'focus_keyword'  => $this->get_focus_keyword( $post_id ),
				'is_legal'       => $this->is_legal_page( $page['path'] ),
			)
		);
	}

	protected function empty_page_result() {
		return array(
			'title'          => '',
			'meta_desc'      => '',
			'canonical'      => false,
			'og'             => false,
			'viewport'       => false,
			'twitter_card'   => false,
			'hreflang'       => false,
			'h1_count'       => 0,
			'missing_alt'    => 0,
			'schema_types'   => array(),
			'load_time'      => 0,
			'page_size_kb'   => 0,
			'compressed'     => false,
			'internal_links' => array(),
			'focus_keyword'  => '',
			'is_legal'       => false,
		);
	}

	protected function is_legal_page( $path ) {
		$path = trim( (string) $path, '/' );
		$segments = $path ? explode( '/', $path ) : array();
		$last = $segments ? strtolower( end( $segments ) ) : '';
		return in_array( $last, array( 'privacy-policy', 'privacy', 'terms-and-conditions', 'terms', 'terms-of-service' ), true );
	}

	protected function get_focus_keyword( $post_id ) {
		$yoast = get_post_meta( $post_id, '_yoast_wpseo_focuskw', true );
		if ( $yoast ) {
			return $yoast;
		}
		$rankmath = get_post_meta( $post_id, 'rank_math_focus_keyword', true );
		if ( $rankmath ) {
			return $rankmath;
		}
		return '';
	}

	protected function add_issue( $page_title, $url, $message, $severity, $category = 'general', $fix = '' ) {
		$this->issues[] = array(
			'page'     => $page_title,
			'url'      => $url,
			'message'  => $message,
			'severity' => $severity,
			'category' => $category,
			'fix'      => $fix,
		);
	}

	/* ---------------- Helpers ---------------- */

	protected function get_meta_content( DOMDocument $doc, $name, $attr = 'name' ) {
		foreach ( $doc->getElementsByTagName( 'meta' ) as $meta ) {
			if ( strtolower( $meta->getAttribute( $attr ) ) === strtolower( $name ) ) {
				return trim( $meta->getAttribute( 'content' ) );
			}
		}
		return '';
	}

	/**
	 * Meta description with fallbacks: standard meta tag -> Open Graph -> Twitter card -> post excerpt.
	 * Many SEO setups only populate one of these, so checking just <meta name="description">
	 * alone under-reports pages that actually have a usable description.
	 */
	protected function get_description( DOMDocument $doc, $post_id ) {
		$desc = $this->get_meta_content( $doc, 'description' );
		if ( $desc ) {
			return $desc;
		}
		$desc = $this->get_meta_content( $doc, 'og:description', 'property' );
		if ( $desc ) {
			return $desc;
		}
		$desc = $this->get_meta_content( $doc, 'twitter:description' );
		if ( $desc ) {
			return $desc;
		}
		if ( $post_id ) {
			global $post;
			$original_post = $post;
			$post          = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			setup_postdata( $post );
			$excerpt = get_the_excerpt( $post_id );
			wp_reset_postdata();
			$post = $original_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			if ( $excerpt ) {
				return wp_strip_all_tags( $excerpt );
			}
		}
		return '';
	}

	protected function get_link_href( DOMDocument $doc, $rel ) {
		foreach ( $doc->getElementsByTagName( 'link' ) as $link ) {
			if ( strtolower( $link->getAttribute( 'rel' ) ) === strtolower( $rel ) ) {
				return $link->getAttribute( 'href' );
			}
		}
		return '';
	}

	protected function has_hreflang( DOMDocument $doc ) {
		foreach ( $doc->getElementsByTagName( 'link' ) as $link ) {
			if ( 'alternate' === strtolower( $link->getAttribute( 'rel' ) ) && $link->getAttribute( 'hreflang' ) ) {
				return true;
			}
		}
		return false;
	}

	protected function extract_schema_types( DOMDocument $doc ) {
		$types = array();
		foreach ( $doc->getElementsByTagName( 'script' ) as $script ) {
			if ( 'application/ld+json' !== strtolower( $script->getAttribute( 'type' ) ) ) {
				continue;
			}
			$json = json_decode( $script->textContent, true );
			if ( ! $json ) {
				continue;
			}
			$items = isset( $json['@graph'] ) ? $json['@graph'] : array( $json );
			foreach ( $items as $item ) {
				if ( isset( $item['@type'] ) ) {
					foreach ( (array) $item['@type'] as $single ) {
						$types[] = $single;
					}
				}
			}
		}
		return array_unique( $types );
	}

	protected function extract_internal_links( DOMDocument $doc ) {
		$links = array();
		$host  = wp_parse_url( $this->home_url, PHP_URL_HOST );
		foreach ( $doc->getElementsByTagName( 'a' ) as $a ) {
			$href = $a->getAttribute( 'href' );
			if ( ! $href || 0 === strpos( $href, '#' ) || 0 === strpos( $href, 'mailto:' ) || 0 === strpos( $href, 'tel:' ) ) {
				continue;
			}
			$abs = $href;
			if ( 0 === strpos( $href, '/' ) ) {
				$abs = untrailingslashit( $this->home_url ) . $href;
			}
			$link_host = wp_parse_url( $abs, PHP_URL_HOST );
			if ( $link_host === $host ) {
				$links[] = $abs;
			}
		}
		return array_unique( $links );
	}

	protected function get_home_html() {
		if ( null === $this->home_html ) {
			$resp = wp_remote_get( $this->home_url, array( 'timeout' => 15, 'user-agent' => 'SiteAuditReportBot/1.0' ) );
			$this->home_html    = is_wp_error( $resp ) ? '' : wp_remote_retrieve_body( $resp );
			$this->home_headers = is_wp_error( $resp ) ? array() : wp_remote_retrieve_headers( $resp );
		}
		return $this->home_html;
	}

	protected function get_home_headers() {
		$this->get_home_html(); // Ensures headers are populated too.
		return $this->home_headers;
	}

	protected function detect_web_server() {
		$headers = $this->get_home_headers();
		$server  = '';
		if ( $headers && isset( $headers['server'] ) ) {
			$server = $headers['server'];
		}
		return $server ? $server : __( 'Not disclosed by server headers', 'site-audit-report' );
	}

	protected function detect_fonts() {
		$html = $this->get_home_html();
		if ( $html && preg_match( '/fonts\.googleapis\.com\/css2?\?family=([^"\'&]+)/i', $html, $m ) ) {
			$families = array_map(
				function ( $f ) {
					return str_replace( '+', ' ', explode( ':', $f )[0] );
				},
				explode( '|', urldecode( $m[1] ) )
			);
			return implode( ', ', array_unique( $families ) ) . ' (Google Fonts)';
		}
		if ( $html && false !== strpos( $html, 'fonts.gstatic.com' ) ) {
			return __( 'Google Fonts detected (self-hosted or preconnected)', 'site-audit-report' );
		}
		return __( 'No external font service detected — likely system/theme fonts', 'site-audit-report' );
	}

	protected function detect_caching() {
		$html = $this->get_home_html();
		if ( ! $html ) {
			return __( 'Not detected', 'site-audit-report' );
		}
		$signatures = array(
			'/wp-super-cache|WP Super Cache/i'        => 'WP Super Cache',
			'/w3-total-cache|W3 Total Cache/i'         => 'W3 Total Cache',
			'/wp-rocket|Performance optimized by WP Rocket/i' => 'WP Rocket',
			'/litespeed|LiteSpeed Cache/i'              => 'LiteSpeed Cache',
			'/wp-fastest-cache|Fastest Cache/i'         => 'WP Fastest Cache',
			'/autoptimize/i'                            => 'Autoptimize',
			'/sg-cachepress|SiteGround Optimizer/i'     => 'SiteGround Optimizer',
		);
		foreach ( $signatures as $pattern => $name ) {
			if ( preg_match( $pattern, $html ) ) {
				return $name;
			}
		}
		$headers = $this->get_home_headers();
		if ( $headers && isset( $headers['x-litespeed-cache'] ) ) {
			return 'LiteSpeed Cache';
		}
		return __( 'Not detected', 'site-audit-report' );
	}

	protected function detect_cdn() {
		$headers = $this->get_home_headers();
		if ( ! $headers ) {
			return __( 'Not detected', 'site-audit-report' );
		}
		if ( isset( $headers['cf-ray'] ) || isset( $headers['cf-cache-status'] ) ) {
			return 'Cloudflare';
		}
		if ( isset( $headers['x-served-by'] ) && false !== stripos( $headers['x-served-by'], 'fastly' ) ) {
			return 'Fastly';
		}
		if ( isset( $headers['server'] ) && false !== stripos( $headers['server'], 'cloudflare' ) ) {
			return 'Cloudflare';
		}
		return __( 'Not detected', 'site-audit-report' );
	}

	protected function detect_form_plugin() {
		$html = $this->get_home_html();
		if ( ! $html ) {
			return __( 'Not detected on homepage', 'site-audit-report' );
		}
		$signatures = array(
			'/wpcf7|contact-form-7/i'      => 'Contact Form 7',
			'/wpforms-form/i'              => 'WPForms',
			'/gform_wrapper|gravityform/i' => 'Gravity Forms',
			'/nf-form-cont|ninja-forms/i'  => 'Ninja Forms',
			'/fluentform/i'                => 'Fluent Forms',
			'/elementor-form/i'            => 'Elementor Forms',
			'/hsforms\.net|hs-form/i'      => 'HubSpot Forms',
			'/leadconnectorhq\.com/i'      => 'GoHighLevel (embedded)',
		);
		foreach ( $signatures as $pattern => $name ) {
			if ( preg_match( $pattern, $html ) ) {
				return $name;
			}
		}
		return __( 'Not detected on homepage (may only appear on a contact page)', 'site-audit-report' );
	}

	protected function detect_tracking() {
		$signatures = array(
			'Google Tag Manager' => array( 'pattern' => '/googletagmanager\.com\/gtm\.js\?id=([A-Z0-9\-]+)/i', 'source' => 'googletagmanager.com/gtm.js' ),
			'Google Analytics'   => array( 'pattern' => '/gtag\/js\?id=(G-[A-Z0-9]+)/i', 'source' => 'googletagmanager.com/gtag/js' ),
			'Facebook Pixel'     => array( 'pattern' => '/connect\.facebook\.net\/[^"\']+/i', 'source' => 'connect.facebook.net' ),
			'Hotjar'             => array( 'pattern' => '/static\.hotjar\.com/i', 'source' => 'static.hotjar.com' ),
			'HubSpot'            => array( 'pattern' => '/js\.hs-scripts\.com\/(\d+)/i', 'source' => 'js.hs-scripts.com' ),
			'Tawk.to Chat'       => array( 'pattern' => '/embed\.tawk\.to\/([a-zA-Z0-9]+)/i', 'source' => 'embed.tawk.to' ),
			'Intercom'           => array( 'pattern' => '/widget\.intercom\.io/i', 'source' => 'widget.intercom.io' ),
			'Drift Chat'         => array( 'pattern' => '/js\.driftt\.com/i', 'source' => 'js.driftt.com' ),
			'LinkedIn Insight'   => array( 'pattern' => '/snap\.licdn\.com\/li\.lms-analytics/i', 'source' => 'snap.licdn.com' ),
		);

		$html = $this->get_home_html();

		foreach ( $signatures as $tool => $sig ) {
			$matched = $html && preg_match( $sig['pattern'], $html, $m );
			$this->tracking[] = array(
				'tool'   => $tool,
				'id'     => ( $matched && isset( $m[1] ) ) ? $m[1] : '—',
				'source' => $sig['source'],
				'active' => (bool) $matched,
			);
		}
	}

	protected function detect_global_schema() {
		$html = $this->get_home_html();
		if ( ! $html ) {
			return;
		}
		$doc = $this->dom( $html );

		foreach ( $doc->getElementsByTagName( 'script' ) as $script ) {
			if ( 'application/ld+json' !== strtolower( $script->getAttribute( 'type' ) ) ) {
				continue;
			}
			$json = json_decode( $script->textContent, true );
			if ( ! $json ) {
				continue;
			}
			$items = isset( $json['@graph'] ) ? $json['@graph'] : array( $json );
			foreach ( $items as $item ) {
				if ( ! is_array( $item ) || empty( $item['@type'] ) ) {
					continue;
				}
				$type_label = is_array( $item['@type'] ) ? implode( ' / ', $item['@type'] ) : $item['@type'];

				$props = array();
				foreach ( $item as $key => $value ) {
					if ( in_array( $key, array( '@context', '@type', '@id' ), true ) ) {
						continue;
					}
					if ( 'address' === $key && is_array( $value ) ) {
						$addr_parts = array_filter(
							array(
								isset( $value['streetAddress'] ) ? $value['streetAddress'] : '',
								isset( $value['addressLocality'] ) ? $value['addressLocality'] : '',
								isset( $value['postalCode'] ) ? $value['postalCode'] : '',
							)
						);
						if ( $addr_parts ) {
							$props['address'] = implode( ', ', $addr_parts );
						}
						continue;
					}
					if ( is_array( $value ) ) {
						$flat = array();
						foreach ( $value as $v ) {
							if ( is_string( $v ) ) {
								$flat[] = $v;
							} elseif ( is_array( $v ) && isset( $v['name'] ) ) {
								$flat[] = $v['name'];
							}
						}
						if ( $flat ) {
							$props[ $key ] = implode( ', ', $flat );
						}
						continue;
					}
					if ( is_string( $value ) || is_numeric( $value ) ) {
						$props[ $key ] = (string) $value;
					}
				}

				$this->global_schema_cards[] = array(
					'type'       => $type_label,
					'properties' => $props,
				);

				// Keep a flat merge too (used for the simple Schema table's "Global" row).
				foreach ( $props as $k => $v ) {
					if ( ! isset( $this->global_schema[ $k ] ) ) {
						$this->global_schema[ $k ] = $v;
					}
				}
			}
		}
	}

	protected function check_indexing() {
		$html = $this->get_home_html();
		$doc  = $this->dom( $html );
		$robots_meta = strtolower( $this->get_meta_content( $doc, 'robots' ) );
		$blocked = false !== strpos( $robots_meta, 'noindex' );
		return array(
			'blocked' => $blocked,
			'value'   => $robots_meta ? $robots_meta : __( 'not set (defaults to indexable)', 'site-audit-report' ),
		);
	}

	protected function check_ssl() {
		return 0 === strpos( $this->home_url, 'https://' );
	}

	protected function check_robots() {
		$resp = wp_remote_get( untrailingslashit( $this->home_url ) . '/robots.txt', array( 'timeout' => 10 ) );
		if ( is_wp_error( $resp ) || 200 !== wp_remote_retrieve_response_code( $resp ) ) {
			return array(
				'found'   => false,
				'summary' => __( 'Not found', 'site-audit-report' ),
			);
		}
		$body           = wp_remote_retrieve_body( $resp );
		$disallow_count = preg_match_all( '/^Disallow:\s*(\S+)/mi', $body, $m );
		$summary        = $disallow_count > 0
			? sprintf( _n( 'Found — %d disallow rule', 'Found — %d disallow rules', $disallow_count, 'site-audit-report' ), $disallow_count )
			: __( 'Found — allow all', 'site-audit-report' );
		return array(
			'found'   => true,
			'summary' => $summary,
		);
	}

	protected function check_sitemap() {
		foreach ( array( '/sitemap.xml', '/sitemap_index.xml', '/wp-sitemap.xml' ) as $path ) {
			$url  = untrailingslashit( $this->home_url ) . $path;
			$resp = wp_remote_get( $url, array( 'timeout' => 10 ) );
			if ( ! is_wp_error( $resp ) && 200 === wp_remote_retrieve_response_code( $resp ) ) {
				$body = wp_remote_retrieve_body( $resp );
				$url_count = preg_match_all( '/<loc>/i', $body );
				return array(
					'found' => true,
					'url'   => $url,
					'count' => $url_count,
				);
			}
		}
		return array(
			'found' => false,
			'url'   => '',
			'count' => 0,
		);
	}

	protected function check_broken_links() {
		$all_links = array();
		foreach ( $this->pages as $page ) {
			if ( ! empty( $page['internal_links'] ) ) {
				$all_links = array_merge( $all_links, $page['internal_links'] );
			}
		}
		$all_links = array_slice( array_unique( $all_links ), 0, 80 );

		$broken = array();
		foreach ( $all_links as $link ) {
			$resp = wp_remote_get(
				$link,
				array(
					'timeout'    => 8,
					'redirection'=> 3,
					'user-agent' => 'SiteAuditReportBot/1.0',
				)
			);
			if ( is_wp_error( $resp ) ) {
				continue;
			}
			$code = wp_remote_retrieve_response_code( $resp );
			if ( $code >= 400 ) {
				$broken[] = array(
					'url'  => $link,
					'code' => $code,
				);
			}
		}
		foreach ( $broken as $b ) {
			$this->add_issue( __( 'Site-wide', 'site-audit-report' ), $b['url'], sprintf( __( 'Broken internal link (HTTP %d).', 'site-audit-report' ), $b['code'] ), 'high', 'link_ux', __( 'Fix or remove the broken link.', 'site-audit-report' ) );
		}
		return $broken;
	}

	/* ---------------- Grouping & report assembly ---------------- */

	protected function group_name( $path ) {
		$path     = trim( (string) $path, '/' );
		$segments = $path ? explode( '/', $path ) : array();

		if ( empty( $segments ) ) {
			return __( 'Core Pages', 'site-audit-report' );
		}

		$first = strtolower( $segments[0] );

		if ( in_array( $first, array( 'service', 'services' ), true ) ) {
			return __( 'Services Pages', 'site-audit-report' );
		}
		if ( in_array( $first, array( 'service-areas', 'location', 'locations', 'areas' ), true ) ) {
			return __( 'Location Pages', 'site-audit-report' );
		}
		if ( count( $segments ) <= 1 ) {
			return __( 'Core Pages', 'site-audit-report' );
		}
		return __( 'Other Pages', 'site-audit-report' );
	}

	protected function build_report_data( $robots, $sitemap, $broken, $indexing, $ssl ) {
		$total          = count( $this->pages );
		$total_pages    = count( array_filter( $this->pages, function ( $p ) { return 'page' === $p['post_type']; } ) );
		$total_posts    = count( array_filter( $this->pages, function ( $p ) { return 'post' === $p['post_type']; } ) );
		$with_schema    = 0;
		$with_og        = 0;
		$with_canonical = 0;
		$with_compression = 0;

		foreach ( $this->pages as $p ) {
			if ( ! empty( $p['schema_types'] ) ) {
				$with_schema++;
			}
			if ( ! empty( $p['og'] ) ) {
				$with_og++;
			}
			if ( ! empty( $p['canonical'] ) ) {
				$with_canonical++;
			}
			if ( ! empty( $p['compressed'] ) ) {
				$with_compression++;
			}
		}

		// Cross-page duplicate detection (used by both Launch Status and Gaps sections).
		$title_map = array();
		$desc_map  = array();
		foreach ( $this->pages as $p ) {
			if ( $p['title'] ) {
				$title_map[ strtolower( trim( $p['title'] ) ) ][] = $p['title_text'];
			}
			if ( $p['meta_desc'] ) {
				$desc_map[ strtolower( trim( $p['meta_desc'] ) ) ][] = $p['title_text'];
			}
		}
		$duplicate_title_groups = array_filter( $title_map, function ( $g ) { return count( $g ) > 1; } );
		$duplicate_desc_groups  = array_filter( $desc_map, function ( $g ) { return count( $g ) > 1; } );

		$stats = array(
			array( 'icon' => 'file', 'value' => (string) $total_pages, 'label' => __( 'TOTAL PAGES', 'site-audit-report' ) ),
			array( 'icon' => 'file', 'value' => (string) $total_posts, 'label' => __( 'TOTAL POSTS', 'site-audit-report' ) ),
			array( 'icon' => 'search', 'value' => "{$with_schema}/{$total}", 'label' => __( 'PAGES WITH SCHEMA', 'site-audit-report' ) ),
			array( 'icon' => 'globe', 'value' => "{$with_og}/{$total}", 'label' => __( 'PAGES WITH OG TAGS', 'site-audit-report' ) ),
			array( 'icon' => 'check', 'value' => "{$with_canonical}/{$total}", 'label' => __( 'CANONICAL TAGS', 'site-audit-report' ) ),
		);

		// Rich, type-aware highlight lines (good/warn/bad).
		$high_count = count( array_filter( $this->issues, function ( $i ) { return in_array( $i['severity'], array( 'critical', 'high' ), true ); } ) );
		$highlights = array();
		$highlights[] = array(
			'type' => 'good',
			'text' => sprintf( __( '%1$d pages and %2$d posts scanned successfully.', 'site-audit-report' ), $total_pages, $total_posts ),
		);
		$highlights[] = array(
			'type' => $ssl ? 'good' : 'bad',
			'text' => $ssl ? __( 'Site is served over HTTPS.', 'site-audit-report' ) : __( 'Site is NOT served over HTTPS — this affects SEO and trust.', 'site-audit-report' ),
		);
		if ( $total > 0 ) {
			$pct = round( ( $with_og + $with_canonical + $with_schema ) / ( $total * 3 ) * 100 );
			$highlights[] = array(
				'type' => $pct >= 90 ? 'good' : ( $pct >= 60 ? 'warn' : 'bad' ),
				'text' => sprintf( __( '%1$d%% average coverage across OG tags, canonical URLs, and structured data.', 'site-audit-report' ), $pct ),
			);
		}
		$highlights[] = array(
			'type' => 0 === $high_count ? 'good' : 'bad',
			'text' => 0 === $high_count
				? __( 'No high-severity issues detected in this scan.', 'site-audit-report' )
				: sprintf( _n( '%d high-severity issue requires attention.', '%d high-severity issues require attention.', $high_count, 'site-audit-report' ), $high_count ),
		);
		if ( ! empty( $broken ) ) {
			$highlights[] = array(
				'type' => 'bad',
				'text' => sprintf( _n( '%d broken internal link found.', '%d broken internal links found.', count( $broken ), 'site-audit-report' ), count( $broken ) ),
			);
		}
		if ( $duplicate_title_groups ) {
			$highlights[] = array(
				'type' => 'warn',
				'text' => sprintf( _n( '%d duplicate title tag group found across pages.', '%d duplicate title tag groups found across pages.', count( $duplicate_title_groups ), 'site-audit-report' ), count( $duplicate_title_groups ) ),
			);
		}
		if ( $indexing['blocked'] ) {
			$highlights[] = array(
				'type' => 'bad',
				'text' => __( 'Homepage has a noindex directive — the site may be blocked from search engines.', 'site-audit-report' ),
			);
		}

		$sections = array();

		$row_for_fix_table = function ( $issue, $i ) {
			return array(
				(string) ( $i + 1 ),
				$issue['page'],
				$issue['message'],
				$issue['fix'] ? $issue['fix'] : '—',
				'Needs Fix',
			);
		};

		// 1. LAUNCH CHECKLIST — comprehensive, automated site health checklist.
		$with_viewport = count( array_filter( $this->pages, function ( $p ) { return ! empty( $p['viewport'] ); } ) );
		$with_h1_ok    = count( array_filter( $this->pages, function ( $p ) { return 1 === (int) $p['h1_count']; } ) );
		$total_missing_alt = array_sum( array_map( function ( $p ) { return (int) $p['missing_alt']; }, $this->pages ) );
		$avg_load_time = $total > 0 ? round( array_sum( array_map( function ( $p ) { return (float) $p['load_time']; }, $this->pages ) ) / $total, 2 ) : 0;
		$avg_page_kb   = $total > 0 ? round( array_sum( array_map( function ( $p ) { return (float) $p['page_size_kb']; }, $this->pages ) ) / $total, 1 ) : 0;
		$pages_with_title_ck = count( array_filter( $this->pages, function ( $p ) { return '' !== $p['title']; } ) );
		$pages_with_desc_ck  = count( array_filter( $this->pages, function ( $p ) { return '' !== $p['meta_desc']; } ) );

		$checklist = array();
		$checklist[] = array( 'status' => $ssl ? 'good' : 'bad', 'text' => $ssl ? sprintf( __( 'Site live at %s with valid SSL', 'site-audit-report' ), untrailingslashit( $this->home_url ) ) : sprintf( __( 'Site live at %s — SSL NOT active', 'site-audit-report' ), untrailingslashit( $this->home_url ) ) );
		$checklist[] = array( 'status' => $robots['found'] ? 'good' : 'bad', 'text' => $robots['found'] ? sprintf( __( 'robots.txt present (%s)', 'site-audit-report' ), $robots['summary'] ) : __( 'robots.txt not found', 'site-audit-report' ) );
		$checklist[] = array( 'status' => $sitemap['found'] ? 'good' : 'bad', 'text' => $sitemap['found'] ? sprintf( __( 'sitemap.xml present — %d URLs', 'site-audit-report' ), $sitemap['count'] ) : __( 'No XML sitemap found', 'site-audit-report' ) );
		$checklist[] = array( 'status' => $indexing['blocked'] ? 'bad' : 'good', 'text' => $indexing['blocked'] ? __( 'Homepage is set to noindex — site is blocked from search engines', 'site-audit-report' ) : __( 'Site is indexable (no sitewide noindex directive)', 'site-audit-report' ) );
		$active_trackers_ck = array_values( array_filter( $this->tracking, function ( $t ) { return $t['active']; } ) );
		if ( $active_trackers_ck ) {
			foreach ( $active_trackers_ck as $t ) {
				$checklist[] = array( 'status' => 'good', 'text' => sprintf( __( '%1$s installed (%2$s)', 'site-audit-report' ), $t['tool'], $t['id'] ) );
			}
		} else {
			$checklist[] = array( 'status' => 'warn', 'text' => __( 'No tracking/analytics scripts detected', 'site-audit-report' ) );
		}
		if ( $this->global_schema_cards ) {
			$checklist[] = array( 'status' => 'good', 'text' => sprintf( __( '%s JSON-LD present site-wide', 'site-audit-report' ), implode( ' + ', array_unique( array_map( function ( $c ) { return $c['type']; }, $this->global_schema_cards ) ) ) ) );
		} else {
			$checklist[] = array( 'status' => 'warn', 'text' => __( 'No global LocalBusiness/Organization schema detected', 'site-audit-report' ) );
		}
		$checklist[] = array( 'status' => $with_canonical === $total ? 'good' : 'warn', 'text' => $with_canonical === $total ? __( 'Canonical tags on all pages', 'site-audit-report' ) : sprintf( __( 'Canonical tags on %1$d/%2$d pages', 'site-audit-report' ), $with_canonical, $total ) );
		$checklist[] = array( 'status' => $with_schema === $total ? 'good' : 'warn', 'text' => $with_schema === $total ? __( 'Page-level schema on all pages', 'site-audit-report' ) : sprintf( __( 'Page-level schema on %1$d/%2$d pages', 'site-audit-report' ), $with_schema, $total ) );
		$checklist[] = array( 'status' => $with_og === $total ? 'good' : 'warn', 'text' => $with_og === $total ? __( 'Open Graph metadata on all pages', 'site-audit-report' ) : sprintf( __( 'Open Graph metadata on %1$d/%2$d pages', 'site-audit-report' ), $with_og, $total ) );
		$checklist[] = array( 'status' => $pages_with_title_ck === $total ? 'good' : 'warn', 'text' => $pages_with_title_ck === $total ? __( 'Title tags on all pages', 'site-audit-report' ) : sprintf( __( 'Title tags missing on %d page(s)', 'site-audit-report' ), $total - $pages_with_title_ck ) );
		$checklist[] = array( 'status' => $pages_with_desc_ck === $total ? 'good' : 'warn', 'text' => $pages_with_desc_ck === $total ? __( 'Meta descriptions on all pages', 'site-audit-report' ) : sprintf( __( 'Meta descriptions missing on %d page(s)', 'site-audit-report' ), $total - $pages_with_desc_ck ) );
		$checklist[] = array( 'status' => $with_h1_ok === $total ? 'good' : 'warn', 'text' => $with_h1_ok === $total ? __( 'Exactly one H1 on every page', 'site-audit-report' ) : sprintf( __( 'H1 heading issues on %d page(s)', 'site-audit-report' ), $total - $with_h1_ok ) );
		$checklist[] = array( 'status' => 0 === $total_missing_alt ? 'good' : 'warn', 'text' => 0 === $total_missing_alt ? __( 'All images have alt text', 'site-audit-report' ) : sprintf( __( '%d image(s) missing alt text', 'site-audit-report' ), $total_missing_alt ) );
		$checklist[] = array( 'status' => empty( $broken ) ? 'good' : 'bad', 'text' => empty( $broken ) ? __( 'No broken internal links found', 'site-audit-report' ) : sprintf( _n( '%d broken internal link found', '%d broken internal links found', count( $broken ), 'site-audit-report' ), count( $broken ) ) );
		$checklist[] = array( 'status' => empty( $duplicate_title_groups ) ? 'good' : 'warn', 'text' => empty( $duplicate_title_groups ) ? __( 'No duplicate title tags found', 'site-audit-report' ) : sprintf( _n( '%d group of pages share a duplicate title', '%d groups of pages share duplicate titles', count( $duplicate_title_groups ), 'site-audit-report' ), count( $duplicate_title_groups ) ) );
		$checklist[] = array( 'status' => empty( $duplicate_desc_groups ) ? 'good' : 'warn', 'text' => empty( $duplicate_desc_groups ) ? __( 'No duplicate meta descriptions found', 'site-audit-report' ) : sprintf( _n( '%d group of pages share a duplicate description', '%d groups of pages share duplicate descriptions', count( $duplicate_desc_groups ), 'site-audit-report' ), count( $duplicate_desc_groups ) ) );
		$checklist[] = array( 'status' => ( $total > 0 && $with_compression === $total ) ? 'good' : 'warn', 'text' => sprintf( __( 'Compression (gzip/brotli) active on %1$d/%2$d pages', 'site-audit-report' ), $with_compression, $total ) );
		$checklist[] = array( 'status' => $avg_page_kb <= 1500 ? 'good' : 'warn', 'text' => sprintf( __( 'Average page weight: %s KB', 'site-audit-report' ), $avg_page_kb ) );
		$checklist[] = array( 'status' => $avg_load_time <= 1.5 ? 'good' : ( $avg_load_time <= 3 ? 'warn' : 'bad' ), 'text' => sprintf( __( 'Average response time: %ss', 'site-audit-report' ), $avg_load_time ) );
		$checklist[] = array( 'status' => has_site_icon() ? 'good' : 'warn', 'text' => has_site_icon() ? __( 'Favicon configured', 'site-audit-report' ) : __( 'No favicon set', 'site-audit-report' ) );

		$sections[] = array(
			'type'        => 'checklist',
			'icon'        => 'flag',
			'title'       => __( 'LAUNCH CHECKLIST', 'site-audit-report' ),
			'description' => __( 'Comprehensive automated health checklist from the latest scan.', 'site-audit-report' ),
			'items'       => $checklist,
		);

		// 2. SITE IDENTITY — derived from LocalBusiness/Organization + Person schema, if present.
		$identity_rows = array();
		foreach ( $this->global_schema_cards as $card ) {
			$is_business = false !== stripos( $card['type'], 'LocalBusiness' ) || false !== stripos( $card['type'], 'Organization' );
			$is_person   = false !== stripos( $card['type'], 'Person' );
			$props       = $card['properties'];

			if ( $is_business ) {
				if ( ! empty( $props['name'] ) ) {
					$identity_rows[] = array( 'key' => __( 'Brand', 'site-audit-report' ), 'value' => $props['name'] );
				}
				if ( ! empty( $props['telephone'] ) ) {
					$identity_rows[] = array( 'key' => __( 'Phone', 'site-audit-report' ), 'value' => $props['telephone'] );
				}
				if ( ! empty( $props['email'] ) ) {
					$identity_rows[] = array( 'key' => __( 'Email', 'site-audit-report' ), 'value' => $props['email'] );
				}
				if ( ! empty( $props['address'] ) ) {
					$identity_rows[] = array( 'key' => __( 'Address', 'site-audit-report' ), 'value' => $props['address'] );
				}
			}
			if ( $is_person && ! empty( $props['name'] ) ) {
				$role  = ! empty( $props['jobTitle'] ) ? ' — ' . $props['jobTitle'] : '';
				$identity_rows[] = array( 'key' => __( 'Contact Person', 'site-audit-report' ), 'value' => $props['name'] . $role );
			}
			if ( ! empty( $props['sameAs'] ) ) {
				$links = is_array( $props['sameAs'] ) ? $props['sameAs'] : array_map( 'trim', explode( ',', $props['sameAs'] ) );
				foreach ( $links as $link ) {
					$label = __( 'Social', 'site-audit-report' );
					if ( false !== stripos( $link, 'facebook.com' ) ) {
						$label = 'Facebook';
					} elseif ( false !== stripos( $link, 'instagram.com' ) ) {
						$label = 'Instagram';
					} elseif ( false !== stripos( $link, 'youtube.com' ) ) {
						$label = 'YouTube';
					} elseif ( false !== stripos( $link, 'linkedin.com' ) ) {
						$label = 'LinkedIn';
					} elseif ( false !== stripos( $link, 'twitter.com' ) || false !== stripos( $link, 'x.com' ) ) {
						$label = 'Twitter/X';
					} elseif ( false !== stripos( $link, 'tiktok.com' ) ) {
						$label = 'TikTok';
					}
					$identity_rows[] = array( 'key' => $label, 'value' => $link );
				}
			}
		}
		$identity_rows[] = array( 'key' => __( 'Domain', 'site-audit-report' ), 'value' => wp_parse_url( $this->home_url, PHP_URL_HOST ) );

		if ( count( $identity_rows ) > 1 ) {
			$sections[] = array(
				'type'        => 'keyvalue',
				'icon'        => 'check',
				'title'       => __( 'SITE IDENTITY', 'site-audit-report' ),
				'description' => __( 'Derived from LocalBusiness/Organization and Person schema.org data found on the homepage.', 'site-audit-report' ),
				'keyvalue'    => $identity_rows,
			);
		}

		// 2. ALL PAGES — every scanned Page and Post, grouped.
		$seo_row = function ( $p ) {
			return array(
				$p['title_text'],
				$p['path'] ? $p['path'] : '/',
				'LEN:' . strlen( $p['title'] ) . ':60',
				'LEN:' . strlen( $p['meta_desc'] ) . ':160',
				$p['focus_keyword'] ? $p['focus_keyword'] : '—',
				$p['og'] ? 'yes' : 'no',
				$p['canonical'] ? 'yes' : 'no',
			);
		};
		$seo_headers = array( __( 'Page', 'site-audit-report' ), __( 'URL', 'site-audit-report' ), __( 'Title', 'site-audit-report' ), __( 'Desc', 'site-audit-report' ), __( 'Primary Keyword', 'site-audit-report' ), 'OG', __( 'Canonical', 'site-audit-report' ) );

		$all_pages_groups = array();
		foreach ( $this->pages as $p ) {
			if ( 'post' === $p['post_type'] ) {
				$group = __( 'Blog Posts', 'site-audit-report' );
			} elseif ( $p['is_legal'] ) {
				$group = __( 'Legal Pages', 'site-audit-report' );
			} else {
				$group = $this->group_name( $p['path'] );
			}
			$all_pages_groups[ $group ][] = $seo_row( $p );
		}
		// Keep a sensible display order when the groups exist.
		$order         = array( __( 'Core Pages', 'site-audit-report' ), __( 'Services Pages', 'site-audit-report' ), __( 'Location Pages', 'site-audit-report' ), __( 'Other Pages', 'site-audit-report' ), __( 'Blog Posts', 'site-audit-report' ), __( 'Legal Pages', 'site-audit-report' ) );
		$ordered_groups = array();
		foreach ( $order as $key ) {
			if ( isset( $all_pages_groups[ $key ] ) ) {
				$ordered_groups[ $key ] = $all_pages_groups[ $key ];
			}
		}
		foreach ( $all_pages_groups as $key => $rows ) {
			if ( ! isset( $ordered_groups[ $key ] ) ) {
				$ordered_groups[ $key ] = $rows;
			}
		}
		$page_tables = array();
		foreach ( $ordered_groups as $group_name => $rows ) {
			$page_tables[] = array(
				'name'    => $group_name,
				'headers' => $seo_headers,
				'rows'    => $rows,
			);
		}
		$sections[] = array(
			'type'        => 'table',
			'icon'        => 'layers',
			'title'       => __( 'ALL PAGES', 'site-audit-report' ),
			'description' => __( 'Title ideal ≤ 60 chars · Description ideal ≤ 160 chars · OG = page-level OpenGraph · Canonical = per-page canonical URL', 'site-audit-report' ),
			'tables'      => $page_tables ? $page_tables : array( array( 'name' => '', 'headers' => $seo_headers, 'rows' => array() ) ),
		);

		// 3. TRACKERS.
		$tracking_rows = array();
		foreach ( $this->tracking as $t ) {
			$tracking_rows[] = array( $t['tool'], $t['active'] ? $t['id'] : '—', $t['source'], $t['active'] ? 'Active' : 'Not Installed', '' );
		}
		$sections[] = array(
			'type'        => 'table',
			'icon'        => 'chart',
			'title'       => __( 'TRACKERS', 'site-audit-report' ),
			'description' => __( 'Detected automatically by scanning the homepage for known script signatures.', 'site-audit-report' ),
			'tables'      => array(
				array(
					'name'    => '',
					'headers' => array( __( 'Tool', 'site-audit-report' ), __( 'ID / Tag', 'site-audit-report' ), __( 'Script Source', 'site-audit-report' ), __( 'Status', 'site-audit-report' ), __( 'Notes', 'site-audit-report' ) ),
					'rows'    => $tracking_rows,
				),
			),
		);

		// 4. SEO AUDIT — global meta-tag status, meta titles/descriptions, and live-detected fix logs.
		$pages_with_title    = count( array_filter( $this->pages, function ( $p ) { return '' !== $p['title']; } ) );
		$pages_with_desc     = count( array_filter( $this->pages, function ( $p ) { return '' !== $p['meta_desc']; } ) );
		$pages_with_viewport = count( array_filter( $this->pages, function ( $p ) { return ! empty( $p['viewport'] ); } ) );
		$pages_with_twitter  = count( array_filter( $this->pages, function ( $p ) { return ! empty( $p['twitter_card'] ); } ) );
		$pages_with_hreflang = count( array_filter( $this->pages, function ( $p ) { return ! empty( $p['hreflang'] ); } ) );

		$global_status_rows = array();

		$global_status_rows[] = array(
			'<title>',
			$pages_with_title === $total ? 'All pages' : sprintf( '%d/%d', $pages_with_title, $total ),
			sprintf( _n( '%d page covered', '%d pages covered', $pages_with_title, 'site-audit-report' ), $pages_with_title ),
			$pages_with_title === $total ? __( 'None', 'site-audit-report' ) : sprintf( __( 'Add a title tag to %d page(s).', 'site-audit-report' ), $total - $pages_with_title ),
		);
		$global_status_rows[] = array(
			'<meta description>',
			$pages_with_desc === $total ? 'All pages' : sprintf( '%d/%d', $pages_with_desc, $total ),
			sprintf( _n( '%d page covered', '%d pages covered', $pages_with_desc, 'site-audit-report' ), $pages_with_desc ),
			$pages_with_desc === $total ? __( 'None', 'site-audit-report' ) : sprintf( __( 'Add a meta description to %d page(s).', 'site-audit-report' ), $total - $pages_with_desc ),
		);
		$global_status_rows[] = array(
			'metadataBase',
			'Set',
			__( 'Global', 'site-audit-report' ),
			sprintf( __( '%s — used to resolve OG/canonical URLs.', 'site-audit-report' ), untrailingslashit( $this->home_url ) ),
		);
		$global_status_rows[] = array(
			'openGraph (og:title, og:description, og:image, og:url)',
			$with_og === $total ? 'Live' : sprintf( '%d/%d', $with_og, $total ),
			sprintf( '%d/%d', $with_og, $total ),
			$with_og === $total ? __( 'None', 'site-audit-report' ) : sprintf( __( 'Add Open Graph tags to %d page(s).', 'site-audit-report' ), $total - $with_og ),
		);
		$global_status_rows[] = array(
			'twitter:card',
			$pages_with_twitter === $total ? 'Live' : sprintf( '%d/%d', $pages_with_twitter, $total ),
			sprintf( '%d/%d', $pages_with_twitter, $total ),
			$pages_with_twitter === $total ? __( 'None', 'site-audit-report' ) : sprintf( __( 'Add a twitter:card tag to %d page(s).', 'site-audit-report' ), $total - $pages_with_twitter ),
		);
		$global_status_rows[] = array(
			'alternates.canonical',
			$with_canonical === $total ? 'Live' : sprintf( '%d/%d', $with_canonical, $total ),
			sprintf( '%d/%d', $with_canonical, $total ),
			$with_canonical === $total ? __( 'None', 'site-audit-report' ) : sprintf( __( 'Add a canonical tag to %d page(s).', 'site-audit-report' ), $total - $with_canonical ),
		);
		$global_status_rows[] = array(
			'viewport (mobile)',
			$pages_with_viewport === $total ? 'Live' : sprintf( '%d/%d', $pages_with_viewport, $total ),
			sprintf( '%d/%d', $pages_with_viewport, $total ),
			$pages_with_viewport === $total ? __( 'None', 'site-audit-report' ) : sprintf( __( 'Add a mobile viewport tag to %d page(s).', 'site-audit-report' ), $total - $pages_with_viewport ),
		);
		$global_status_rows[] = array(
			'schema.org (JSON-LD)',
			$with_schema === $total ? 'Live' : sprintf( '%d/%d', $with_schema, $total ),
			sprintf( '%d/%d', $with_schema, $total ),
			$with_schema === $total ? __( 'None', 'site-audit-report' ) : sprintf( __( 'Add structured data to %d page(s).', 'site-audit-report' ), $total - $with_schema ),
		);
		$global_status_rows[] = array(
			'robots meta',
			$indexing['blocked'] ? 'Blocked' : 'Done',
			'—',
			$indexing['blocked'] ? __( 'Homepage is set to noindex — remove if unintentional.', 'site-audit-report' ) : __( 'None', 'site-audit-report' ),
		);
		$global_status_rows[] = array(
			'hreflang',
			$pages_with_hreflang > 0 ? sprintf( '%d/%d', $pages_with_hreflang, $total ) : 'N/A',
			$pages_with_hreflang > 0 ? sprintf( '%d/%d', $pages_with_hreflang, $total ) : '—',
			$pages_with_hreflang > 0 ? __( 'None', 'site-audit-report' ) : __( 'Single-language site — not required.', 'site-audit-report' ),
		);

		$meta_rows = array();
		foreach ( $this->pages as $p ) {
			$meta_rows[] = array( $p['title_text'], $p['title'] ? $p['title'] : '—', $p['meta_desc'] ? $p['meta_desc'] : '—' );
		}
		$link_ux_issues = array_values( array_filter( $this->issues, function ( $i ) { return 'link_ux' === $i['category']; } ) );
		$link_ux_rows   = array();
		foreach ( $link_ux_issues as $i => $issue ) {
			$link_ux_rows[] = $row_for_fix_table( $issue, $i );
		}
		$perf_issues = array_values( array_filter( $this->issues, function ( $i ) { return 'performance' === $i['category']; } ) );
		$perf_rows   = array();
		foreach ( $perf_issues as $i => $issue ) {
			$perf_rows[] = $row_for_fix_table( $issue, $i );
		}
		$sections[] = array(
			'type'        => 'table',
			'icon'        => 'file',
			'title'       => __( 'SEO AUDIT', 'site-audit-report' ),
			'description' => __( 'Title ideal ≤ 60 chars · Description ideal ≤ 160 chars · OG & Canonical status across all scanned pages.', 'site-audit-report' ),
			'tables'      => array(
				array(
					'name'    => __( 'Meta Tags — Global Status', 'site-audit-report' ),
					'headers' => array( __( 'Tag', 'site-audit-report' ), __( 'Configured', 'site-audit-report' ), __( 'Pages Covered', 'site-audit-report' ), __( 'Action Required', 'site-audit-report' ) ),
					'rows'    => $global_status_rows,
				),
				array(
					'name'    => __( 'Meta Titles & Descriptions', 'site-audit-report' ),
					'headers' => array( __( 'Page', 'site-audit-report' ), __( 'Meta Title', 'site-audit-report' ), __( 'Meta Description', 'site-audit-report' ) ),
					'rows'    => $meta_rows,
				),
				array(
					'name'    => __( 'Link & Mobile-UX Issues', 'site-audit-report' ),
					'headers' => array( '#', __( 'Area', 'site-audit-report' ), __( 'Issue', 'site-audit-report' ), __( 'Recommended Fix', 'site-audit-report' ), __( 'Status', 'site-audit-report' ) ),
					'rows'    => $link_ux_rows ? $link_ux_rows : array( array( '—', __( 'Site-wide', 'site-audit-report' ), __( 'No link/UX issues found', 'site-audit-report' ), '—', 'Pass' ) ),
				),
				array(
					'name'    => __( 'Performance Issues', 'site-audit-report' ),
					'headers' => array( '#', __( 'Area', 'site-audit-report' ), __( 'Issue', 'site-audit-report' ), __( 'Recommended Fix', 'site-audit-report' ), __( 'Status', 'site-audit-report' ) ),
					'rows'    => $perf_rows ? $perf_rows : array( array( '—', __( 'Site-wide', 'site-audit-report' ), __( 'No performance issues found', 'site-audit-report' ), '—', 'Pass' ) ),
				),
			),
		);

		// 5. SCHEMA — Page/Route -> schema types injected -> status table.
		$schema_table_rows = array();
		if ( $this->global_schema_cards ) {
			$global_types = implode( ' + ', array_unique( array_map( function ( $c ) { return $c['type']; }, $this->global_schema_cards ) ) );
			$schema_table_rows[] = array( __( 'Global (site-wide)', 'site-audit-report' ), $global_types, 'Every page' );
		}
		foreach ( $this->pages as $p ) {
			$schema_table_rows[] = array(
				$p['path'] ? $p['path'] : '/',
				! empty( $p['schema_types'] ) ? implode( ' + ', $p['schema_types'] ) : '—',
				! empty( $p['schema_types'] ) ? 'Pass' : 'Missing',
			);
		}
		$sections[] = array(
			'type'        => 'table',
			'icon'        => 'grid',
			'title'       => __( 'SCHEMA', 'site-audit-report' ),
			'description' => sprintf( __( 'Structured data (JSON-LD) status. %1$d/%2$d scanned pages have page-level schema.', 'site-audit-report' ), $with_schema, $total ),
			'tables'      => array(
				array(
					'name'    => '',
					'headers' => array( __( 'Page / Route', 'site-audit-report' ), __( 'Schema Types Injected', 'site-audit-report' ), __( 'Status', 'site-audit-report' ) ),
					'rows'    => $schema_table_rows,
				),
			),
		);

		// 6. SCHEMA.ORG STRUCTURED DATA MAP — visual card-grid breakdown (Pages only, no Posts).
		$per_page_cards = array();
		foreach ( $this->pages as $p ) {
			if ( 'page' !== $p['post_type'] ) {
				continue;
			}
			$per_page_cards[] = array(
				'route' => $p['path'] ? $p['path'] : '/',
				'title' => $p['title_text'],
				'types' => $p['schema_types'],
			);
		}
		$sections[] = array(
			'type'            => 'schema_map',
			'icon'            => 'grid',
			'title'           => __( 'SCHEMA.ORG STRUCTURED DATA MAP', 'site-audit-report' ),
			'description'     => __( 'Visual map of every JSON-LD entity detected on the site. Per-page cards show Pages only.', 'site-audit-report' ),
			'global_cards'    => $this->global_schema_cards,
			'per_page_cards'  => $per_page_cards,
		);

		// 7. GAPS & RECOMMENDATIONS — grouped, itemized, prioritized.
		$issue_labels = array(
			'Add <meta name="viewport" content="width=device-width, initial-scale=1"> to the page head.' => __( 'Missing mobile viewport tag', 'site-audit-report' ),
			'Add one clear H1 heading to the page.' => __( 'Missing H1 heading', 'site-audit-report' ),
			'Reduce to a single H1; demote the others to H2/H3.' => __( 'Multiple H1 headings on one page', 'site-audit-report' ),
			'Add descriptive alt text to every image.' => __( 'Images missing alt text', 'site-audit-report' ),
			'Fix or remove the broken link.' => __( 'Broken internal links', 'site-audit-report' ),
			'Check server/DNS availability for this URL.' => __( 'Pages failing to load', 'site-audit-report' ),
			'Fix the broken page or add a redirect.' => __( 'Pages returning an error response', 'site-audit-report' ),
			'Enable caching or investigate slow server/database response.' => __( 'Slow page response time', 'site-audit-report' ),
			'Consider a caching plugin or CDN.' => __( 'Page response time could be improved', 'site-audit-report' ),
			'Enable gzip/brotli compression at the server or CDN level.' => __( 'Missing compression', 'site-audit-report' ),
			'Compress/resize images and defer non-critical scripts.' => __( 'Large page weight', 'site-audit-report' ),
			'Add a unique, descriptive title tag.' => __( 'Missing title tag', 'site-audit-report' ),
			'Write a unique 50-160 character meta description.' => __( 'Missing meta description', 'site-audit-report' ),
			'Add a self-referencing rel=canonical link tag.' => __( 'Missing canonical tag', 'site-audit-report' ),
			'Add og:title, og:description, and og:image tags.' => __( 'Missing Open Graph tags', 'site-audit-report' ),
		);
		$severity_priority = array( 'critical' => 'HIGH', 'high' => 'HIGH', 'medium' => 'MEDIUM', 'low' => 'PHASE 2' );
		$rank              = array( 'low' => 1, 'medium' => 2, 'high' => 3, 'critical' => 4 );

		$grouped = array();
		foreach ( $this->issues as $issue ) {
			if ( ! $issue['fix'] ) {
				continue;
			}
			$key = $issue['fix'];
			if ( ! isset( $grouped[ $key ] ) ) {
				$grouped[ $key ] = array(
					'pages'    => array(),
					'severity' => $issue['severity'],
					'label'    => isset( $issue_labels[ $key ] ) ? $issue_labels[ $key ] : $issue['message'],
				);
			}
			$grouped[ $key ]['pages'][] = $issue['page'];
			if ( $rank[ $issue['severity'] ] > $rank[ $grouped[ $key ]['severity'] ] ) {
				$grouped[ $key ]['severity'] = $issue['severity'];
			}
		}
		uasort( $grouped, function ( $a, $b ) use ( $rank ) { return $rank[ $b['severity'] ] <=> $rank[ $a['severity'] ]; } );

		$rec_rows = array();
		foreach ( $grouped as $fix => $group ) {
			$pages    = array_unique( $group['pages'] );
			$count    = count( $group['pages'] );
			$example  = array_slice( $pages, 0, 3 );
			$scope    = sprintf( _n( '%1$d page (%2$s)', '%1$d pages (%2$s%3$s)', $count, 'site-audit-report' ), $count, implode( ', ', $example ), count( $pages ) > 3 ? ', …' : '' );
			$priority = isset( $severity_priority[ $group['severity'] ] ) ? $severity_priority[ $group['severity'] ] : 'PHASE 2';
			$rec_rows[] = array( $priority, $scope, $group['label'], $fix );
		}
		foreach ( $duplicate_title_groups as $dupe_pages ) {
			$rec_rows[] = array(
				'MEDIUM',
				sprintf( _n( '%d page', '%d pages', count( $dupe_pages ), 'site-audit-report' ), count( $dupe_pages ) ) . ' (' . implode( ', ', array_slice( $dupe_pages, 0, 3 ) ) . ')',
				__( 'Duplicate title tag shared across multiple pages', 'site-audit-report' ),
				__( 'Give each page a unique, specific title.', 'site-audit-report' ),
			);
		}
		foreach ( $duplicate_desc_groups as $dupe_pages ) {
			$rec_rows[] = array(
				'MEDIUM',
				sprintf( _n( '%d page', '%d pages', count( $dupe_pages ), 'site-audit-report' ), count( $dupe_pages ) ) . ' (' . implode( ', ', array_slice( $dupe_pages, 0, 3 ) ) . ')',
				__( 'Duplicate meta description shared across multiple pages', 'site-audit-report' ),
				__( 'Write a unique description for each page.', 'site-audit-report' ),
			);
		}
		if ( $total > 0 && $with_schema < $total ) {
			$rec_rows[] = array( 'PHASE 2', sprintf( __( '%d pages', 'site-audit-report' ), $total - $with_schema ), __( 'No structured data (schema.org) present', 'site-audit-report' ), __( 'Add relevant JSON-LD markup (e.g. Service, LocalBusiness, Article).', 'site-audit-report' ) );
		}

		$gaps_stats = array(
			array( 'icon' => 'file', 'value' => (string) count( $rec_rows ), 'label' => __( 'TOTAL ITEMS', 'site-audit-report' ) ),
			array( 'icon' => 'search', 'value' => (string) count( array_filter( $rec_rows, function ( $r ) { return 'HIGH' === $r[0]; } ) ), 'label' => __( 'HIGH PRIORITY', 'site-audit-report' ) ),
			array( 'icon' => 'chart', 'value' => (string) count( array_filter( $rec_rows, function ( $r ) { return 'MEDIUM' === $r[0]; } ) ), 'label' => __( 'MEDIUM PRIORITY', 'site-audit-report' ) ),
			array( 'icon' => 'gear', 'value' => (string) count( array_filter( $rec_rows, function ( $r ) { return 'PHASE 2' === $r[0]; } ) ), 'label' => __( 'PHASE 2', 'site-audit-report' ) ),
		);

		$sections[] = array(
			'type'        => 'table',
			'icon'        => 'search',
			'title'       => __( 'GAPS & RECOMMENDATIONS', 'site-audit-report' ),
			'description' => __( 'Automatically grouped and prioritized from this scan — including cross-page checks like duplicate titles/descriptions that a single-page audit would miss.', 'site-audit-report' ),
			'stat_row'    => $gaps_stats,
			'tables'      => array(
				array(
					'name'    => '',
					'headers' => array( __( 'Priority', 'site-audit-report' ), __( 'Page / Scope', 'site-audit-report' ), __( 'Issue', 'site-audit-report' ), __( 'Recommended Fix', 'site-audit-report' ) ),
					'rows'    => $rec_rows ? $rec_rows : array( array( '—', '—', __( 'No outstanding gaps found', 'site-audit-report' ), '—' ) ),
				),
			),
		);

		// 8. INFRASTRUCTURE — Stack + Build/Config Notes cards, plus a Key URLs bar.
		global $wp_version;
		$theme = wp_get_theme();
		$active_trackers = array_values( array_filter( $this->tracking, function ( $t ) { return $t['active']; } ) );

		$stack = array(
			array( 'key' => __( 'Platform', 'site-audit-report' ), 'value' => 'WordPress ' . $wp_version ),
			array( 'key' => __( 'Active Theme', 'site-audit-report' ), 'value' => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ) ),
			array( 'key' => __( 'Web Server', 'site-audit-report' ), 'value' => $this->detect_web_server() ),
			array( 'key' => __( 'CDN', 'site-audit-report' ), 'value' => $this->detect_cdn() ),
			array( 'key' => __( 'Caching', 'site-audit-report' ), 'value' => $this->detect_caching() ),
			array( 'key' => __( 'Fonts', 'site-audit-report' ), 'value' => $this->detect_fonts() ),
			array( 'key' => __( 'Forms', 'site-audit-report' ), 'value' => $this->detect_form_plugin() ),
			array( 'key' => __( 'Image Hosting', 'site-audit-report' ), 'value' => __( 'WordPress uploads (wp-content/uploads)', 'site-audit-report' ) ),
		);

		$notes = array();
		$notes[] = sprintf( __( 'robots.txt served from %s (%s)', 'site-audit-report' ), '/robots.txt', $robots['summary'] );
		$notes[] = $sitemap['found']
			? sprintf( __( 'XML sitemap: %1$s — %2$d URLs', 'site-audit-report' ), $sitemap['url'], $sitemap['count'] )
			: __( 'No XML sitemap found at common locations', 'site-audit-report' );
		$notes[] = sprintf( __( 'Favicon: %s', 'site-audit-report' ), has_site_icon() ? get_site_icon_url() : __( 'not set', 'site-audit-report' ) );
		$notes[] = sprintf( __( 'Compression active on %1$d/%2$d scanned pages', 'site-audit-report' ), $with_compression, $total );
		$notes[] = sprintf( __( 'Average page weight %1$s KB, average response time %2$ss across %3$d scanned pages', 'site-audit-report' ), $avg_page_kb, $avg_load_time, $total );
		$notes[] = $active_trackers
			? sprintf( __( 'Active tracking: %s', 'site-audit-report' ), implode( ', ', wp_list_pluck( $active_trackers, 'tool' ) ) )
			: __( 'No tracking/analytics scripts detected', 'site-audit-report' );

		// Helper to find a detected social link by platform label.
		$find_social = function ( $label ) use ( $identity_rows ) {
			foreach ( $identity_rows as $row ) {
				if ( $row['key'] === $label ) {
					return $row['value'];
				}
			}
			return '';
		};
		$gtm_tracker = null;
		foreach ( $active_trackers as $t ) {
			if ( 'Google Tag Manager' === $t['tool'] ) {
				$gtm_tracker = $t;
				break;
			}
		}

		$key_urls = array(
			'left'  => array(
				array( 'label' => __( 'Production', 'site-audit-report' ), 'url' => untrailingslashit( $this->home_url ) ),
				array( 'label' => __( 'Robots', 'site-audit-report' ), 'url' => untrailingslashit( $this->home_url ) . '/robots.txt' ),
				array( 'label' => __( 'GSC', 'site-audit-report' ), 'url' => 'https://search.google.com/search-console' ),
				array( 'label' => __( 'Instagram', 'site-audit-report' ), 'url' => $find_social( 'Instagram' ) ? $find_social( 'Instagram' ) : __( 'Not detected', 'site-audit-report' ) ),
			),
			'right' => array(
				array( 'label' => __( 'Sitemap', 'site-audit-report' ), 'url' => $sitemap['found'] ? $sitemap['url'] : __( 'Not found', 'site-audit-report' ) ),
				array( 'label' => __( 'GTM Container', 'site-audit-report' ), 'url' => $gtm_tracker ? 'https://tagmanager.google.com/ (' . $gtm_tracker['id'] . ')' : __( 'Not installed', 'site-audit-report' ) ),
				array( 'label' => __( 'Facebook', 'site-audit-report' ), 'url' => $find_social( 'Facebook' ) ? $find_social( 'Facebook' ) : __( 'Not detected', 'site-audit-report' ) ),
				array( 'label' => __( 'YouTube', 'site-audit-report' ), 'url' => $find_social( 'YouTube' ) ? $find_social( 'YouTube' ) : __( 'Not detected', 'site-audit-report' ) ),
			),
		);

		$sections[] = array(
			'type'        => 'infra_layout',
			'icon'        => 'grid',
			'title'       => __( 'INFRASTRUCTURE', 'site-audit-report' ),
			'description' => sprintf( __( 'Technical stack, hosting signals, and current configuration — detected %s.', 'site-audit-report' ), current_time( 'j M Y' ) ),
			'stack'       => $stack,
			'notes'       => $notes,
			'key_urls'    => $key_urls,
		);

		return array(
			'header'     => array(
				'badge'         => __( 'AUTO-GENERATED — NOINDEX', 'site-audit-report' ),
				'title'         => __( 'SEO & SITE AUDIT REPORT', 'site-audit-report' ),
				'back_link'     => home_url( '/' ),
				'site_url'      => untrailingslashit( $this->home_url ),
				'last_updated'  => current_time( 'j M Y H:i' ) . ' ' . wp_timezone_string(),
				'tech_stack'    => 'WordPress',
				'pages_indexed' => sprintf( _n( '%d page scanned', '%d pages scanned', $total, 'site-audit-report' ), $total ),
			),
			'stats'      => $stats,
			'highlights' => $highlights,
			'sections'   => $sections,
			'footer'     => sprintf( __( 'Auto-generated report — noindexed — %1$s · %2$s', 'site-audit-report' ), untrailingslashit( $this->home_url ), current_time( 'j M Y H:i' ) ),
		);
	}
}
