<?php
/**
 * Uninstall cleanup for Amazer Visitor Intelligence.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

$amazer_via_options = array(
    'amazer_via_tracking_enabled',
    'amazer_via_store_api_key',
    'amazer_via_pending_hits',
    'amazer_via_central_api_url',
    'amazer_via_opportunity_url',
    'amazer_via_high_intent_urls',
    'amazer_via_opportunity_duration',
    'amazer_via_conversion_urls',
    'amazer_via_slipped_enabled',
    'amazer_via_slipped_window',
    'amazer_via_competitor_urls',
);

foreach ( $amazer_via_options as $amazer_via_opt ) {
    delete_option( $amazer_via_opt );
}

wp_clear_scheduled_hook( 'amazer_via_five_minute_batch_sync' );
