<?php
/**
 * Plugin Name: Site Audit Report
 * Description: Automatically scans your WordPress Pages and Posts and publishes a live "SEO & Site Audit Report" dashboard at /report-audit/. Fully automatic — no manual configuration.
 * Version:     5.6.0
 * Author:      Your Company
 * License:     GPL v2 or later
 * Text Domain: site-audit-report
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SAR_VERSION', '5.6.0' );
define( 'SAR_PLUGIN_FILE', __FILE__ );
define( 'SAR_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SAR_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once SAR_PLUGIN_DIR . 'includes/class-sar-render.php';
require_once SAR_PLUGIN_DIR . 'includes/class-sar-auto-scanner.php';
require_once SAR_PLUGIN_DIR . 'includes/class-sar-auto.php';

function sar_init_plugin() {
	new SAR_Auto();
}
add_action( 'plugins_loaded', 'sar_init_plugin' );

function sar_activate_plugin() {
	$auto = new SAR_Auto();
	$auto->add_rewrite();
	flush_rewrite_rules();

	if ( ! wp_next_scheduled( SAR_Auto::CRON_HOOK ) ) {
		wp_schedule_event( time(), 'daily', SAR_Auto::CRON_HOOK );
	}
}
register_activation_hook( __FILE__, 'sar_activate_plugin' );

function sar_deactivate_plugin() {
	flush_rewrite_rules();
	wp_clear_scheduled_hook( SAR_Auto::CRON_HOOK );
}
register_deactivation_hook( __FILE__, 'sar_deactivate_plugin' );

function sar_register_assets() {
	wp_register_style( 'sar-report-css', SAR_PLUGIN_URL . 'assets/css/report.css', array(), SAR_VERSION );
}
add_action( 'wp_enqueue_scripts', 'sar_register_assets' );
