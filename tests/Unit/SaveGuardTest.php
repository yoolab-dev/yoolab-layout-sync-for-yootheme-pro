<?php

declare(strict_types=1);

use LayoutSync\ConflictGuard;
use LayoutSync\Listener\ClipboardListener;
use LayoutSync\Listener\ConfigSaveListener;
use LayoutSync\Listener\CustomizerListener;
use LayoutSync\Listener\PanelListener;
use LayoutSync\SaveContext;
use LayoutSync\Tests\Support\MemoryPlatform;
use YOOtheme\Config;
use YOOtheme\Http\Exception;
use YOOtheme\Metadata;

require_once __DIR__ . '/../Fakes/yootheme.php';

/** What the code wrote to PHP's log while $run ran, and what $run threw. */
function saveGuardLog(callable $run, ?Throwable &$thrown = null): string
{
    $file = (string) tempnam(sys_get_temp_dir(), 'layoutsync-log');
    $before = ini_set('error_log', $file);
    try {
        $run();
    } catch (Throwable $e) {
        $thrown = $e;
    } finally {
        ini_set('error_log', (string) $before);
    }
    $text = (string) file_get_contents($file);
    unlink($file);

    return $text;
}

const REFUSED = ', after this tab was opened (or a version was restored). Reload the customizer to get those changes, then save again. Your unsaved changes stay in this tab until you leave it.';

beforeEach(function () {
    SaveContext::setTab(null);
    // Editor (2) saved from another tab at 09:05 UTC: the stored settings are no longer what this tab loaded.
    $this->platform = new MemoryPlatform(stored: '{"a":2}', last: ['tab' => 'other-tab', 'hash' => ConflictGuard::hash('{"a":2}'), 'author' => 2, 'time' => 9 * 3600 + 5 * 60]);
    $this->stale = ['a' => 1, ConflictGuard::TOKEN_KEY => ['base' => ConflictGuard::hash('{"a":1}'), 'tab' => 'my-tab']];
    $this->save = fn(array $values): array => (new ConfigSaveListener($this->platform))->handle($values);
});

it('refuses a save from a tab that loaded older settings, with 409, and says who saved and when', function () {
    $log = saveGuardLog(fn() => ($this->save)($this->stale), $thrown);

    expect($thrown)->toBeInstanceOf(Exception::class)
        ->and($thrown->getCode())->toBe(409)
        ->and($thrown->getMessage())->toBe('Editor saved the theme settings at 09:05 UTC' . REFUSED)
        ->and(SaveContext::tab())->toBe('my-tab')
        // One line for whoever reads the log: the tab and the last author's id, no name and no settings.
        ->and(trim(substr($log, (int) strpos($log, '{'))))->toBe('{"plugin":"layoutsync","level":"WARN","event":"stale_save_refused","tab":"my-tab","last_author":2}');
});

it('refuses in the language of whoever saves', function (string $locale, string $start) {
    $this->platform->locale = $locale;
    saveGuardLog(fn() => ($this->save)($this->stale), $thrown);

    expect($thrown)->toBeInstanceOf(Exception::class)
        ->and($thrown->getCode())->toBe(409)
        ->and($thrown->getMessage())->toStartWith($start);
})->with([
    ['pt_BR', 'Editor salvou as configurações do tema às 09:05 UTC, depois que'],
    ['es-ES', 'Editor guardó los ajustes del tema a las 09:05 UTC, después de'],
    ['de_AT', 'Editor hat die Theme-Einstellungen um 09:05 UTC gespeichert, nachdem'],
    ['not a language', 'Editor saved the theme settings at 09:05 UTC, after'],
]);

it('still refuses when the name of the other person cannot be read, or nobody is recorded', function (callable $break) {
    $break($this->platform);
    saveGuardLog(fn() => ($this->save)($this->stale), $thrown);

    expect($thrown)->toBeInstanceOf(Exception::class)
        ->and($thrown->getCode())->toBe(409)
        ->and($thrown->getMessage())->toBe('The theme settings were saved elsewhere' . REFUSED);
})->with([
    'the user table fails' => [fn(MemoryPlatform $p) => $p->brokenNames = true],
    'the account is gone' => [fn(MemoryPlatform $p) => $p->names = []],
    'no writer recorded' => [fn(MemoryPlatform $p) => $p->last = null],
]);

it('lets a save through and never stores the token', function (callable $token) {
    $values = ['a' => 1, ConflictGuard::TOKEN_KEY => $token($this->platform)];
    $log = saveGuardLog(fn() => $this->result = ($this->save)($values), $thrown);

    expect($thrown)->toBeNull()
        ->and($this->result)->toBe(['a' => 1])
        ->and($log)->toBe('');
})->with([
    'the tab loaded what is stored' => [fn(MemoryPlatform $p) => ['base' => ConflictGuard::hash($p->stored), 'tab' => 'my-tab']],
    'the tab itself saved last' => [fn(MemoryPlatform $p) => ['base' => 'older', 'tab' => 'other-tab']],
    'a save without a token (a script)' => [fn() => null],
]);

it('remembers the tab of the save for the history, and forgets the one before', function () {
    ($this->save)(['a' => 1, ConflictGuard::TOKEN_KEY => ['base' => ConflictGuard::hash('{"a":2}'), 'tab' => 'my-tab']]);
    expect(SaveContext::tab())->toBe('my-tab');

    ($this->save)(['a' => 1]);
    expect(SaveContext::tab())->toBeNull();
});

it('hands a new tab the fingerprint of the stored settings, unless the guard is off', function () {
    $config = new Config();
    (new CustomizerListener($config, $this->platform))->handle();
    $token = $config->values['~theme.layout_sync'];

    expect(array_keys($config->values))->toBe(['~theme.layout_sync'])
        ->and(array_keys($token))->toBe(['base', 'tab'])
        ->and($token['base'])->toBe(hash('sha256', '{"a":2}'))
        ->and($token['tab'])->toMatch('/^[0-9a-f]{32}$/');

    $this->platform->settings = ['guard' => false];
    $config = new Config();
    (new CustomizerListener($config, $this->platform))->handle();
    expect($config->values)->toBe([]);
});

it('adds the History panel only for those who may see the history', function () {
    $config = new Config();
    $metadata = new Metadata();
    $this->platform->view = false;
    (new PanelListener($config, $metadata, $this->platform))->handle();
    expect($config->values)->toBe([])->and($metadata->values)->toBe([]);

    $this->platform->view = true;
    (new PanelListener($config, $metadata, $this->platform))->handle();
    expect($config->values)->toBe([
        'customizer.sections.settings.fields.settings.items.layout-sync-history' => 'History',
        'customizer.panels.layout-sync-history' => ['title' => 'History', 'width' => 500, 'fields' => ['_layout_sync_history' => ['type' => 'layout-sync-history']]],
    ])->and($metadata->values)->toBe(['script:layout-sync-panel' => ['src' => 'panel.js', 'type' => 'module']]);
});

it('loads the clipboard only when the settings allow it', function () {
    $config = new Config(['theme.version' => '5.0.60']);
    $metadata = new Metadata();
    $this->platform->settings = ['clipboard' => false];
    (new ClipboardListener($config, $metadata, $this->platform))->handle();
    expect($config->values)->toBe(['theme.version' => '5.0.60'])->and($metadata->values)->toBe([]);

    $this->platform->settings = [];
    (new ClipboardListener($config, $metadata, $this->platform))->handle();
    expect($config->values['customizer.layoutSyncClipboard'])->toBe(['version' => '5.0.60', 'root' => 'https://example.test/'])
        ->and($metadata->values)->toBe(['script:layout-sync-clipboard' => ['src' => 'clipboard.js', 'type' => 'module']]);
});
