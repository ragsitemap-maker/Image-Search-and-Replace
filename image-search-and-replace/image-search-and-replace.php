<?php
/**
 * Plugin Name: Image Search and Replace
 * Description: Search images, replace uploads or reuse existing media, with reviewed reference updates and optional original cleanup.
 * Version: 1.6.18
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Mark
 * License: GPL-2.0-or-later
 * Text Domain: image-search-and-replace
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Both folder generations share stored data and must never boot together.
$isc_previous_plugin = 'image-search-and-change/image-search-and-change.php';
$isc_network_plugins = is_multisite() ? (array) get_site_option( 'active_sitewide_plugins', array() ) : array();
if ( in_array( $isc_previous_plugin, (array) get_option( 'active_plugins', array() ), true ) || isset( $isc_network_plugins[ $isc_previous_plugin ] ) || defined( 'ISC_VERSION' ) ) {
    register_activation_hook( __FILE__, static function () {
        wp_die( 'Deactivate the previous Image Search and Replace installation in the image-search-and-change folder before activating this copy. Saved searches and media will be retained.', 'Plugin activation blocked', array( 'back_link' => true ) );
    } );
    add_action( 'admin_notices', static function () {
        echo '<div class="notice notice-error"><p>Image Search and Replace is not running from its new folder because another installation is active. Deactivate the previous copy in the image-search-and-change folder, then activate this copy.</p></div>';
    } );
    unset( $isc_previous_plugin, $isc_network_plugins );
    return;
}
unset( $isc_previous_plugin, $isc_network_plugins );

define( 'ISC_VERSION', '1.6.18' );
require_once __DIR__ . '/includes/class-library.php';
require_once __DIR__ . '/includes/class-media-reference-map.php';
require_once __DIR__ . '/includes/class-references.php';
require_once __DIR__ . '/includes/class-replacer.php';
require_once __DIR__ . '/includes/class-usage.php';
require_once __DIR__ . '/includes/class-tracking.php';
require_once __DIR__ . '/includes/class-track-admin.php';
require_once __DIR__ . '/includes/class-admin.php';
register_activation_hook( __FILE__, array( '\ISC\Tracking', 'install' ) );
register_deactivation_hook( __FILE__, array( '\ISC\Tracking', 'deactivate' ) );
\ISC\Tracking::boot_queue();
\ISC\Track_Admin::boot();
\ISC\Admin::boot( __FILE__ );
