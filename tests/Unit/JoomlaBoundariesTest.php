<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseInterface;
use LayoutSync\Joomla\Db;
use LayoutSync\Joomla\JoomlaPlatform;

require_once __DIR__ . '/../Fakes/white-label.php';
require_once __DIR__ . '/../Fakes/joomla.php';
defined('_JEXEC') || define('_JEXEC', 1);
defined('JVERSION') || define('JVERSION', '6.2.2');

// Joomla's own code promises less than the plugin used to assume: what the container holds is "mixed", a quoted name is
// "array|string", rows are "mixed". Each of these is checked where it comes in.

beforeEach(function () {
    Factory::$services = Factory::$calls = Factory::$states = Factory::$users = [];
    Factory::$params = null;
});
afterEach(function () {
    Factory::$services = [];
    Factory::$params = null;
});

it('says so when Joomla has no database to give', function () {
    Factory::$services = [DatabaseInterface::class => null];

    expect(Db::db(...))->toThrow(UnexpectedValueException::class, 'Joomla has no database');
});

it('takes one quoted name as text, and nothing else', function () {
    expect(Db::name('#__content'))->toBe('#__content');

    Factory::$services = ['quoteName' => ['#__content']];
    expect(fn() => Db::name('#__content'))->toThrow(UnexpectedValueException::class, 'quoteName() gave no string for #__content');
});

it('asks a database that is no driver for a new query the way Joomla 5.4 promises it', function () {
    expect(Db::query())->toBe(Db::db())
        ->and(Factory::$calls)->toBe(['getQuery 1']);
});

it('reads rows as column and value, and none from an answer that is no list of rows', function () {
    Factory::$states = ['last_prune' => '{"at":5}', 'other' => '1'];
    expect(Db::rows('SELECT 1'))->toBe([['name' => 'last_prune', 'value' => '{"at":5}'], ['name' => 'other', 'value' => '1']])
        ->and(Db::states('last_'))->toBe(['last_prune' => ['at' => 5]]);

    Factory::$services = ['loadAssocList' => null];
    expect(Db::rows('SELECT 1'))->toBe([])->and(Db::states('last_'))->toBe([]);
});

it('names a person by name, else by user name, and nobody without a number', function () {
    Factory::$users = [3 => ['Ana Lima', 'ana'], 4 => ['', 'ben']];
    $platform = new JoomlaPlatform();

    expect($platform->userName(3))->toBe('Ana Lima')
        ->and($platform->userName(4))->toBe('ben')
        ->and($platform->userName(5))->toBe('')
        ->and($platform->userName(0))->toBe('');

    Factory::$services = [UserFactoryInterface::class => new stdClass()];
    expect(fn() => $platform->userName(3))->toThrow(UnexpectedValueException::class, 'Joomla has no user factory');
});

it('turns the plugin on when Joomla installs it', function () {
    $script = require __DIR__ . '/../../build/joomla/script.php';

    expect($script->install(new InstallerAdapter()))->toBeTrue()
        ->and(Factory::$calls)->toBe([
            'getQuery 1',
            'update #__extensions',
            'set enabled = 1',
            "where element = 'layoutsync' AND folder = 'system' AND type = 'plugin'",
            'setQuery the query',
            'execute',
        ]);
});

it('drops its tables on uninstall only when the settings say so', function (?string $params, array $dropped) {
    Factory::$params = $params;
    $script = require __DIR__ . '/../../build/joomla/script.php';

    expect($script->uninstall(new InstallerAdapter()))->toBeTrue()
        ->and(array_values(array_filter(Factory::$calls, static fn(string $call): bool => str_contains($call, 'DROP'))))->toBe($dropped)
        ->and(Factory::$calls)->toContain("where element = 'layoutsync' AND folder = 'system' AND type = 'plugin'");
})->with([
    'the setting is on' => ['{"delete_on_uninstall":"1"}', ['setQuery DROP TABLE IF EXISTS #__layoutsync_events', 'setQuery DROP TABLE IF EXISTS #__layoutsync_blobs', 'setQuery DROP TABLE IF EXISTS #__layoutsync_state']],
    'the setting is off' => ['{"delete_on_uninstall":"0"}', []],
    'no settings stored' => [null, []],
    'settings that are no JSON' => ['<html>', []],
]);
