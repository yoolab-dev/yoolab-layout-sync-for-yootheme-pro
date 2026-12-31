<?php

declare(strict_types=1);

use LayoutSync\Change;
use LayoutSync\History;
use LayoutSync\Json;
use LayoutSync\Kind;
use LayoutSync\Tests\Support\MemoryStore;
use LayoutSync\Typed;

it('writes JSON one way, so that equal content has one fingerprint', function () {
    expect(Json::encode(['a' => 'ä/b', 'n' => [1, 2]]))->toBe('{"a":"ä/b","n":[1,2]}')
        ->and(Json::hash(['a' => 1]))->toBe(hash('sha256', '{"a":1}'))
        ->and(fn() => Json::encode("\xff"))->toThrow(JsonException::class);
});

it('reads an object or a list from JSON, and nothing from anything else', function (mixed $raw, ?array $read) {
    expect(Json::decodeArray($raw))->toBe($read);
})->with([
    'an object' => ['{"a":1}', ['a' => 1]],
    'a list' => ['[1,2]', [1, 2]],
    'an array as it is' => [['a' => 1], ['a' => 1]],
    'a text' => ['"text"', null],
    'a number' => ['5', null],
    'no JSON' => ['{a', null],
    'nothing' => ['', null],
    'null' => [null, null],
    'another type' => [5, null],
]);

it('reads a value as the type it should have, and anything else as empty', function () {
    $text = new class {
        public function __toString(): string
        {
            return 'text';
        }
    };

    expect([Typed::int('7'), Typed::int(7.9), Typed::int('x'), Typed::int(null), Typed::int([7])])->toBe([7, 7, 0, 0, 0])
        ->and([Typed::string(5), Typed::string('a'), Typed::string(true), Typed::string($text), Typed::string(['a']), Typed::string(null), Typed::string(new stdClass())])->toBe(['5', 'a', '1', 'text', '', '', ''])
        ->and(Typed::map((object) ['a' => 1]))->toBe(['a' => 1])
        ->and(Typed::map([5 => 'x', 'b' => 'y']))->toBe([5 => 'x', 'b' => 'y']) // PHP turns the key "5" into the number again
        ->and(Typed::map('x'))->toBe([]);
});

it('gives the events of one save one id of 16 hex digits, and the next save another', function () {
    $history = new History(new MemoryStore());
    $first = $history->record([new Change(Kind::Library, 'a', 'A', null, [1]), new Change(Kind::Library, 'b', 'B', null, [2])], 1);
    $second = $history->record([new Change(Kind::Library, 'c', 'C', null, [3])], 1);

    expect($first[0]->groupId)->toMatch('/^[0-9a-f]{16}$/')
        ->and($first[1]->groupId)->toBe($first[0]->groupId)
        ->and($second[0]->groupId)->not->toBe($first[0]->groupId);
});
