<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use LayoutSync\Event;
use LayoutSync\Kind;
use LayoutSync\Wordpress\Schema;
use LayoutSync\Wordpress\WordpressTarget;
use LayoutSync\Wordpress\WpdbStore;

require_once __DIR__ . '/../Fakes/joomla.php';
require_once __DIR__ . '/../Fakes/wordpress.php';
defined('ABSPATH') || define('ABSPATH', sys_get_temp_dir() . '/layoutsync-wordpress/');
defined('HOUR_IN_SECONDS') || define('HOUR_IN_SECONDS', 3600);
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

it('refuses in the administrator\'s language', function (string $language, string $message) {
    Factory::$server = 'postgresql';
    Factory::$messages = [];
    Factory::$texts = parse_ini_file(__DIR__ . "/../../build/joomla/language/{$language}/plg_system_layoutsync.sys.ini", false, INI_SCANNER_RAW);

    try {
        expect((require __DIR__ . '/../../build/joomla/script.php')->preflight('install', new InstallerAdapter()))->toBeFalse()
            ->and(Factory::$messages)->toBe(["error: {$message}"]);
    } finally {
        Factory::$texts = [];
    }
})->with([
    ['en-GB', 'Yoolab Layout Sync for YOOtheme Pro needs a MySQL or MariaDB database (this site uses postgresql). Nothing was installed.'],
    ['pt-BR', 'O Yoolab Layout Sync for YOOtheme Pro requer um banco de dados MySQL ou MariaDB (este site usa postgresql). Nada foi instalado.'],
    ['es-ES', 'Yoolab Layout Sync for YOOtheme Pro requiere una base de datos MySQL o MariaDB (este sitio usa postgresql). No se ha instalado nada.'],
    ['de-DE', 'Yoolab Layout Sync for YOOtheme Pro benötigt eine MySQL- oder MariaDB-Datenbank (diese Website verwendet postgresql). Es wurde nichts installiert.'],
]);

it('hands both tables to WordPress when a network deletes a site', function () {
    $GLOBALS['wpdb'] = new wpdb();

    expect(Schema::withSite(['posts' => 'wp_3_posts'], 3))->toBe(['posts' => 'wp_3_posts', 'wp_3_layoutsync_events', 'wp_3_layoutsync_blobs']);
    unset($GLOBALS['wpdb']);
});

it('asks a database that refuses its tables again after an hour, not on every page', function () {
    @mkdir(ABSPATH . 'wp-admin/includes', 0777, true);
    touch(ABSPATH . 'wp-admin/includes/upgrade.php');
    FakeWordpress::$options = [];
    $GLOBALS['wpdb'] = new wpdb();

    expect(Schema::ensure(...))->toThrow(RuntimeException::class, 'did not create wp_layoutsync_events and wp_layoutsync_blobs');
    Schema::ensure();
    expect(FakeWordpress::$options['asked'])->toBe(1);

    FakeWordpress::$options[Schema::OPTION] = 'retry:' . (time() - 1);
    $GLOBALS['wpdb']->tables = ['wp_layoutsync_events', 'wp_layoutsync_blobs'];
    Schema::ensure();
    Schema::ensure();
    expect(FakeWordpress::$options['asked'])->toBe(2)
        ->and(FakeWordpress::$options[Schema::OPTION])->toBe(Schema::VERSION);
    unset($GLOBALS['wpdb']);
});

it('says when a change could not be stored, and has the tables checked again', function () {
    FakeWordpress::$options = [Schema::OPTION => Schema::VERSION];
    $GLOBALS['wpdb'] = new wpdb();
    $event = new Event(null, Kind::Library, 'a', 'A', 'added', 1, null, 1, null, null, 'g');
    expect((new WpdbStore())->add($event))->toBe(1);

    $GLOBALS['wpdb']->fails = true;
    expect(fn() => (new WpdbStore())->add($event))->toThrow(RuntimeException::class, 'no such table')
        ->and(FakeWordpress::$options)->not->toHaveKey(Schema::OPTION);
    unset($GLOBALS['wpdb']);
});

it('restores a template to its place: YOOtheme uses the first one that matches', function () {
    FakeWordpress::$options = ['yootheme' => json_encode(['templates' => ['a' => ['name' => 'A'], 'b' => ['name' => 'B'], 'c' => ['name' => 'C']], 'library' => ['x' => []]])];
    $target = new WordpressTarget();

    $target->write(Kind::Template, 'b', ['name' => 'B2']);
    expect(json_decode(FakeWordpress::$options['yootheme'], true))->toBe(['templates' => ['a' => ['name' => 'A'], 'b' => ['name' => 'B2'], 'c' => ['name' => 'C']], 'library' => ['x' => []]]);

    $target->write(Kind::Template, 'a', null);
    expect(array_keys($target->read(Kind::Storage, 'templates')))->toBe(['b', 'c']);
});
