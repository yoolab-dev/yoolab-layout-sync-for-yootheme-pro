<?php
/**
 * Plugin Name: Yoolab Layout Sync for YOOtheme Pro
 * Plugin URI: https://github.com/yoolab-dev/yoolab-layout-sync-for-yootheme-pro
 * Description: Version history, restore and a concurrent-save guard for YOOtheme Pro settings, templates, library and page layouts. Not affiliated with YOOtheme GmbH.
 * Version: {{VERSION}}
 * Author: Yoolab
 * Author URI: https://yoolab.dev
 * License: MIT
 * License URI: https://opensource.org/license/mit
 * Text Domain: yoolab-layout-sync-for-yootheme-pro
 * Domain Path: /languages
 * Requires at least: 7.2
 * Requires PHP: 8.4
 * Update URI: https://github.com/yoolab-dev/yoolab-layout-sync-for-yootheme-pro
 */

defined('ABSPATH') || exit();

use LayoutSync\Guard;
use LayoutSync\Wordpress\Cli;
use LayoutSync\Wordpress\OlderCopy;
use LayoutSync\Wordpress\Privacy;
use LayoutSync\Wordpress\Schema;
use YOOtheme\Application;

use function YOOtheme\app;

// WordPress reads the .mo file of the exact language only: German (formal), Mexican Spanish and the like get ours.
add_filter('load_textdomain_mofile', static function ($file, $domain) {
    if ($domain !== 'yoolab-layout-sync-for-yootheme-pro' || !is_string($file) || is_file($file) || preg_match('/-(de|es|pt)_\w+\.mo$/D', $file, $language) !== 1) {
        return $file;
    }

    return __DIR__ . '/languages/yoolab-layout-sync-for-yootheme-pro-' . ['de' => 'de_DE', 'es' => 'es_ES', 'pt' => 'pt_BR'][$language[1]] . '.mo';
}, 10, 2);

// First and on its own, so a release that breaks can still be replaced from the dashboard. Not in a WordPress.org build.
if (is_file(__DIR__ . '/modules/layoutsync-wordpress/src/Updates.php')) {
    require_once __DIR__ . '/modules/layoutsync-wordpress/src/Updates.php';
    (new \LayoutSync\Wordpress\Updates(
        plugin_basename(__FILE__),
        'https://github.com/yoolab-dev/yoolab-layout-sync-for-yootheme-pro',
        'yoolab-layout-sync-for-yootheme-pro',
        'Yoolab Layout Sync for YOOtheme Pro',
    ))->register();
}

// Up to 0.3.0 the plugin lived in the folder "layout-sync", so WordPress lists both. This copy waits until
// the older one is deactivated, and keeps the history and settings when that one is deleted.
$layout_sync_older = __DIR__ . '/modules/layoutsync-wordpress/src/OlderCopy.php';
try {
    // Requiring a missing file ends the request; no catch would see it. Reported below.
    if (is_file($layout_sync_older)) {
        require_once $layout_sync_older;
    }
} catch (\Throwable) { // cut short: reported below as well
}

if (class_exists(OlderCopy::class, false)) {
    add_action('pre_uninstall_plugin', [OlderCopy::class, 'beforeUninstall']);

    if (OlderCopy::isActive()) {
        add_action('admin_notices', [OlderCopy::class, 'notice']);
        add_action('network_admin_notices', [OlderCopy::class, 'notice']);

        return;
    }
}

register_deactivation_hook(__FILE__, static function (): void {
    wp_clear_scheduled_hook('layoutsync_prune');
});

// A damaged installation, an interrupted update for example: the site goes on without the plugin. Uses none of its files.
$layout_sync_failed = static function (\Throwable $e): void {
    error_log('layoutsync ' . json_encode(['event' => 'failed', 'level' => 'error', 'where' => 'boot', 'error' => $e::class, 'message' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine()], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    add_action('admin_notices', static function (): void {
        if (current_user_can('activate_plugins')) {
            printf(
                '<div class="notice notice-error"><p>%s</p></div>',
                esc_html__('Yoolab Layout Sync could not start. Your site and the customizer work as usual, but changes are not recorded until the plugin works again. The PHP error log has the reason; installing the plugin again usually repairs it.', 'yoolab-layout-sync-for-yootheme-pro'),
            );
        }
    });
};

try {
    class_exists(OlderCopy::class, false) || throw new \RuntimeException('Missing file: OlderCopy.php');
    is_file(__DIR__ . '/modules/layoutsync/autoload.php') || throw new \RuntimeException('Missing file: autoload.php');
    require_once __DIR__ . '/modules/layoutsync/autoload.php';
} catch (\Throwable $e) {
    $layout_sync_failed($e);

    return;
}

// Neither waits for YOOtheme Pro: the history stays when a site moves to another theme, and a network deletes its
// sites from the main site, whatever theme that one uses.
Guard::run('privacy', Privacy::register(...));
add_filter('wpmu_drop_tables', [Schema::class, 'withSite'], 10, 2);

// Based on the YOOtheme Starter Plugin entry file (MIT, see NOTICE).
add_action('after_setup_theme', static function () use ($layout_sync_failed): void {
    // YOOtheme Pro is not the active theme: stay inert, tell administrators why.
    if (!class_exists(Application::class, false)) {
        add_action('admin_notices', static function (): void {
            if (current_user_can('activate_plugins')) {
                printf(
                    '<div class="notice notice-warning"><p>%s</p></div>',
                    esc_html__('Yoolab Layout Sync for YOOtheme Pro does nothing: YOOtheme Pro is not the active theme.', 'yoolab-layout-sync-for-yootheme-pro'),
                );
            }
        });

        return;
    }

    try {
        Application::getInstance()->load(__DIR__ . '/modules/*/bootstrap.php');

        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::add_command('layoutsync', app(Cli::class));
        }
    } catch (\Throwable $e) {
        $layout_sync_failed($e);
    }
}, 20);
