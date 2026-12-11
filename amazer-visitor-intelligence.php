<?php
/**
 * Plugin Name: Amazer Visitor Intelligence
 * Plugin URI: https://amazerinc.com/amazer-analytics.html
 * Description: Real-time B2B visitor tracking and corporate reverse-IP identification. Reveal visiting company names, corporate IPs, and pages without forms.
 * Version: 1.0.4
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Author: Amazer
 * Author URI: https://amazerinc.com/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: amazer-visitor-intelligence
 */

// Deny direct script execution
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'AMAZER_VIA_VERSION', '1.0.4' );
define( 'AMAZER_VIA_PLUGIN_FILE', __FILE__ );
define( 'AMAZER_VIA_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'AMAZER_VIA_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// Load Central Environment Master Configuration (Switch local vs live in config.php)
if ( file_exists( AMAZER_VIA_PLUGIN_DIR . 'config.php' ) ) {
    require_once AMAZER_VIA_PLUGIN_DIR . 'config.php';
}

/**
 * Helper to retrieve Central Backend API URL.
 * Reads environment from config.php ('local' vs 'live'), with optional wp-config.php constant override.
 */
function amazer_via_get_api_url() {
    // 1. Manual override via wp-config.php constant if explicitly defined
    if ( defined( 'AMAZER_VIA_CENTRAL_API_URL' ) && ! empty( AMAZER_VIA_CENTRAL_API_URL ) ) {
        return untrailingslashit( esc_url_raw( AMAZER_VIA_CENTRAL_API_URL ) );
    }

    if ( defined( 'SVT_CENTRAL_API_URL' ) && ! empty( SVT_CENTRAL_API_URL ) ) {
        return untrailingslashit( esc_url_raw( SVT_CENTRAL_API_URL ) );
    }

    // 2. Local Development API when AMAZER_ENVIRONMENT is 'local'
    if ( defined( 'AMAZER_ENVIRONMENT' ) && 'local' === strtolower( (string) AMAZER_ENVIRONMENT ) && defined( 'AMAZER_LOCAL_API_URL' ) && ! empty( AMAZER_LOCAL_API_URL ) ) {
        return untrailingslashit( esc_url_raw( AMAZER_LOCAL_API_URL ) );
    }

    // 3. Live Production Cloud API
    return defined( 'AMAZER_LIVE_API_URL' ) ? untrailingslashit( AMAZER_LIVE_API_URL ) : 'https://api.amazerinc.com';
}

/**
 * Resolve an API endpoint path against the configured base URL without duplicating /api/.
 */
function amazer_via_build_api_endpoint( $path ) {
    $base_url   = untrailingslashit( amazer_via_get_api_url() );
    $clean_path = ltrim( (string) $path, '/' );

    if ( '/amazer-api' === substr( $base_url, -11 ) || '/api' === substr( $base_url, -4 ) ) {
        $clean_path = preg_replace( '#^api/#i', '', $clean_path );
    }

    return $base_url . '/' . $clean_path;
}

/**
 * Non-destructive migration for saved Central API URL in wp_options.
 * Updates legacy backend URLs to https://api.amazerinc.com without altering any other options.
 */
function amazer_via_maybe_migrate_api_url_option() {
    $saved_url = get_option( 'amazer_via_central_api_url', '' );
    if ( is_string( $saved_url ) && '' !== $saved_url ) {
        $normalized = strtolower( untrailingslashit( trim( $saved_url ) ) );
        $legacy_urls = array(
            'https://apps.plestarinc.com:3011',
            'http://apps.plestarinc.com:3011',
            'https://apps.plestarinc.com/amazer-api',
        );
        if ( in_array( $normalized, $legacy_urls, true ) ) {
            update_option( 'amazer_via_central_api_url', 'https://api.amazerinc.com' );
        }
    }
}
add_action( 'plugins_loaded', 'amazer_via_maybe_migrate_api_url_option' );

/**
 * Add direct Dashboard link on the Plugins list screen
 */
function amazer_via_add_action_links( $links ) {
    $dashboard_link = sprintf(
        '<a href="%s">%s</a>',
        esc_url( admin_url( 'admin.php?page=amazer-visitor-intelligence' ) ),
        esc_html__( 'Dashboard', 'amazer-visitor-intelligence' )
    );
    array_unshift( $links, $dashboard_link );
    return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'amazer_via_add_action_links' );

/**
 * ----------------------------------------------------------------------------
 * 5-Minute Batch Sync Cron & Local Queue (Reduces API Requests & Server Cost)
 * ----------------------------------------------------------------------------
 * Storefront visits are logged locally in WordPress with zero external network latency.
 * Every 5 minutes, WordPress flushes queued visits in ONE single consolidated batch to the DB.
 */
function amazer_via_add_five_minute_cron_interval( $schedules ) {
    $schedules['five_minutes'] = array(
        'interval' => 300, // 300 seconds = 5 minutes
        'display'  => __( 'Every 5 Minutes', 'amazer-visitor-intelligence' ),
    );
    return $schedules;
}
add_filter( 'cron_schedules', 'amazer_via_add_five_minute_cron_interval' );

function amazer_via_schedule_batch_sync() {
    if ( ! wp_next_scheduled( 'amazer_via_five_minute_batch_sync' ) ) {
        wp_schedule_event( time(), 'five_minutes', 'amazer_via_five_minute_batch_sync' );
    }
}
add_action( 'init', 'amazer_via_schedule_batch_sync' );

/**
 * Register local REST route for lightweight storefront telemetry logging.
 * Logs hits locally without firing an external cloud API call on every page view.
 */
function amazer_via_register_local_log_route() {
    register_rest_route( 'amazer-via/v1', '/log', array(
        'methods'             => 'POST',
        'callback'            => 'amazer_via_handle_local_log',
        'permission_callback' => '__return_true',
    ) );
}
add_action( 'rest_api_init', 'amazer_via_register_local_log_route' );

function amazer_via_handle_local_log( WP_REST_Request $request ) {
    if ( 'yes' !== get_option( 'amazer_via_tracking_enabled', 'no' ) ) {
        return new WP_REST_Response( array( 'status' => 'skipped_consent' ), 200 );
    }

    $params = $request->get_json_params();
    if ( empty( $params ) ) {
        $params = $request->get_body_params();
    }

    $visitor_ip = '';
    if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
        $visitor_ip = sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) );
    } elseif ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
        $parts = explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) );
        $visitor_ip = trim( $parts[0] );
    } elseif ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
        $visitor_ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
    }

    $allowed_statuses = array( 'measured', 'estimated', 'unavailable' );
    $raw_status = sanitize_text_field( $params['tracking_status'] ?? 'estimated' );
    $tracking_status = in_array( $raw_status, $allowed_statuses, true ) ? $raw_status : 'estimated';

    $hit = array(
        'visitor_ip'              => $visitor_ip,
        'visitor_id'              => sanitize_text_field( $params['visitor_id'] ?? '' ),
        'page_url'                => esc_url_raw( $params['page_url'] ?? '/' ),
        'page_title'              => sanitize_text_field( $params['page_title'] ?? '' ),
        'referrer'                => sanitize_text_field( $params['referrer'] ?? 'Direct Navigation' ),
        'screen_res'              => sanitize_text_field( $params['screen_res'] ?? '1920x1080' ),
        'browser'                 => sanitize_text_field( $params['browser'] ?? 'Chrome' ),
        'duration_seconds'        => max( 1, intval( $params['duration_seconds'] ?? 60 ) ),
        'active_duration_seconds' => isset( $params['active_duration_seconds'] ) ? max( 0, intval( $params['active_duration_seconds'] ) ) : null,
        'visit_start_at'          => ! empty( $params['visit_start_at'] ) ? sanitize_text_field( $params['visit_start_at'] ) : null,
        'visit_end_at'            => ! empty( $params['visit_end_at'] ) ? sanitize_text_field( $params['visit_end_at'] ) : null,
        'tracking_status'         => $tracking_status,
        'event_uid'               => ! empty( $params['event_uid'] ) ? sanitize_text_field( $params['event_uid'] ) : null,
        'visited_at'              => gmdate( 'c' ),
    );

    // Buffer to WordPress options with autoload disabled (no direct file operations)
    $pending_hits = get_option( 'amazer_via_pending_hits', array() );
    if ( ! is_array( $pending_hits ) ) {
        $pending_hits = array();
    }

    // Keep buffer bounded to latest 500 hits
    if ( count( $pending_hits ) >= 500 ) {
        array_shift( $pending_hits );
    }
    $pending_hits[] = $hit;

    update_option( 'amazer_via_pending_hits', $pending_hits, false );

    return new WP_REST_Response( array( 'success' => true, 'queued' => true ), 200 );
}

/**
 * Flush all pending local hits in ONE single batch API request to the central DB
 */
function amazer_via_flush_pending_hits() {
    if ( 'yes' !== get_option( 'amazer_via_tracking_enabled', 'no' ) ) {
        return 0;
    }

    $hits = get_option( 'amazer_via_pending_hits', array() );
    if ( empty( $hits ) || ! is_array( $hits ) ) {
        return 0;
    }

    // Clear queue atomically before sending
    delete_option( 'amazer_via_pending_hits' );

    $batch_endpoint = amazer_via_build_api_endpoint( 'api/v1/track/batch' );
    $payload = array(
        'target_store' => esc_url_raw( get_site_url() ),
        'hits'         => $hits,
    );

    $response = wp_remote_post( $batch_endpoint, array(
        'method'      => 'POST',
        'timeout'     => 15,
        'redirection' => 2,
        'headers'     => array( 'Content-Type' => 'application/json' ),
        'body'        => wp_json_encode( $payload ),
    ) );

    if ( ! is_wp_error( $response ) && wp_remote_retrieve_response_code( $response ) === 200 ) {
        return count( $hits );
    } else {
        // Network or server temporarily unreachable; restore unsynced hits back into pending queue
        $current = get_option( 'amazer_via_pending_hits', array() );
        if ( is_array( $current ) ) {
            $merged = array_merge( $hits, $current );
            update_option( 'amazer_via_pending_hits', array_slice( $merged, -500 ), false );
        } else {
            update_option( 'amazer_via_pending_hits', $hits, false );
        }
        return 0;
    }
}
add_action( 'amazer_via_five_minute_batch_sync', 'amazer_via_flush_pending_hits' );

/**
 * On-demand flush AJAX handler for instant dashboard refresh
 */
function amazer_via_ajax_flush_batch() {
    check_ajax_referer( 'amazer_via_nonce', 'nonce' );
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
    }
    $count = amazer_via_flush_pending_hits();
    $remaining = array();
    if ( 0 === (int) $count && 'yes' === get_option( 'amazer_via_tracking_enabled', 'no' ) ) {
        $pending = get_option( 'amazer_via_pending_hits', array() );
        if ( is_array( $pending ) && ! empty( $pending ) ) {
            $remaining = $pending;
        }
    }
    wp_send_json_success( array(
        'synced_count' => (int) $count,
        'pending_hits' => $remaining,
    ) );
}
add_action( 'wp_ajax_amazer_via_flush_batch', 'amazer_via_ajax_flush_batch' );

/**
 * AJAX Handler: Clear pending hits after browser fallback batch sync succeeds
 */
function amazer_via_ajax_clear_pending_hits() {
    check_ajax_referer( 'amazer_via_nonce', 'nonce' );
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
    }
    delete_option( 'amazer_via_pending_hits' );
    wp_send_json_success( array( 'cleared' => true ) );
}
add_action( 'wp_ajax_amazer_via_clear_pending_hits', 'amazer_via_ajax_clear_pending_hits' );

/**
 * AJAX Handler: Persist store API key after browser fallback activation succeeds
 */
function amazer_via_ajax_save_store_api_key() {
    check_ajax_referer( 'amazer_via_nonce', 'nonce' );
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
    }
    if ( 'yes' !== get_option( 'amazer_via_tracking_enabled', 'no' ) ) {
        wp_send_json_error( array( 'message' => 'Tracking not enabled' ), 400 );
    }
    $key = isset( $_POST['store_api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['store_api_key'] ) ) : '';
    if ( ! empty( $key ) ) {
        update_option( 'amazer_via_store_api_key', $key, false );
    }
    wp_send_json_success( array( 'saved' => ! empty( $key ) ) );
}
add_action( 'wp_ajax_amazer_via_save_store_api_key', 'amazer_via_ajax_save_store_api_key' );

/**
 * ----------------------------------------------------------------------------
 * Storefront Telemetry Tracker (wp_enqueue_scripts)
 * ----------------------------------------------------------------------------
 * Buffers telemetry locally in WordPress; flushes to central DB every 5 minutes.
 */
function amazer_via_enqueue_storefront_tracker() {
    // Strictly skip admin, cron, ajax, or REST calls
    if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
        return;
    }

    // Do not track the store owner when browsing their own site
    if ( current_user_can( 'manage_options' ) ) {
        return;
    }

    // Prior explicit user consent check as per WordPress Guideline 7:
    // Storefront telemetry must NOT run automatically on activation without explicit opt-in.
    if ( 'yes' !== get_option( 'amazer_via_tracking_enabled', 'no' ) ) {
        return;
    }

    $local_endpoint  = esc_url_raw( rest_url( 'amazer-via/v1/log' ) );
    $remote_endpoint = amazer_via_build_api_endpoint( 'api/v1/track' );
    $store_url       = esc_url_raw( get_site_url() );

    wp_register_script( 'amazer-via-tracker', false, array(), AMAZER_VIA_VERSION, true );
    wp_enqueue_script( 'amazer-via-tracker' );

    $tracker_js = "(function() {
        'use strict';
        try {
            var storageKey = '_amazer_via_vid';
            var cookieName = 'amz_vid';
            var getCookie = function(name) {
                try {
                    var parts = ('; ' + document.cookie).split('; ' + name + '=');
                    if (parts.length === 2) return decodeURIComponent(parts.pop().split(';').shift());
                } catch (e) {}
                return null;
            };
            var setCookie = function(name, val, maxAgeSec) {
                try {
                    var secure = window.location.protocol === 'https:' ? '; Secure' : '';
                    document.cookie = name + '=' + encodeURIComponent(val) + '; Max-Age=' + maxAgeSec + '; Path=/; SameSite=Lax' + secure;
                } catch (e) {}
            };

            var visitorId = getCookie(cookieName);
            if (!visitorId) {
                try {
                    visitorId = window.localStorage.getItem(storageKey);
                } catch (e) {}
            }

            if (!visitorId) {
                visitorId = 'v_' + Math.random().toString(36).substring(2, 12) + '_' + Date.now();
            }

            // Persist in both first-party cookie (365 days) and localStorage so IP changes stay linked
            setCookie(cookieName, visitorId, 31536000);
            try {
                window.localStorage.setItem(storageKey, visitorId);
            } catch (e) {}

            var ua = navigator.userAgent || '';
            var browser = 'Chrome';
            if (ua.indexOf('Firefox') > -1) browser = 'Firefox';
            else if (ua.indexOf('Safari') > -1 && ua.indexOf('Chrome') === -1) browser = 'Safari';
            else if (ua.indexOf('Edg') > -1) browser = 'Edge';

            var startTime = Date.now();
            var visitStartIso = new Date(startTime).toISOString();
            var eventUid = 'wp_' + visitorId + '_' + startTime + '_' + Math.random().toString(36).slice(2, 7);
            var activeAccumMs = 0;
            var activeResumeAt = document.visibilityState === 'visible' ? startTime : null;
            var lastInteractionAt = startTime;
            var IDLE_TIMEOUT_MS = 30000;
            var dwellSent = false;

            var markInteraction = function() {
                var now = Date.now();
                if (document.visibilityState === 'visible') {
                    if (activeResumeAt !== null && (now - lastInteractionAt <= IDLE_TIMEOUT_MS)) {
                        activeAccumMs += Math.max(0, Math.min(now - activeResumeAt, IDLE_TIMEOUT_MS));
                    }
                    activeResumeAt = now;
                }
                lastInteractionAt = now;
            };
            ['mousemove', 'keydown', 'scroll', 'click', 'touchstart'].forEach(function(evt) {
                window.addEventListener(evt, markInteraction, { passive: true });
            });

            var snapshotActiveSec = function(now) {
                var totalMs = activeAccumMs;
                if (document.visibilityState === 'visible' && activeResumeAt !== null && (now - lastInteractionAt <= IDLE_TIMEOUT_MS)) {
                    totalMs += Math.max(0, Math.min(now - activeResumeAt, IDLE_TIMEOUT_MS));
                }
                return Math.max(1, Math.round(totalMs / 1000));
            };

            var payload = {
                event_uid: eventUid,
                visitor_id: visitorId,
                store_url: " . wp_json_encode( $store_url ) . ",
                target_store: " . wp_json_encode( $store_url ) . ",
                page_title: document.title || '',
                page_url: window.location.pathname || '/',
                referrer: document.referrer || 'Direct Navigation',
                screen_res: (window.screen ? window.screen.width + 'x' + window.screen.height : 'unknown'),
                browser: browser,
                duration_seconds: 1,
                active_duration_seconds: 1,
                visit_start_at: visitStartIso,
                visit_end_at: null,
                tracking_status: 'measured',
                timestamp: visitStartIso
            };

            var localUrl = " . wp_json_encode( $local_endpoint ) . ";
            var remoteUrl = " . wp_json_encode( $remote_endpoint ) . ";
            var sendPayload = function(bodyObj) {
                var str = JSON.stringify(bodyObj);
                var sent = false;
                if (typeof navigator.sendBeacon === 'function') {
                    try {
                        sent = navigator.sendBeacon(localUrl, new Blob([str], { type: 'application/json' }));
                    } catch (err) {
                        sent = false;
                    }
                }
                if (!sent && typeof fetch === 'function') {
                    fetch(localUrl, {
                        method: 'POST',
                        keepalive: true,
                        headers: { 'Content-Type': 'application/json' },
                        body: str
                    }).catch(function() {
                        fetch(remoteUrl, {
                            method: 'POST',
                            keepalive: true,
                            credentials: 'omit',
                            headers: { 'Content-Type': 'application/json' },
                            body: str
                        }).catch(function() {
                            if (typeof navigator.sendBeacon === 'function') {
                                navigator.sendBeacon(remoteUrl, new Blob([str], { type: 'application/json' }));
                            }
                        });
                    });
                }
            };

            var sendDwellBeacon = function() {
                if (dwellSent) return;
                dwellSent = true;
                var now = Date.now();
                var activeSec = snapshotActiveSec(now);
                var endIso = new Date(now).toISOString();
                sendPayload({
                    event_uid: eventUid,
                    visitor_id: visitorId,
                    store_url: " . wp_json_encode( $store_url ) . ",
                    target_store: " . wp_json_encode( $store_url ) . ",
                    page_title: document.title || '',
                    page_url: window.location.pathname || '/',
                    referrer: document.referrer || 'Direct Navigation',
                    screen_res: (window.screen ? window.screen.width + 'x' + window.screen.height : 'unknown'),
                    browser: browser,
                    duration_seconds: activeSec,
                    active_duration_seconds: activeSec,
                    visit_start_at: visitStartIso,
                    visit_end_at: endIso,
                    tracking_status: 'measured',
                    timestamp: endIso
                });
            };
            window.addEventListener('visibilitychange', function() {
                var now = Date.now();
                if (document.visibilityState === 'hidden') {
                    if (activeResumeAt !== null && (now - lastInteractionAt <= IDLE_TIMEOUT_MS)) {
                        activeAccumMs += Math.max(0, Math.min(now - activeResumeAt, IDLE_TIMEOUT_MS));
                    }
                    activeResumeAt = null;
                    sendDwellBeacon();
                } else {
                    activeResumeAt = now;
                    lastInteractionAt = now;
                }
            });
            window.addEventListener('pagehide', sendDwellBeacon);
            window.addEventListener('beforeunload', sendDwellBeacon);
        } catch (ex) {}
    })();";

    wp_add_inline_script( 'amazer-via-tracker', $tracker_js );
}
add_action( 'wp_enqueue_scripts', 'amazer_via_enqueue_storefront_tracker' );

/**
 * ----------------------------------------------------------------------------
 * WordPress Admin Menu & Asset Enqueuing
 * ----------------------------------------------------------------------------
 */
function amazer_via_register_admin_dashboard_menu() {
    add_menu_page(
        __( 'Amazer Visitor Intelligence', 'amazer-visitor-intelligence' ),
        __( 'Amazer Visitor Intelligence', 'amazer-visitor-intelligence' ),
        'manage_options',
        'amazer-visitor-intelligence',
        'amazer_via_render_dashboard_container',
        'dashicons-visibility',
        30
    );

    // Primary Submenus: Dashboard, Visitors, High Intent Visitors, Conversion, Lost Conversion, Visitors Overlap, Firmography, Settings
    $submenus = array(
        'dashboard'    => __( 'Dashboard', 'amazer-visitor-intelligence' ),
        'traffic'      => __( 'Visitors', 'amazer-visitor-intelligence' ),
        'high_intent'  => __( 'High Intent Visitors', 'amazer-visitor-intelligence' ),
        'conversion'   => __( 'Conversion', 'amazer-visitor-intelligence' ),
        'slipped'      => __( 'Lost Conversion', 'amazer-visitor-intelligence' ),
        'footprint'    => __( 'Visitors Overlap', 'amazer-visitor-intelligence' ),
        'firmographic' => __( 'Identified', 'amazer-visitor-intelligence' ),
        'lead'         => __( 'Leads', 'amazer-visitor-intelligence' ),
        'settings'     => __( 'Settings', 'amazer-visitor-intelligence' ),
    );

    foreach ( $submenus as $tab_slug => $tab_title ) {
        $page_slug = ( 'dashboard' === $tab_slug ) ? 'amazer-visitor-intelligence' : 'amazer-visitor-intelligence-' . $tab_slug;
        add_submenu_page(
            'amazer-visitor-intelligence',
            $tab_title . ' &lsaquo; ' . __( 'Amazer Visitor Intelligence', 'amazer-visitor-intelligence' ),
            $tab_title,
            'manage_options',
            $page_slug,
            'amazer_via_render_dashboard_container'
        );
    }
}
add_action( 'admin_menu', 'amazer_via_register_admin_dashboard_menu' );

/**
 * Ensure this storefront is registered with the Central Backend and holds its unique store_api_key.
 */
function amazer_via_get_store_api_key() {
    $key = get_option( 'amazer_via_store_api_key', '' );
    if ( ! empty( $key ) ) {
        return $key;
    }

    // Do not contact external servers before explicit user opt-in consent (WordPress Guidelines 7 & 9).
    if ( 'yes' !== get_option( 'amazer_via_tracking_enabled', 'no' ) ) {
        return '';
    }

    $activate_url = amazer_via_build_api_endpoint( 'api/v1/store/activate' );
    $response     = wp_remote_post( $activate_url, array(
        'method'  => 'POST',
        'timeout' => 8,
        'headers' => array( 'Content-Type' => 'application/json' ),
        'body'    => wp_json_encode( array(
            'site_url'  => esc_url_raw( get_site_url() ),
            'site_name' => get_bloginfo( 'name' ),
        ) ),
    ) );

    if ( ! is_wp_error( $response ) && wp_remote_retrieve_response_code( $response ) === 200 ) {
        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! empty( $body['store_api_key'] ) ) {
            $key = sanitize_text_field( $body['store_api_key'] );
            update_option( 'amazer_via_store_api_key', $key, false );
            return $key;
        }
    }

    return '';
}

/**
 * Enqueue Dashboard Assets on plugin page
 */
function amazer_via_enqueue_admin_assets( $hook_suffix ) {
    if ( strpos( (string) $hook_suffix, 'amazer-visitor-intelligence' ) === false ) {
        return;
    }

    $initial_tab = 'dashboard';
    if ( strpos( (string) $hook_suffix, 'traffic' ) !== false ) {
        $initial_tab = 'traffic';
    } elseif ( strpos( (string) $hook_suffix, 'firmographic' ) !== false ) {
        $initial_tab = 'firmographic';
    } elseif ( strpos( (string) $hook_suffix, 'lead' ) !== false ) {
        $initial_tab = 'lead';
    } elseif ( strpos( (string) $hook_suffix, 'high_intent' ) !== false || strpos( (string) $hook_suffix, 'opportunity' ) !== false ) {
        $initial_tab = 'high_intent';
    } elseif ( strpos( (string) $hook_suffix, 'conversion' ) !== false ) {
        $initial_tab = 'conversion';
    } elseif ( strpos( (string) $hook_suffix, 'demographic' ) !== false ) {
        $initial_tab = 'demographic';
    } elseif ( strpos( (string) $hook_suffix, 'footprint' ) !== false ) {
        $initial_tab = 'footprint';
    } elseif ( strpos( (string) $hook_suffix, 'slipped' ) !== false ) {
        $initial_tab = 'slipped';
    } elseif ( strpos( (string) $hook_suffix, 'settings' ) !== false ) {
        $initial_tab = 'settings';
    }

    $bundle_js      = AMAZER_VIA_PLUGIN_DIR . 'dist/bundle.js';
    $bundle_css     = file_exists( AMAZER_VIA_PLUGIN_DIR . 'dist/index.css' ) ? AMAZER_VIA_PLUGIN_DIR . 'dist/index.css' : AMAZER_VIA_PLUGIN_DIR . 'dist/bundle.css';
    $bundle_css_url = file_exists( AMAZER_VIA_PLUGIN_DIR . 'dist/index.css' ) ? AMAZER_VIA_PLUGIN_URL . 'dist/index.css' : AMAZER_VIA_PLUGIN_URL . 'dist/bundle.css';
    $bundle_js_ver  = file_exists( $bundle_js ) ? (string) filemtime( $bundle_js ) : AMAZER_VIA_VERSION;
    $bundle_css_ver = file_exists( $bundle_css ) ? (string) filemtime( $bundle_css ) : AMAZER_VIA_VERSION;

    if ( file_exists( $bundle_css ) ) {
        wp_enqueue_style(
            'amazer-via-bundle-css',
            $bundle_css_url,
            array(),
            $bundle_css_ver
        );
    }

    if ( file_exists( $bundle_js ) ) {
        wp_enqueue_script(
            'amazer-via-bundle-js',
            AMAZER_VIA_PLUGIN_URL . 'dist/bundle.js',
            array( 'wp-element' ),
            $bundle_js_ver,
            true
        );

        wp_localize_script( 'amazer-via-bundle-js', 'amazerViSettings', array(
            'initialTab'          => $initial_tab,
            'storeUrl'            => esc_url( get_site_url() ),
            'apiUrl'              => amazer_via_get_api_url(),
            'environment'         => defined( 'AMAZER_ENVIRONMENT' ) ? AMAZER_ENVIRONMENT : 'local',
            'siteName'            => get_bloginfo( 'name' ),
            'ajaxUrl'             => admin_url( 'admin-ajax.php' ),
            'nonce'               => wp_create_nonce( 'amazer_via_nonce' ),
            'trackingEnabled'     => get_option( 'amazer_via_tracking_enabled', 'no' ),
            'opportunityUrl'      => get_option( 'amazer_via_opportunity_url', '/pricing' ),
            'highIntentUrls'      => get_option( 'amazer_via_high_intent_urls', '/pricing, /product/industrial-turbine-sensor, /checkout, /four-plans, /contact-sales' ),
            'opportunityDuration' => (int) get_option( 'amazer_via_opportunity_duration', 60 ),
            'conversionUrls'      => get_option( 'amazer_via_conversion_urls', '/thank-you, /order-received, /order-confirmed, /checkout/success, /checkout' ),
            'slippedEnabled'      => get_option( 'amazer_via_slipped_enabled', 'yes' ),
            'slippedWindow'       => get_option( 'amazer_via_slipped_window', '48h' ),
            'competitorUrls'      => get_option( 'amazer_via_competitor_urls', '' ),
            'storeApiKey'         => amazer_via_get_store_api_key(),
        ) );
    }
}
add_action( 'admin_enqueue_scripts', 'amazer_via_enqueue_admin_assets' );

/**
 * Filter script tag to output type="module" for Vite ES module bundle
 */
function amazer_via_enable_es_module_script( $tag, $handle, $src ) {
    if ( 'amazer-via-bundle-js' === $handle && false === strpos( $tag, 'type="module"' ) ) {
        $tag = str_replace( '<script ', '<script type="module" ', $tag );
    }
    return $tag;
}
add_filter( 'script_loader_tag', 'amazer_via_enable_es_module_script', 10, 3 );

/**
 * AJAX Handler: Save Backend Endpoint
 */
function amazer_via_ajax_save_endpoint() {
    check_ajax_referer( 'amazer_via_nonce', 'nonce' );

    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
    }

    $api_url = isset( $_POST['api_url'] ) ? esc_url_raw( wp_unslash( $_POST['api_url'] ) ) : '';
    if ( ! empty( $api_url ) ) {
        update_option( 'amazer_via_central_api_url', $api_url );
    }

    wp_send_json_success( array(
        'message' => __( 'Endpoint configuration updated successfully.', 'amazer-visitor-intelligence' ),
        'apiUrl'  => get_option( 'amazer_via_central_api_url' ),
    ) );
}
add_action( 'wp_ajax_amazer_via_save_endpoint', 'amazer_via_ajax_save_endpoint' );

/**
 * AJAX Handler: Toggle Storefront Tracking Consent (Explicit User Opt-in)
 * Strictly complies with WordPress Guideline 7: Zero automatic telemetry without consent.
 */
function amazer_via_ajax_toggle_tracking() {
    check_ajax_referer( 'amazer_via_nonce', 'nonce' );

    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
    }

    $enabled = isset( $_POST['enabled'] ) && 'yes' === sanitize_text_field( wp_unslash( $_POST['enabled'] ) ) ? 'yes' : 'no';
    update_option( 'amazer_via_tracking_enabled', $enabled );

    $store_api_key = '';
    if ( 'yes' === $enabled ) {
        $store_api_key = amazer_via_get_store_api_key();
    } else {
        // Clear any queued hits when tracking is disabled so they cannot be sent later.
        delete_option( 'amazer_via_pending_hits' );
    }

    wp_send_json_success( array(
        'tracking_enabled' => $enabled,
        'store_api_key'    => $store_api_key,
        'message'          => 'yes' === $enabled
            ? __( 'Storefront visitor telemetry enabled successfully.', 'amazer-visitor-intelligence' )
            : __( 'Storefront visitor telemetry paused.', 'amazer-visitor-intelligence' ),
    ) );
}
add_action( 'wp_ajax_amazer_via_toggle_tracking', 'amazer_via_ajax_toggle_tracking' );

/**
 * AJAX Handler: Save Opportunity Tracking Settings
 */
function amazer_via_ajax_save_opportunity_settings() {
    check_ajax_referer( 'amazer_via_nonce', 'nonce' );

    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
    }

    $url      = isset( $_POST['opportunity_url'] ) ? sanitize_text_field( wp_unslash( $_POST['opportunity_url'] ) ) : '/pricing';
    $duration = isset( $_POST['opportunity_duration'] ) ? absint( wp_unslash( $_POST['opportunity_duration'] ) ) : 60;

    update_option( 'amazer_via_opportunity_url', $url );
    update_option( 'amazer_via_opportunity_duration', $duration );

    wp_send_json_success( array(
        'message'              => __( 'Opportunity tracking settings saved successfully.', 'amazer-visitor-intelligence' ),
        'opportunity_url'      => $url,
        'opportunity_duration' => $duration,
    ) );
}
add_action( 'wp_ajax_amazer_via_save_opportunity_settings', 'amazer_via_ajax_save_opportunity_settings' );

/**
 * AJAX Handler: Save High Intent URLs & Conversion URLs Settings
 */
function amazer_via_ajax_save_analytics_urls() {
    check_ajax_referer( 'amazer_via_nonce', 'nonce' );

    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
    }

    $high_intent_urls = isset( $_POST['high_intent_urls'] ) ? sanitize_textarea_field( wp_unslash( $_POST['high_intent_urls'] ) ) : '';
    $conversion_urls  = isset( $_POST['conversion_urls'] ) ? sanitize_textarea_field( wp_unslash( $_POST['conversion_urls'] ) ) : '';
    $duration         = isset( $_POST['opportunity_duration'] ) ? absint( wp_unslash( $_POST['opportunity_duration'] ) ) : 60;

    if ( ! empty( $high_intent_urls ) ) {
        update_option( 'amazer_via_high_intent_urls', $high_intent_urls );
        update_option( 'amazer_via_opportunity_url', $high_intent_urls );
    }
    if ( ! empty( $conversion_urls ) ) {
        update_option( 'amazer_via_conversion_urls', $conversion_urls );
    }
    if ( $duration > 0 ) {
        update_option( 'amazer_via_opportunity_duration', $duration );
    }

    wp_send_json_success( array(
        'message'              => __( 'Tracking URLs and thresholds updated successfully.', 'amazer-visitor-intelligence' ),
        'high_intent_urls'     => get_option( 'amazer_via_high_intent_urls' ),
        'conversion_urls'      => get_option( 'amazer_via_conversion_urls' ),
        'opportunity_duration' => (int) get_option( 'amazer_via_opportunity_duration', 60 ),
    ) );
}
add_action( 'wp_ajax_amazer_via_save_analytics_urls', 'amazer_via_ajax_save_analytics_urls' );

/**
 * AJAX Handler: Save Slipped Tracking Settings
 */
function amazer_via_ajax_save_slipped_settings() {
    check_ajax_referer( 'amazer_via_nonce', 'nonce' );

    if ( ! current_user_can( 'manage_options' ) ) {
        wp_send_json_error( array( 'message' => 'Unauthorized' ), 403 );
    }

    $enabled        = isset( $_POST['slipped_enabled'] ) && 'yes' === sanitize_text_field( wp_unslash( $_POST['slipped_enabled'] ) ) ? 'yes' : 'no';
    $window         = isset( $_POST['slipped_window'] ) ? sanitize_text_field( wp_unslash( $_POST['slipped_window'] ) ) : '48h';
    $competitor_urls = isset( $_POST['competitor_urls'] ) ? sanitize_textarea_field( wp_unslash( $_POST['competitor_urls'] ) ) : '';

    update_option( 'amazer_via_slipped_enabled', $enabled );
    update_option( 'amazer_via_slipped_window', $window );
    update_option( 'amazer_via_competitor_urls', $competitor_urls );

    // Sync competitor URLs to Central Backend so Staff Portal and High Intent Competitor Activity stay in sync
    $store_key = get_option( 'amazer_via_store_api_key', '' );
    $settings_endpoint = amazer_via_build_api_endpoint( 'api/v1/store/settings' );
    $headers = array( 'Content-Type' => 'application/json' );
    if ( ! empty( $store_key ) ) {
        $headers['x-store-key'] = $store_key;
    }
    wp_remote_post( $settings_endpoint, array(
        'method'      => 'POST',
        'timeout'     => 10,
        'redirection' => 2,
        'headers'     => $headers,
        'body'        => wp_json_encode( array(
            'siteUrl'  => esc_url_raw( get_site_url() ),
            'settings' => array(
                'slippedEnabled' => $enabled,
                'slippedWindow'  => $window,
                'competitorUrls' => $competitor_urls,
            ),
        ) ),
    ) );

    wp_send_json_success( array(
        'message'         => __( 'Slipped tracking preferences updated successfully.', 'amazer-visitor-intelligence' ),
        'slipped_enabled' => $enabled,
        'slipped_window'  => $window,
        'competitor_urls' => $competitor_urls,
    ) );
}
add_action( 'wp_ajax_amazer_via_save_slipped_settings', 'amazer_via_ajax_save_slipped_settings' );

/**
 * Render the React Dashboard Root Container
 */
function amazer_via_render_dashboard_container() {
    // Flush any pending 5-minute queue hits immediately so the merchant sees up-to-the-minute data
    amazer_via_flush_pending_hits();
    $bundle_js = AMAZER_VIA_PLUGIN_DIR . 'dist/bundle.js';
    ?>
    <div class="wrap amazer-via-admin-wrap" style="margin: 0; padding: 0;">
        <div id="amazer-via-dashboard-root">
            <?php if ( ! file_exists( $bundle_js ) ) : ?>
                <div style="padding: 24px; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; margin-top: 20px; max-width: 650px;">
                    <h2 style="margin-top: 0; color: #0f172a;"><?php esc_html_e( 'Amazer Visitor Intelligence Dashboard', 'amazer-visitor-intelligence' ); ?></h2>
                    <p style="color: #64748b;"><?php esc_html_e( 'Please compile assets to view the Amazer Visitor Intelligence dashboard:', 'amazer-visitor-intelligence' ); ?></p>
                    <pre style="background: #0f172a; color: #38bdf8; padding: 12px; border-radius: 6px;">npm run build</pre>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <?php
}
