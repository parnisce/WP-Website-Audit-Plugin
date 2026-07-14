<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SAR_Render {

	protected $data;

	public function __construct( array $data ) {
		$this->data = $data;
	}

	protected function slugify( $text ) {
		$slug = strtolower( trim( preg_replace( '/[^a-zA-Z0-9]+/', '-', $text ), '-' ) );
		return $slug ? $slug : 'section';
	}

	public function output() {
		wp_enqueue_style( 'sar-report-css' );

		$header     = isset( $this->data['header'] ) ? $this->data['header'] : array();
		$stats      = isset( $this->data['stats'] ) ? $this->data['stats'] : array();
		$highlights = isset( $this->data['highlights'] ) ? $this->data['highlights'] : array();
		$sections   = isset( $this->data['sections'] ) ? $this->data['sections'] : array();
		$footer     = isset( $this->data['footer'] ) ? $this->data['footer'] : '';

		// Build the nav bar: Summary first, then every section title.
		$nav_items = array( array( 'id' => 'summary', 'label' => __( 'Summary', 'site-audit-report' ) ) );
		foreach ( $sections as $section ) {
			$title = isset( $section['title'] ) ? $section['title'] : '';
			if ( $title ) {
				$nav_items[] = array( 'id' => $this->slugify( $title ), 'label' => $title );
			}
		}

		ob_start();
		?>
		<div class="sar-wrap">
			<?php $this->render_header( $header ); ?>
			<?php $this->render_nav( $nav_items ); ?>
			<div class="sar-body">
				<div id="summary" class="sar-section">
					<div class="sar-section-title">
						<span class="sar-section-icon"><?php echo $this->icon_svg( 'grid' ); // phpcs:ignore ?></span>
						<h3><?php esc_html_e( 'SUMMARY', 'site-audit-report' ); ?></h3>
					</div>
					<?php $this->render_stats( $stats ); ?>
					<?php $this->render_highlights( $highlights ); ?>
				</div>
				<?php foreach ( $sections as $section ) : ?>
					<?php $this->render_section( $section ); ?>
				<?php endforeach; ?>
				<?php $this->render_footer( $footer, $header ); ?>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	protected function render_header( $header ) {
		$badge     = isset( $header['badge'] ) ? $header['badge'] : '';
		$title     = isset( $header['title'] ) ? $header['title'] : '';
		$back_link = isset( $header['back_link'] ) ? $header['back_link'] : '';
		$site_url  = isset( $header['site_url'] ) ? $header['site_url'] : '';
		$updated   = isset( $header['last_updated'] ) ? $header['last_updated'] : '';
		$tech      = isset( $header['tech_stack'] ) ? $header['tech_stack'] : '';
		$pages     = isset( $header['pages_indexed'] ) ? $header['pages_indexed'] : '';

		$meta_parts = array_filter( array( $site_url, $updated ? 'Last updated ' . $updated : '', $tech, $pages ) );
		?>
		<div class="sar-header">
			<div class="sar-header-inner">
				<?php if ( $badge ) : ?><span class="sar-badge"><?php echo esc_html( $badge ); ?></span><?php endif; ?>
				<div class="sar-header-title-row">
					<?php if ( $back_link ) : ?><a class="sar-back-link" href="<?php echo esc_url( $back_link ); ?>">&larr;</a><?php endif; ?>
					<h1><?php echo esc_html( $title ); ?></h1>
				</div>
				<?php if ( $meta_parts ) : ?>
					<p class="sar-header-meta"><?php echo esc_html( implode( ' · ', $meta_parts ) ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	protected function render_nav( $nav_items ) {
		if ( empty( $nav_items ) ) {
			return;
		}
		?>
		<div class="sar-nav">
			<div class="sar-nav-inner">
				<?php foreach ( $nav_items as $item ) : ?>
					<a href="#<?php echo esc_attr( $item['id'] ); ?>"><?php echo esc_html( $item['label'] ); ?></a>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}

	protected function icon_svg( $name ) {
		$icons = array(
			'file'   => '<path d="M7 2h7l5 5v13a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2z"/><path d="M14 2v5h5"/>',
			'search' => '<circle cx="10.5" cy="10.5" r="6.5"/><path d="M20 20l-4.35-4.35"/>',
			'globe'  => '<circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a15 15 0 0 1 0 18M12 3a15 15 0 0 0 0 18"/>',
			'check'  => '<circle cx="12" cy="12" r="9"/><path d="M8 12l3 3 5-6"/>',
			'chart'  => '<path d="M4 20V10M12 20V4M20 20v-7"/>',
			'gear'   => '<circle cx="12" cy="12" r="3"/><path d="M19 12a7 7 0 0 0-.1-1.2l2-1.5-2-3.4-2.3.9a7 7 0 0 0-2-1.2L14 3h-4l-.6 2.6a7 7 0 0 0-2 1.2l-2.3-.9-2 3.4 2 1.5A7 7 0 0 0 5 12a7 7 0 0 0 .1 1.2l-2 1.5 2 3.4 2.3-.9a7 7 0 0 0 2 1.2L10 21h4l.6-2.6a7 7 0 0 0 2-1.2l2.3.9 2-3.4-2-1.5c.07-.4.1-.8.1-1.2z"/>',
			'grid'   => '<rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/>',
			'flag'   => '<path d="M4 22V3"/><path d="M4 4h14l-2.5 4L18 12H4"/>',
			'layers' => '<polygon points="12 2 2 8 12 14 22 8 12 2"/><polyline points="2 16 12 22 22 16"/><polyline points="2 12 12 18 22 12"/>',
		);
		$path = isset( $icons[ $name ] ) ? $icons[ $name ] : $icons['check'];
		return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $path . '</svg>';
	}

	protected function render_stats( $stats ) {
		if ( empty( $stats ) ) {
			return;
		}
		?>
		<div class="sar-stats-grid">
			<?php foreach ( $stats as $stat ) : ?>
				<div class="sar-stat-card">
					<div class="sar-stat-icon"><?php echo $this->icon_svg( isset( $stat['icon'] ) ? $stat['icon'] : 'check' ); // phpcs:ignore ?></div>
					<div class="sar-stat-value"><?php echo esc_html( isset( $stat['value'] ) ? $stat['value'] : '' ); ?></div>
					<div class="sar-stat-label"><?php echo esc_html( isset( $stat['label'] ) ? $stat['label'] : '' ); ?></div>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Highlights can be plain strings (treated as 'good') or arrays:
	 * array( 'text' => '...', 'type' => 'good'|'warn'|'bad' ).
	 */
	protected function render_highlights( $highlights ) {
		if ( empty( $highlights ) ) {
			return;
		}
		$icon_map = array(
			'good' => '&#10003;',
			'warn' => '&#9888;',
			'bad'  => '&#10007;',
		);
		?>
		<div class="sar-highlights">
			<?php foreach ( $highlights as $line ) : ?>
				<?php
				if ( is_array( $line ) ) {
					$text = isset( $line['text'] ) ? $line['text'] : '';
					$type = isset( $line['type'] ) && isset( $icon_map[ $line['type'] ] ) ? $line['type'] : 'good';
				} else {
					$text = $line;
					$type = 'good';
				}
				if ( '' === $text ) {
					continue;
				}
				?>
				<p class="sar-highlight-line sar-highlight-<?php echo esc_attr( $type ); ?>">
					<span class="sar-highlight-icon"><?php echo $icon_map[ $type ]; // phpcs:ignore ?></span>
					<?php echo wp_kses( $text, array( 'code' => array(), 'strong' => array() ) ); ?>
				</p>
			<?php endforeach; ?>
		</div>
		<?php
	}

	protected function badge_class( $value ) {
		$v = strtolower( trim( wp_strip_all_tags( $value ) ) );
		$good    = array( 'fixed', 'active', 'yes', 'pass', 'ok', 'resolved', 'live', 'indexed', 'found', 'done', 'all pages', 'set' );
		$warn    = array( 'pending', 'phase 2', 'medium', 'warning', 'in progress' );
		$bad     = array( 'not installed', 'no', 'fail', 'missing', 'inactive', 'high', 'critical', 'needs fix', 'not found', 'blocked', 'not set', 'no ssl' );
		$neutral = array( 'n/a', 'not required' );

		if ( in_array( $v, $good, true ) ) {
			return 'sar-badge-good';
		}
		if ( in_array( $v, $warn, true ) ) {
			return 'sar-badge-warn';
		}
		if ( in_array( $v, $bad, true ) ) {
			return 'sar-badge-bad';
		}
		if ( in_array( $v, $neutral, true ) ) {
			return 'sar-badge-neutral';
		}
		return '';
	}

	protected function render_cell( $value ) {
		$v = trim( wp_strip_all_tags( $value ) );

		if ( preg_match( '/^LEN:(\d+):(\d+)$/', $v, $m ) ) {
			$len = (int) $m[1];
			$max = (int) $m[2];
			if ( 0 === $len ) {
				$icon = '<span class="sar-icon-circle sar-icon-bad">&#10007;</span>';
			} elseif ( $len <= $max ) {
				$icon = '<span class="sar-icon-circle sar-icon-good">&#10003;</span>';
			} else {
				$icon = '<span class="sar-icon-circle sar-icon-warn">&#33;</span>';
			}
			return '<span class="sar-len-cell">' . esc_html( (string) $len ) . '</span> ' . $icon;
		}

		$lower = strtolower( $v );

		if ( 'yes' === $lower ) {
			return '<span class="sar-icon-circle sar-icon-good">&#10003;</span>';
		}
		if ( 'no' === $lower ) {
			return '<span class="sar-icon-circle sar-icon-bad">&#10007;</span>';
		}

		$badge_class = $this->badge_class( $v );
		if ( $badge_class ) {
			return '<span class="sar-status-badge ' . esc_attr( $badge_class ) . '">' . esc_html( $v ) . '</span>';
		}

		return esc_html( $v );
	}

	protected function render_table( $table ) {
		$name    = isset( $table['name'] ) ? $table['name'] : '';
		$headers = isset( $table['headers'] ) ? $table['headers'] : array();
		$rows    = isset( $table['rows'] ) ? $table['rows'] : array();
		?>
		<div class="sar-table-block">
			<?php if ( $name ) : ?><h4 class="sar-table-name"><?php echo esc_html( $name ); ?></h4><?php endif; ?>
			<div class="sar-table-scroll">
				<table class="sar-table">
					<thead>
						<tr>
							<?php foreach ( $headers as $h ) : ?>
								<th><?php echo esc_html( $h ); ?></th>
							<?php endforeach; ?>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<tr>
								<?php foreach ( $row as $cell ) : ?>
									<td><?php echo $this->render_cell( $cell ); // phpcs:ignore ?></td>
								<?php endforeach; ?>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</div>
		<?php
	}

	protected function render_keyvalue( $pairs, $title = '' ) {
		?>
		<div class="sar-keyvalue-box">
			<?php if ( $title ) : ?><h4 class="sar-table-name"><?php echo esc_html( $title ); ?></h4><?php endif; ?>
			<table class="sar-kv-table">
				<?php foreach ( $pairs as $pair ) : ?>
					<tr>
						<th><?php echo esc_html( isset( $pair['key'] ) ? $pair['key'] : '' ); ?></th>
						<td><?php echo esc_html( isset( $pair['value'] ) ? $pair['value'] : '' ); ?></td>
					</tr>
				<?php endforeach; ?>
			</table>
		</div>
		<?php
	}

	protected function render_section( $section ) {
		$type        = isset( $section['type'] ) ? $section['type'] : 'table';
		$icon        = isset( $section['icon'] ) ? $section['icon'] : 'grid';
		$title       = isset( $section['title'] ) ? $section['title'] : '';
		$description = isset( $section['description'] ) ? $section['description'] : '';
		$anchor_id   = $this->slugify( $title );
		?>
		<div class="sar-section" id="<?php echo esc_attr( $anchor_id ); ?>">
			<div class="sar-section-title">
				<span class="sar-section-icon"><?php echo $this->icon_svg( $icon ); // phpcs:ignore ?></span>
				<h3><?php echo esc_html( $title ); ?></h3>
			</div>
			<?php if ( $description ) : ?><p class="sar-section-desc"><?php echo esc_html( $description ); ?></p><?php endif; ?>

			<?php if ( ! empty( $section['stat_row'] ) ) : ?>
				<?php $this->render_stats( $section['stat_row'] ); ?>
			<?php endif; ?>

			<?php if ( 'table' === $type && ! empty( $section['tables'] ) ) : ?>
				<?php foreach ( $section['tables'] as $table ) : ?>
					<?php $this->render_table( $table ); ?>
				<?php endforeach; ?>

			<?php elseif ( 'keyvalue' === $type && ! empty( $section['keyvalue'] ) ) : ?>
				<?php $this->render_keyvalue( $section['keyvalue'] ); ?>

			<?php elseif ( 'keyvalue_table' === $type ) : ?>
				<div class="sar-split-layout">
					<?php $this->render_keyvalue( isset( $section['keyvalue'] ) ? $section['keyvalue'] : array(), isset( $section['keyvalue_title'] ) ? $section['keyvalue_title'] : '' ); ?>
					<?php if ( ! empty( $section['table'] ) ) : ?>
						<?php $this->render_table( $section['table'] ); ?>
					<?php endif; ?>
				</div>

			<?php elseif ( 'schema_map' === $type ) : ?>
				<?php $this->render_schema_map( isset( $section['global_cards'] ) ? $section['global_cards'] : array(), isset( $section['per_page_cards'] ) ? $section['per_page_cards'] : array() ); ?>

			<?php elseif ( 'info_cards' === $type ) : ?>
				<?php $this->render_info_cards( isset( $section['cards'] ) ? $section['cards'] : array() ); ?>

			<?php elseif ( 'checklist' === $type ) : ?>
				<?php $this->render_checklist( isset( $section['items'] ) ? $section['items'] : array() ); ?>

			<?php elseif ( 'infra_layout' === $type ) : ?>
				<?php $this->render_infra_layout( isset( $section['stack'] ) ? $section['stack'] : array(), isset( $section['notes'] ) ? $section['notes'] : array(), isset( $section['key_urls'] ) ? $section['key_urls'] : array() ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	protected function schema_type_class( $type ) {
		$type = strtolower( $type );
		$map  = array(
			'localbusiness' => 'sc-green',
			'organization'  => 'sc-green',
			'person'        => 'sc-teal',
			'website'       => 'sc-purple',
			'webpage'       => 'sc-slate',
			'aboutpage'     => 'sc-slate',
			'contactpage'   => 'sc-slate',
			'faqpage'       => 'sc-slate',
			'service'       => 'sc-amber',
			'collectionpage'=> 'sc-amber',
			'creativework'  => 'sc-pink',
			'blog'          => 'sc-indigo',
			'blogposting'   => 'sc-indigo',
			'breadcrumblist'=> 'sc-gray',
		);
		foreach ( $map as $needle => $class ) {
			if ( false !== strpos( $type, $needle ) ) {
				return $class;
			}
		}
		return 'sc-gray';
	}

	protected function render_schema_map( $global_cards, $per_page_cards ) {
		?>
		<?php if ( $global_cards ) : ?>
			<div class="sar-schema-global-label">
				<span class="sar-schema-label-icon"><?php echo $this->icon_svg( 'globe' ); // phpcs:ignore ?></span>
				<?php esc_html_e( 'GLOBAL — SITE-WIDE (EVERY PAGE)', 'site-audit-report' ); ?>
			</div>
			<div class="sar-schema-global-grid">
				<?php foreach ( $global_cards as $card ) : ?>
					<?php
					$type_parts = array_map( 'trim', explode( '/', $card['type'] ) );
					$main_type  = array_shift( $type_parts );
					$subtitle   = $type_parts ? implode( ' / ', $type_parts ) : ( isset( $card['properties']['name'] ) ? $card['properties']['name'] : ( isset( $card['properties']['url'] ) ? $card['properties']['url'] : '' ) );
					?>
					<div class="sar-schema-card <?php echo esc_attr( $this->schema_type_class( $main_type ) ); ?>">
						<h4><?php echo esc_html( $main_type ); ?></h4>
						<?php if ( $subtitle ) : ?><p class="sar-schema-subtitle"><?php echo esc_html( $subtitle ); ?></p><?php endif; ?>
						<ul>
							<?php foreach ( $card['properties'] as $k => $v ) : ?>
								<li><strong><?php echo esc_html( $k ); ?>:</strong> <?php echo esc_html( is_array( $v ) ? implode( ', ', $v ) : $v ); ?></li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<?php if ( $per_page_cards ) : ?>
			<div class="sar-schema-global-label">
				<span class="sar-schema-label-icon"><?php echo $this->icon_svg( 'file' ); // phpcs:ignore ?></span>
				<?php printf( esc_html__( 'PER-PAGE SCHEMAS (%d ROUTES)', 'site-audit-report' ), count( $per_page_cards ) ); ?>
			</div>
			<div class="sar-schema-page-grid">
				<?php foreach ( $per_page_cards as $pc ) : ?>
					<div class="sar-schema-page-card">
						<div class="sar-schema-page-route"><?php echo esc_html( $pc['route'] ); ?></div>
						<div class="sar-schema-page-title"><?php echo esc_html( $pc['title'] ); ?></div>
						<div class="sar-schema-pills">
							<?php if ( empty( $pc['types'] ) ) : ?>
								<span class="sar-schema-pill sc-gray"><?php esc_html_e( 'None', 'site-audit-report' ); ?></span>
							<?php else : ?>
								<?php foreach ( $pc['types'] as $t ) : ?>
									<span class="sar-schema-pill <?php echo esc_attr( $this->schema_type_class( $t ) ); ?>"><?php echo esc_html( $t ); ?></span>
								<?php endforeach; ?>
							<?php endif; ?>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>

		<?php
		// Legend of all distinct types seen.
		$all_types = array();
		foreach ( $global_cards as $card ) {
			$all_types[ $card['type'] ] = true;
		}
		foreach ( $per_page_cards as $pc ) {
			foreach ( $pc['types'] as $t ) {
				$all_types[ $t ] = true;
			}
		}
		if ( $all_types ) :
			?>
			<div class="sar-schema-legend">
				<?php foreach ( array_keys( $all_types ) as $t ) : ?>
					<span class="sar-schema-pill <?php echo esc_attr( $this->schema_type_class( $t ) ); ?>"><?php echo esc_html( $t ); ?></span>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
		<?php
	}

	protected function render_infra_layout( $stack, $notes, $key_urls ) {
		?>
		<div class="sar-infra-grid">
			<div class="sar-infra-card">
				<h4><?php esc_html_e( 'Stack', 'site-audit-report' ); ?></h4>
				<table class="sar-kv-table">
					<?php foreach ( $stack as $row ) : ?>
						<tr>
							<th><?php echo esc_html( $row['key'] ); ?></th>
							<td><?php echo esc_html( $row['value'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</table>
			</div>
			<div class="sar-infra-card">
				<h4><?php esc_html_e( 'Configuration Notes', 'site-audit-report' ); ?></h4>
				<ul class="sar-infra-notes">
					<?php foreach ( $notes as $note ) : ?>
						<li><?php echo esc_html( $note ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
		</div>

		<?php if ( $key_urls ) : ?>
			<div class="sar-key-urls">
				<h4><?php esc_html_e( 'Key URLs', 'site-audit-report' ); ?></h4>
				<div class="sar-key-urls-columns">
					<?php foreach ( array( 'left', 'right' ) as $col ) : ?>
						<?php if ( empty( $key_urls[ $col ] ) ) { continue; } ?>
						<div class="sar-key-urls-col">
							<?php foreach ( $key_urls[ $col ] as $item ) : ?>
								<div class="sar-key-url-row">
									<span class="sar-key-url-label"><?php echo esc_html( $item['label'] ); ?></span>
									<?php
									$url = $item['url'];
									if ( filter_var( $url, FILTER_VALIDATE_URL ) ) {
										echo '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html( $url ) . '</a>';
									} else {
										echo '<span class="sar-key-url-plain">' . esc_html( $url ) . '</span>';
									}
									?>
								</div>
							<?php endforeach; ?>
						</div>
					<?php endforeach; ?>
				</div>
			</div>
		<?php endif; ?>
		<?php
	}

	protected function render_checklist( $items ) {
		if ( empty( $items ) ) {
			return;
		}
		$icon_map = array(
			'good' => '&#10003;',
			'warn' => '&#9888;',
			'bad'  => '&#10007;',
		);
		?>
		<div class="sar-checklist">
			<?php foreach ( $items as $item ) : ?>
				<?php
				$status = isset( $item['status'] ) && isset( $icon_map[ $item['status'] ] ) ? $item['status'] : 'good';
				$text   = isset( $item['text'] ) ? $item['text'] : '';
				if ( '' === $text ) {
					continue;
				}
				?>
				<p class="sar-checklist-item sar-checklist-<?php echo esc_attr( $status ); ?>">
					<span class="sar-checklist-icon"><?php echo $icon_map[ $status ]; // phpcs:ignore ?></span>
					<?php echo esc_html( $text ); ?>
				</p>
			<?php endforeach; ?>
		</div>
		<?php
	}

	protected function render_info_cards( $cards ) {
		if ( empty( $cards ) ) {
			return;
		}
		?>
		<div class="sar-info-grid">
			<?php foreach ( $cards as $card ) : ?>
				<div class="sar-info-card">
					<div class="sar-info-label"><?php echo esc_html( $card['label'] ); ?></div>
					<?php if ( ! empty( $card['badge'] ) ) : ?>
						<span class="sar-status-badge <?php echo esc_attr( $this->badge_class( $card['badge'] ) ? $this->badge_class( $card['badge'] ) : 'sar-badge-neutral' ); ?>"><?php echo esc_html( $card['badge'] ); ?></span>
					<?php endif; ?>
					<p class="sar-info-text"><?php echo wp_kses( $card['text'], array( 'code' => array() ) ); ?></p>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
	}

	protected function render_footer( $footer, $header ) {
		if ( ! $footer ) {
			$site_url = isset( $header['site_url'] ) ? $header['site_url'] : '';
			$updated  = isset( $header['last_updated'] ) ? $header['last_updated'] : '';
			$footer   = trim( 'Internal report — noindexed — ' . $site_url . ' · ' . $updated, ' ·-' );
		}
		?>
		<p class="sar-footer"><?php echo esc_html( $footer ); ?></p>
		<?php
	}
}
