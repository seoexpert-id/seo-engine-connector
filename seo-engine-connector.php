<?php
/**
 * Plugin Name:       SEO Engine Connector
 * Plugin URI:        https://seoexpert.id/
 * Description:       Connects this site to SEO Engine: site discovery, custom-field and structured-data export, the changes you approve in SEO Engine written back and reverted on request, images from your SEO Engine gallery brought into the Media Library, redirects and a 404 log. Works with any SEO plugin, ACF Pro or Secure Custom Fields, and any custom post types.
 * Version:           0.26.0
 * Update URI:        https://github.com/seoexpert-id/seo-engine-connector
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            SEO Engine
 * Author URI:        https://seoexpert.id/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       seo-engine-connector
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SEC_VERSION', '0.26.0');
define('SEC_FILE', __FILE__);
define('SEC_DIR', plugin_dir_path(__FILE__));
define('SEC_REST_NAMESPACE', 'seo-engine/v1');

/**
 * Autoload SEOEngine\Connector\ClassName from includes/class-classname.php.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'SEOEngine\\Connector\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $name = strtolower(str_replace('_', '-', substr($class, strlen($prefix))));
    $file = SEC_DIR . 'includes/class-' . $name . '.php';
    if (is_file($file)) {
        require $file;
    }
});

add_action('plugins_loaded', static function (): void {
    if (version_compare(PHP_VERSION, '8.1', '<')) {
        add_action('admin_notices', static function (): void {
            echo '<div class="notice notice-error"><p>SEO Engine Connector requires PHP 8.1 or newer.</p></div>';
        });
        return;
    }
    \SEOEngine\Connector\Plugin::instance()->boot();
});
