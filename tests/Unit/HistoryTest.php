<?php

declare(strict_types=1);

use LayoutSync\Change;
use LayoutSync\Event;
use LayoutSync\History;
use LayoutSync\Kind;
use LayoutSync\Restorer;
use LayoutSync\Tests\Support\MemoryStore;
use LayoutSync\Tests\Support\MemoryTarget;

beforeEach(function () {
    $this->store = new MemoryStore();
    $this->history = new History($this->store);
    $this->history->setClock(fn() => 1_000_000);
    $this->site = new MemoryTarget($this->history);
});

it('records one event per change, all in one group', function () {
    $events = $this->history->record([
        new Change(Kind::ConfigGroup, 'header', 'header', ['a' => 1], ['a' => 2]),
        new Change(Kind::ConfigGroup, 'menu', 'menu', null, ['m' => 1]),
    ], 3, 'tab1');

    expect($events)->toHaveCount(2)
        ->and($events[0]->groupId)->toBe($events[1]->groupId)
        ->and([$events[0]->action, $events[1]->action])->toBe(['changed', 'added'])
        ->and($events[1]->beforeHash)->toBeNull()
        ->and($events[0]->tab)->toBe('tab1')
        ->and($this->history->value($events[0]->afterHash))->toBe(['a' => 2]);
});

it('stores equal content once, but keeps every event (no hidden events)', function () {
    $this->site->write(Kind::Library, 'l1', ['name' => 'Hero', 'v' => 1]);
    $this->site->write(Kind::Library, 'l1', ['name' => 'Hero', 'v' => 2]);
    $this->site->write(Kind::Library, 'l1', ['name' => 'Hero', 'v' => 1]);

    expect($this->store->events)->toHaveCount(3)
        ->and($this->store->blobs)->toHaveCount(2);
});

it('records a wipe of the library as a whole-map event', function () {
    $lib = ['a' => 1, 'b' => 2, 'c' => 3, 'd' => 4];
    $events = $this->history->storage(['library' => $lib], ['library' => ['a' => 1]], 3);

    $wiped = array_values(array_filter($events, fn($e) => $e->action === 'wiped'));
    expect($wiped)->toHaveCount(1)
        ->and($wiped[0]->kind)->toBe(Kind::Storage)
        ->and($this->history->value($wiped[0]->beforeHash))->toBe($lib)
        ->and(count($events))->toBe(4); // 3 deleted items + the wipe
});

it('restores a version, records it as `restored`, and can undo the restore', function () {
    $this->site->write(Kind::Library, 'l1', ['name' => 'Hero', 'v' => 1]);
    $this->site->write(Kind::Library, 'l1', ['name' => 'Hero', 'v' => 2]);
    $restorer = new Restorer($this->store, $this->history, $this->site);
    $first = array_key_first($this->store->events);

    $restored = $restorer->restore($first, 9);

    expect($this->site->read(Kind::Library, 'l1'))->toBe(['name' => 'Hero', 'v' => 1])
        ->and($restored?->action)->toBe('restored')
        ->and($restored?->authorId)->toBe(9)
        ->and($this->store->events)->toHaveCount(3) // the write inside the restore was muted
        ->and($restorer->restore($restored->id, 9, 'before'))->not->toBeNull()
        ->and($this->site->read(Kind::Library, 'l1'))->toBe(['name' => 'Hero', 'v' => 2]);
});

it('restores a deleted item from the `before` side', function () {
    $this->site->write(Kind::Library, 'l1', ['name' => 'Hero']);
    $this->site->write(Kind::Library, 'l1', null);
    $deleted = array_key_last($this->store->events);
    $restorer = new Restorer($this->store, $this->history, $this->site);

    expect($this->store->events[$deleted]->action)->toBe('deleted');
    $restorer->restore($deleted, 1, 'before');
    expect($this->site->read(Kind::Library, 'l1'))->toBe(['name' => 'Hero']);
});

it('takes an added item away again from the `before` side of its first event, and keeps its name in the history', function () {
    $this->site->write(Kind::Library, 'l1', ['name' => 'Hero']);
    $restorer = new Restorer($this->store, $this->history, $this->site);

    $restored = $restorer->restore(array_key_first($this->store->events), 9, 'before');

    expect($this->site->read(Kind::Library, 'l1'))->toBeNull()
        ->and([$restored?->action, $restored?->name, $restored?->authorId, $restored?->afterHash])->toBe(['restored', 'Hero', 9, null])
        ->and($this->history->value($restored?->beforeHash))->toBe(['name' => 'Hero']);
});

it('restores a page that had a layout, and names the event after what the item is called now', function () {
    $this->site->write(Kind::Library, 'l1', ['name' => 'Hero v1']);
    $this->site->write(Kind::Library, 'l1', ['name' => 'Hero v2']);
    $page = $this->history->record([new LayoutSync\Change(Kind::Page, 'l1', 'Home', ['name' => 'Hero v2'], ['name' => 'Hero v3'])], 1)[0];
    $restorer = new Restorer($this->store, $this->history, $this->site);

    $restored = $restorer->restore($page->id, 9);

    expect($this->site->read(Kind::Page, 'l1'))->toBe(['name' => 'Hero v3'])
        ->and([$restored?->kind, $restored?->action, $restored?->name])->toBe([Kind::Page, 'restored', 'Hero v3']);
});

it('previews at most fifty changes, says how many there are, and which event it is', function () {
    $many = array_combine(array_map(fn(int $n) => "k{$n}", range(1, 60)), range(1, 60));
    $this->site->write(Kind::Library, 'l1', $many);
    $this->site->write(Kind::Library, 'l1', array_map(fn(int $n) => $n + 100, $many));
    $first = array_key_first($this->store->events);

    $preview = (new Restorer($this->store, $this->history, $this->site))->preview($first);

    expect(array_keys($preview))->toBe(['event', 'changes', 'total'])
        ->and($preview['event']->id)->toBe($first)
        ->and($preview['changes'])->toHaveCount(50)
        ->and($preview['total'])->toBe(60);
});

it('previews a restore as a diff from the live value', function () {
    $this->site->write(Kind::Library, 'l1', ['name' => 'Hero v1']);
    $this->site->write(Kind::Library, 'l1', ['name' => 'Hero v2']);
    $preview = (new Restorer($this->store, $this->history, $this->site))->preview(array_key_first($this->store->events));

    expect($preview['changes'])->toBe([['label' => 'name', 'op' => 'changed', 'before' => 'Hero v2', 'after' => 'Hero v1']]);
});

it('does nothing when the item already has that value', function () {
    $this->site->write(Kind::Library, 'l1', ['v' => 1]);
    $restorer = new Restorer($this->store, $this->history, $this->site);

    expect($restorer->restore(array_key_first($this->store->events), 1))->toBeNull()
        ->and($this->store->events)->toHaveCount(1);
});

it('rejects an unknown event or side', function () {
    $restorer = new Restorer($this->store, $this->history, $this->site);
    expect(fn() => $restorer->restore(99, 1))->toThrow(InvalidArgumentException::class);
    $this->site->write(Kind::Library, 'l1', ['v' => 1]);
    expect(fn() => $restorer->restore(1, 1, 'sideways'))->toThrow(InvalidArgumentException::class);
});

it('keeps new content when the daily prune runs in the middle of a save', function () {
    // A store where another request prunes right before and after every write.
    $store = new class extends MemoryStore {
        public function putBlob(string $hash, string $json): void
        {
            $this->pruneBlobs();
            parent::putBlob($hash, $json);
            $this->pruneBlobs();
        }

        public function add(Event $event): int
        {
            $this->pruneBlobs();
            $id = parent::add($event);
            $this->pruneBlobs();

            return $id;
        }
    };
    $history = new History($store);

    [$event] = $history->record([new Change(Kind::Library, 'l1', 'Hero', ['v' => 1], ['v' => 2])], 1);

    expect($history->value($event->beforeHash))->toBe(['v' => 1])
        ->and($history->value($event->afterHash))->toBe(['v' => 2]);
});

it('lists no event when its content could not be stored', function () {
    $store = new class extends MemoryStore {
        public function putBlob(string $hash, string $json): void
        {
            throw new RuntimeException('disk full');
        }
    };

    expect(fn() => (new History($store))->record([new Change(Kind::Library, 'l1', 'Hero', null, ['v' => 1])], 1))
        ->toThrow(RuntimeException::class, 'disk full')
        ->and($store->events)->toBe([]);
});

it('puts the live value back when the restore cannot be recorded: nobody could undo it', function () {
    $store = new class extends MemoryStore {
        public bool $full = false;

        public function add(LayoutSync\Event $event): int
        {
            return $this->full ? throw new RuntimeException('disk full') : parent::add($event);
        }
    };
    $history = new History($store);
    $target = new MemoryTarget($history);
    $target->write(Kind::Library, 'a', ['name' => 'one']);
    $target->write(Kind::Library, 'a', ['name' => 'two']);
    $store->full = true;

    expect(fn() => (new Restorer($store, $history, $target))->restore(1, 7))->toThrow(RuntimeException::class, 'disk full')
        ->and($target->read(Kind::Library, 'a'))->toBe(['name' => 'two'])
        ->and($store->events)->toHaveCount(2);
});
