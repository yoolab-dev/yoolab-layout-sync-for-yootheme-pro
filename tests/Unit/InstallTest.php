<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use LayoutSync\Wordpress\Schema;

require_once __DIR__ . '/../Fakes/joomla.php';
defined('_JEXEC') || define('_JEXEC', 1);
defined('JVERSION') || define('JVERSION', '6.2.2');

it('refuses a Joomla database its tables cannot be created on', function (string $server, string $type, bool $accepted) {
    Factory::$server = $server;
    Factory::$messages = [];
    $script = require __DIR__ . '/../../build/joomla/script.php';

    expect($script->preflight($type, new InstallerAdapter()))->toBe($accepted)
        ->and(Factory::$messages)->toBe($accepted ? [] : ["error: Yoolab Layout Sync for YOOtheme Pro needs a MySQL or MariaDB database (this site uses {$server}). Nothing was installed."]);
})->with([
    'MySQL or MariaDB' => ['mysql', 'install', true],
    'PostgreSQL, install' => ['postgresql', 'install', false],
    'PostgreSQL, update' => ['postgresql', 'update', false],
    'PostgreSQL, uninstall' => ['postgresql', 'uninstall', true],
]);

it('hands both tables to WordPress when a network deletes a site', function () {
    $GLOBALS['wpdb'] = new class {
        public string $prefix = 'wp_';

        public function get_blog_prefix(int $site): string
        {
            return "wp_{$site}_";
        }
    };

    expect(Schema::withSite(['posts' => 'wp_3_posts'], 3))->toBe(['posts' => 'wp_3_posts', 'wp_3_layoutsync_events', 'wp_3_layoutsync_blobs']);
    unset($GLOBALS['wpdb']);
});
