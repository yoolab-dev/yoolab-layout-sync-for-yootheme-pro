<?php

declare(strict_types=1);

require_once __DIR__ . '/../Fakes/joomla.php';
defined('_JEXEC') || define('_JEXEC', 1);

/** Which sites the Joomla installer lets in, and which the update file reaches: the two must name the same lines. */
beforeEach(function () {
    $this->script = require dirname(__DIR__, 2) . '/build/joomla/script.php';
    preg_match('/<targetplatform name="joomla" version="([^"]+)"/', (string) file_get_contents(dirname(__DIR__, 2) . '/bin/build.sh'), $feed);
    // Joomla's own test: the pattern must match the start of the site's version (Updater\Adapter\ExtensionAdapter).
    $this->offered = fn(string $joomla): bool => preg_match('/^' . $feed[1] . '/', $joomla) === 1;
});

it('lets in the latest patch of every maintained line, and anything newer', function (string $joomla) {
    expect($this->script->lacks($joomla))->toBeNull();
})->with(['5.4.12', '5.4.13', '6.2.2', '6.2.3-rc1', '6.3.0-alpha2', '6.4.1', '7.0.0', '8.1.2']);

it('refuses a site below the minimum of its own line, and says what it runs and what it needs', function (string $joomla, string $needed) {
    expect($this->script->lacks($joomla))->toBe("Joomla {$needed} or newer (this site runs {$joomla})");
})->with([
    ['5.4.11', '5.4.12'], ['5.3.4', '5.4.12'], ['5.0.0', '5.4.12'],
    ['6.2.1', '6.2.2'], ['6.2.2-rc1', '6.2.2'], ['6.1.4', '6.2.2'], ['6.0.0', '6.2.2'],
    'a line that Joomla dropped' => ['4.4.14', '5.4.12'],
]);

it('answers an install or an update on such a site with one message, and never an uninstall', function (string $joomla, string $type, string $server, array $said) {
    // JVERSION is a constant: each site gets a PHP of its own.
    $code = 'define("_JEXEC", 1); define("JVERSION", $argv[1]); require "tests/Fakes/joomla.php"; Joomla\CMS\Factory::$server = $argv[3];'
        . ' $ok = (require "build/joomla/script.php")->preflight($argv[2], new Joomla\CMS\Installer\InstallerAdapter());'
        . ' echo json_encode([$ok, Joomla\CMS\Factory::$messages]);';
    exec('cd ' . escapeshellarg(dirname(__DIR__, 2)) . ' && ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' ' . implode(' ', array_map(escapeshellarg(...), [$joomla, $type, $server])), $out, $status);

    expect($status)->toBe(0)
        ->and(json_decode(implode('', $out), true))->toBe([$said === [], $said]);
})->with([
    'one patch below, line 5' => ['5.4.11', 'install', 'mysql', ['error: Yoolab Layout Sync for YOOtheme Pro needs Joomla 5.4.12 or newer (this site runs 5.4.11). Nothing was installed.']],
    'one patch below, line 6, an update' => ['6.2.1', 'update', 'mysql', ['error: Yoolab Layout Sync for YOOtheme Pro needs Joomla 6.2.2 or newer (this site runs 6.2.1). Nothing was installed.']],
    'two things missing' => ['6.2.1', 'install', 'postgresql', ['error: Yoolab Layout Sync for YOOtheme Pro needs Joomla 6.2.2 or newer (this site runs 6.2.1) and a MySQL or MariaDB database (this site uses postgresql). Nothing was installed.']],
    'the minimum of line 5' => ['5.4.12', 'install', 'mysql', []],
    'the minimum of line 6' => ['6.2.2', 'update', 'mysql', []],
    'an uninstall, whatever the site runs' => ['5.3.0', 'uninstall', 'postgresql', []],
]);

it('is offered by the update file on the maintained lines, and on no other', function () {
    foreach ($this->script::JOOMLA as $minimum) {
        expect(($this->offered)($minimum))->toBeTrue();
    }
    foreach (['5.4.20', '6.3.0', '6.4.5'] as $joomla) {
        expect(($this->offered)($joomla))->toBeTrue();
    }
    // 7.0.0: the installer lets a new line in, the update file waits until a release was tested there.
    foreach (['4.4.14', '5.3.9', '5.40.0', '6.0.4', '6.1.4', '6.20.0', '7.0.0', '16.2.0'] as $joomla) {
        expect(($this->offered)($joomla))->toBeFalse();
    }
});
