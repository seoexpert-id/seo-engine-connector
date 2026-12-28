<?php

declare(strict_types=1);

namespace SEOEngine\Connector;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Plugin bootstrap: wires the REST routes and the settings screen.
 */
final class Plugin
{
    private static ?Plugin $instance = null;

    public static function instance(): Plugin
    {
        return self::$instance ??= new self();
    }

    public function boot(): void
    {
        add_action('rest_api_init', [Rest::class, 'register']);
        add_action('init', [Indexnow::class, 'serve'], 0);
        add_action('admin_menu', [Settings::class, 'register']);
        add_action('add_meta_boxes', [Editor::class, 'add_box'], 10, 2);
        add_action('rest_api_init', [Editor::class, 'routes']);
        add_action('rest_api_init', [Redirects::class, 'routes']);
        add_action('template_redirect', [Redirects::class, 'serve'], 1001);   // after old-slug, canonical and /admin, /login redirects (1000)
        add_filter('do_redirect_guess_404_permalink', [Redirects::class, 'let_guess']);   // but not after a slug guess that would take its place
        add_filter('update_plugins_' . Updates::HOST, [Updates::class, 'check'], 10, 3);
        add_filter('plugins_api', [Updates::class, 'info'], 10, 3);
        add_action('init', static function (): void {
            load_plugin_textdomain('seo-engine-connector', false, dirname(plugin_basename(SEC_FILE)) . '/languages');
        });
    }
}
