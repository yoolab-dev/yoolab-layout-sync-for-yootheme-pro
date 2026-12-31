<?php

declare(strict_types=1);

use LayoutSync\Guard;

beforeEach(function () {
    $this->log = (string) tempnam(sys_get_temp_dir(), 'layoutsync');
    ini_set('error_log', $this->log);
});
afterEach(fn() => unlink($this->log));

it('returns the result and logs nothing', function () {
    expect(Guard::run('page', fn(): string => 'new', 'old'))->toBe('new');
    expect(file_get_contents($this->log))->toBe('');
});

it('returns the fallback and logs one line', function (Closure $fault, string $class) {
    expect(Guard::run('page', $fault, 'old'))->toBe('old');
    $line = (string) file_get_contents($this->log);
    expect(substr_count($line, "\n"))->toBe(1);
    $fields = json_decode(substr($line, (int) strpos($line, '{')), true);
    expect($fields)->toMatchArray(['event' => 'failed', 'level' => 'error', 'where' => 'page', 'error' => $class]);
    expect($fields['at'])->toStartWith('GuardTest.php:');
})->with([
    'an exception' => [fn() => throw new RuntimeException('database is gone'), RuntimeException::class],
    'a type error' => [fn() => (fn(int $n): int => $n)('x'), TypeError::class],
    'a message that is not UTF-8, longer than the limit' => [fn() => throw new LogicException(str_repeat("\xff\n", 400)), LogicException::class],
]);

it('writes a line a program can read: the plugin, then the fields, the message cut to 300 letters', function () {
    Guard::run('save guard', fn() => throw new RuntimeException('no table a/b ' . str_repeat('x', 400)));

    expect((string) file_get_contents($this->log))->toMatch('#^\[[^\]]+\] layoutsync \{"event":"failed","level":"error","where":"save guard","error":"RuntimeException","message":"no table a/b x{287}","at":"GuardTest\.php:\d+"\}\n$#');
});
