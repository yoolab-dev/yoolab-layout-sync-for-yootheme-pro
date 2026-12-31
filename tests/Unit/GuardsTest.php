<?php

declare(strict_types=1);

use LayoutSync\ConflictGuard;
use LayoutSync\Event;
use LayoutSync\Kind;
use LayoutSync\Retention;
use LayoutSync\WipeGuard;

describe('ConflictGuard', function () {
    it('accepts a tab whose base is still live', function () {
        $t = ConflictGuard::token('h1');
        expect(ConflictGuard::accepts($t, 'h1', null))->toBeTrue();
    });

    it('refuses a stale tab', function () {
        $t = ConflictGuard::token('h1');
        expect(ConflictGuard::accepts($t, 'h2', ['tab' => 'someone-else', 'hash' => 'h2']))->toBeFalse();
    });

    it('accepts a second save from the tab that wrote last', function () {
        $t = ConflictGuard::token('h1');
        expect(ConflictGuard::accepts($t, 'h2', ['tab' => $t['tab'], 'hash' => 'h2']))->toBeTrue();
    });

    it('refuses the last writer when the config moved again since', function () {
        $t = ConflictGuard::token('h1');
        expect(ConflictGuard::accepts($t, 'h3', ['tab' => $t['tab'], 'hash' => 'h2']))->toBeFalse();
    });

    it('accepts tokenless and malformed saves', function () {
        expect(ConflictGuard::accepts(null, 'h', null))->toBeTrue()
            ->and(ConflictGuard::accepts('junk', 'h', null))->toBeTrue()
            ->and(ConflictGuard::accepts(['base' => 5], 'h', null))->toBeTrue();
    });

    it('gives each tab its own id', function () {
        expect(ConflictGuard::token('h')['tab'])->not->toBe(ConflictGuard::token('h')['tab']);
    });

    it('gives a tab an id of 32 hex digits, beside the fingerprint it was given', function () {
        $token = ConflictGuard::token('h1');
        expect(array_keys($token))->toBe(['base', 'tab'])
            ->and($token['base'])->toBe('h1')
            ->and($token['tab'])->toMatch('/^[0-9a-f]{32}$/');
    });

    it('reads the tab of a token, and none from anything else', function () {
        expect(ConflictGuard::tab(['base' => 'h', 'tab' => 't1']))->toBe('t1')
            ->and(ConflictGuard::tab(['base' => 'h']))->toBeNull()
            ->and(ConflictGuard::tab(['base' => 'h', 'tab' => 5]))->toBeNull()
            ->and(ConflictGuard::tab(['tab' => ['t1']]))->toBeNull()
            ->and(ConflictGuard::tab('t1'))->toBeNull()
            ->and(ConflictGuard::tab(null))->toBeNull();
    });

    it('refuses a stale tab whose token names no tab, or another kind of value as tab', function () {
        expect(ConflictGuard::accepts(['base' => 'h1'], 'h2', ['tab' => null, 'hash' => 'h2']))->toBeFalse()
            ->and(ConflictGuard::accepts(['base' => 'h1', 'tab' => 7], 'h2', ['tab' => 7, 'hash' => 'h2']))->toBeFalse()
            ->and(ConflictGuard::accepts(['base' => 'h1', 'tab' => 't1'], 'h2', null))->toBeFalse();
    });

    it('fingerprints the stored settings with SHA-256', function () {
        expect(ConflictGuard::hash('{"a":1}'))->toBe(hash('sha256', '{"a":1}'));
    });
});

describe('WipeGuard', function () {
    it('flags emptying a map', fn() => expect(WipeGuard::isWipe(['a' => 1], []))->toBeTrue());
    it('flags removing half or more of 4+ items', fn() => expect(WipeGuard::isWipe(['a' => 1, 'b' => 1, 'c' => 1, 'd' => 1], ['a' => 1, 'b' => 1]))->toBeTrue());
    it('ignores small housekeeping', fn() => expect(WipeGuard::isWipe(['a' => 1, 'b' => 1, 'c' => 1], ['a' => 1]))->toBeFalse());
    it('ignores ordinary deletes', fn() => expect(WipeGuard::isWipe(['a' => 1, 'b' => 1, 'c' => 1, 'd' => 1], ['a' => 1, 'b' => 1, 'c' => 1]))->toBeFalse());
    it('ignores an empty map staying empty', fn() => expect(WipeGuard::isWipe([], []))->toBeFalse());
    it('flags four items replaced by four others: none of them was kept', fn() => expect(WipeGuard::isWipe(['a' => 1, 'b' => 1, 'c' => 1, 'd' => 1], ['e' => 1, 'f' => 1, 'g' => 1, 'h' => 1]))->toBeTrue());
    it('ignores five items of which three stay', fn() => expect(WipeGuard::isWipe(['a' => 1, 'b' => 1, 'c' => 1, 'd' => 1, 'e' => 1], ['a' => 1, 'b' => 1, 'c' => 1]))->toBeFalse());
    it('flags the last item going', fn() => expect(WipeGuard::isWipe(['a' => 1], []))->toBeTrue());
    it('ignores three items replaced by one other', fn() => expect(WipeGuard::isWipe(['a' => 1, 'b' => 1, 'c' => 1], ['z' => 1]))->toBeFalse());
});

describe('Retention', function () {
    $day = 86400;
    $now = 1000 * $day;
    $event = static fn(int $id, int $age, ?string $label = null) => new Event($id, Kind::Library, 'l1', 'n', 'changed', 1, null, $now - $age * $day, 'a', 'b', 'g', $label);

    it('keeps the newest N and the last D days, prunes the rest', function () use ($event) {
        $events = [];
        for ($i = 1; $i <= 6; $i++) {
            $events[] = $event($i, 100 + (6 - $i)); // all older than 90 days; id 6 is newest
        }
        $events[] = $event(7, 5); // recent

        // Newest 3 = ids 7, 6, 5; id 7 is also recent. Older ones expire.
        expect(Retention::expired($events, 1000 * 86400, 3, 90))->toBe([4, 3, 2, 1]);
    });

    it('never prunes labelled versions', function () use ($event) {
        expect(Retention::expired([$event(1, 1), $event(2, 500, 'Before redesign'), $event(3, 600)], 1000 * 86400, 1, 90))->toBe([3]);
    });

    it('keeps a version to the second: the last one inside the days stays, the one a second older goes', function () {
        $now = 1_000_000;
        $at = static fn(int $id, int $time) => new Event($id, Kind::Library, 'l1', 'n', 'changed', 1, null, $time, 'a', 'b', 'g');
        $cutoff = $now - 2 * 86400;

        expect(Retention::expired([$at(1, $cutoff - 1), $at(2, $cutoff), $at(3, $cutoff + 1)], $now, 0, 2))->toBe([1])
            ->and(Retention::expired([$at(1, $cutoff - 1), $at(2, $cutoff)], $now, 1, 2))->toBe([1])
            ->and(Retention::expired([$at(1, $cutoff - 1)], $now, 1, 2))->toBe([]);
    });

    it('counts the newest by time, and by id among those of one second', function () {
        $at = static fn(int $id, int $time) => new Event($id, Kind::Library, 'l1', 'n', 'changed', 1, null, $time, 'a', 'b', 'g');

        // Id 1 was written last (an import of older versions took the ids 2 and 3).
        expect(Retention::expired([$at(1, 300), $at(2, 100), $at(3, 200)], 1_000_000, 1, 1))->toBe([3, 2])
            ->and(Retention::expired([$at(4, 100), $at(6, 100), $at(5, 100)], 1_000_000, 1, 1))->toBe([5, 4])
            ->and(Retention::expired([$at(4, 100), $at(6, 100), $at(5, 100)], 1_000_000, 2, 1))->toBe([4]);
    });

    it('leaves an event alone that was never stored', function () {
        $unsaved = new Event(null, Kind::Library, 'l1', 'n', 'changed', 1, null, 100, 'a', 'b', 'g');
        expect(Retention::expired([$unsaved], 1_000_000, 0, 1))->toBe([]);
    });
});
