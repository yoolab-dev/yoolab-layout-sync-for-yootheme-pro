<?php

declare(strict_types=1);

use LayoutSync\ConflictGuard;
use LayoutSync\Listener\ConfigSaveListener;
use LayoutSync\Settings;
use LayoutSync\Tests\Support\MemoryPlatform;

it('falls back to defaults for junk values', function () {
    $s = Settings::fromArray(['keep' => 'abc', 'days' => null, 'clipboard' => 'nope', 'guard' => []]);

    expect($s->keep)->toBe(50)->and($s->days)->toBe(90)->and($s->clipboard)->toBeFalse()->and($s->guard)->toBeFalse();
});

it('starts with the guard and the clipboard on, and keeps the history on uninstall', function () {
    $defaults = ['keep' => 50, 'days' => 90, 'clipboard' => true, 'guard' => true, 'delete_on_uninstall' => false];

    expect((new Settings())->toArray())->toBe($defaults)
        ->and(Settings::fromArray([])->toArray())->toBe($defaults);
});

it('holds the numbers inside their limits, at the edges too', function (array $raw, int $keep, int $days) {
    $s = Settings::fromArray($raw);

    expect([$s->keep, $s->days])->toBe([$keep, $days]);
})->with([
    'the lowest' => [['keep' => 5, 'days' => 1], 5, 1],
    'one below' => [['keep' => 4, 'days' => 0], 5, 1],
    'the highest' => [['keep' => 1000, 'days' => 3650], 1000, 3650],
    'one above' => [['keep' => 1001, 'days' => 3651], 1000, 3650],
    'numbers as text' => [['keep' => '7', 'days' => '30.9'], 7, 30],
]);

it('accepts the strings Joomla params and forms send', function () {
    $s = Settings::fromArray(['keep' => '20', 'clipboard' => '0', 'guard' => '1', 'delete_on_uninstall' => '1']);

    expect($s->keep)->toBe(20)->and($s->clipboard)->toBeFalse()->and($s->guard)->toBeTrue()->and($s->deleteOnUninstall)->toBeTrue();
});

it('does not refuse a stale tab when the guard is turned off, and still strips the token', function () {
    $platform = new MemoryPlatform();
    $platform->settings = ['guard' => false];
    $values = ['a' => 1, ConflictGuard::TOKEN_KEY => ['base' => 'stale', 'tab' => 't1']];

    expect((new ConfigSaveListener($platform))->handle($values))->toBe(['a' => 1]);
});
