<?php
/**
 * Remove every option the connector created, its 404 log and its redirects. Tokens die with the plugin;
 * SEO Engine will ask for a new one if the plugin is reinstalled.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

foreach (['sec_token_hash', 'sec_token_hint', 'sec_token_created', 'sec_token_expires', 'sec_token_lifetime_days', 'sec_service_user', 'sec_header_secret', 'sec_editor_key', 'sec_app_url', 'sec_last_seen', 'sec_write_log', 'sec_indexnow_key', 'sec_redirects', 'sec_404_db'] as $option) {
    delete_option($option);
}

global $wpdb;
$wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'sec_404');
