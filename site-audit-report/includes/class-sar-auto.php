<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SAR_Auto {

	const OPTION_DATA       = 'sar_auto_scan_data';
	const OPTION_SCANNED_AT = 'sar_auto_scanned_at';
	const CRON_HOOK         = 'sar_auto_scan_cron';

	// How long a cached scan is considered "fresh". If a visit to /report-audit/
	// happens after this window, a new scan runs right then before rendering.
	// Kept short (not instant) so the public URL can't be used to trigger
	// unlimited re-scans by refreshing repeatedly.
	const STALE_SECONDS = 120;

	// Fixed scan limits (no manual settings UI).
	const MAX_PAGES = 200;
	const MAX_POSTS = 400;

	public function __construct() {
		add_action( 'init', array( $this, 'add_rewrite' ) );
		add_filter( 'query_vars', array( $this, 'add_query_var' ) );
		add_action( 'template_redirect', array( $this, 'maybe_render_report' ) );

		add_action( 'admin_menu', array( $this, 'add_admin_page' ) );

		add_action( self::CRON_HOOK, array( $this, 'run_scan_and_store' ) );
	}

	public function add_rewrite() {
		add_rewrite_rule( '^report-audit/?$', 'index.php?sar_auto_report=1', 'top' );
	}

	public function add_query_var( $vars ) {
		$vars[] = 'sar_auto_report';
		return $vars;
	}

	public function maybe_render_report() {
		if ( '1' !== get_query_var( 'sar_auto_report' ) ) {
			return;
		}

		status_header( 200 );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );

		$scanned_at = (int) get_option( self::OPTION_SCANNED_AT, 0 );
		$is_stale   = ( time() - $scanned_at ) > self::STALE_SECONDS;

		if ( $is_stale ) {
			// Automatic: refreshing the page re-scans when the cache has gone stale.
			$data = $this->run_scan_and_store();
		} else {
			$data = get_option( self::OPTION_DATA );
		}

		if ( empty( $data ) || empty( $data['sections'] ) ) {
			$this->render_pending_page();
			exit;
		}

		wp_enqueue_style( 'sar-report-css' );
		$render = new SAR_Render( $data );
		$this->output_standalone( $render->output(), isset( $data['header']['title'] ) ? $data['header']['title'] : 'Site Audit Report' );
		exit;
	}

	protected function output_standalone( $body_html, $title ) {
		?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<meta name="viewport" content="width=device-width, initial-scale=1" />
	<meta name="robots" content="noindex, nofollow" />
	<title><?php echo esc_html( $title ); ?></title>
	<?php wp_head(); ?>
</head>
<body class="sar-standalone">
	<?php echo $body_html; // phpcs:ignore WordPress.Security.EscapeOutput ?>
	<?php wp_footer(); ?>
</body>
</html>
		<?php
	}

	protected function render_pending_page() {
		wp_enqueue_style( 'sar-report-css' );
		$html = '<div class="sar-wrap"><div class="sar-body" style="padding-top:60px;text-align:center;">'
			. '<h2>' . esc_html__( 'Audit report is being generated — refresh in a moment.', 'site-audit-report' ) . '</h2>'
			. '</div></div>';
		$this->output_standalone( $html, __( 'Site Audit Report', 'site-audit-report' ) );
	}

	/* ---------------- Admin (status only, no controls) ---------------- */

	public function add_admin_page() {
		add_menu_page(
			__( 'Site Audit Report', 'site-audit-report' ),
			__( 'Site Audit', 'site-audit-report' ),
			'manage_options',
			'site-audit-report-auto',
			array( $this, 'render_admin_page' ),
			'dashicons-analytics',
			30
		);
	}

	public function render_admin_page() {
		wp_enqueue_style( 'sar-admin-css', SAR_PLUGIN_URL . 'assets/css/admin.css', array(), SAR_VERSION );
		$cached     = get_option( self::OPTION_DATA );
		$public_url = home_url( '/report-audit/' );
		?>
		<div class="wrap sar-admin-wrap">
			<h1><?php esc_html_e( 'Automated Site Audit Scan', 'site-audit-report' ); ?></h1>
			<p><?php esc_html_e( 'Automatically crawls every published WordPress Page and Post and publishes a live report at:', 'site-audit-report' ); ?></p>
			<p><a href="<?php echo esc_url( $public_url ); ?>" target="_blank"><?php echo esc_html( $public_url ); ?></a></p>
			<p class="description">
				<?php
				printf(
					/* translators: %d: number of seconds */
					esc_html__( 'Fully automatic — no scan button needed. Visiting the report page re-scans the site whenever the cached data is older than %d seconds, so it stays current just by being viewed.', 'site-audit-report' ),
					(int) self::STALE_SECONDS
				);
				?>
			</p>

			<?php if ( ! empty( $cached ) ) : ?>
				<p><strong><?php esc_html_e( 'Last scan:', 'site-audit-report' ); ?></strong>
					<?php echo esc_html( isset( $cached['header']['last_updated'] ) ? $cached['header']['last_updated'] : '—' ); ?>
					· <?php echo esc_html( isset( $cached['header']['pages_indexed'] ) ? $cached['header']['pages_indexed'] : '' ); ?>
				</p>
			<?php else : ?>
				<p><em><?php esc_html_e( 'No scan yet — visit the report URL above to generate the first one.', 'site-audit-report' ); ?></em></p>
			<?php endif; ?>

			<p class="description"><?php esc_html_e( 'Only Pages and Posts are scanned — custom post types are excluded.', 'site-audit-report' ); ?></p>
		</div>
		<?php
	}

	public function run_scan_and_store() {
		$scanner = new SAR_Auto_Scanner( self::MAX_PAGES, self::MAX_POSTS );
		$data    = $scanner->run();
		update_option( self::OPTION_DATA, $data, false );
		update_option( self::OPTION_SCANNED_AT, time(), false );
		return $data;
	}
}
