<?php

declare(strict_types=1);

use LayoutSync\Event;
use LayoutSync\Kind;
use LayoutSync\Wordpress\WordpressTarget;
use LayoutSync\Wordpress\WpdbStore;

require_once __DIR__ . '/../Fakes/wordpress.php';
defined('ARRAY_A') || define('ARRAY_A', 'ARRAY_A');

// What the store asks the database, word for word: a table's name goes in through WordPress's %i, like every value.

beforeEach(function () {
    $GLOBALS['wpdb'] = $this->wpdb = new wpdb();
    $this->store = new WpdbStore();
});
afterEach(function () {
    unset($GLOBALS['wpdb']);
});

it('stores and reads content in its own table', function () {
    $this->store->putBlob('abc', '{"a":1}');
    $this->store->blob('abc');

    expect($this->wpdb->queries[0])->toStartWith('INSERT IGNORE INTO `wp_layoutsync_blobs` (hash, data, size) VALUES (abc, ')->toEndWith(', 7)')
        ->and($this->wpdb->queries[1])->toBe('SELECT data FROM `wp_layoutsync_blobs` WHERE hash = abc');
});

it('says when content could not be stored', function () {
    $this->wpdb->fails = true;
    $this->wpdb->last_error = 'disk full';

    expect(fn() => $this->store->putBlob('abc', '{}'))->toThrow(RuntimeException::class, 'content could not be stored: disk full');
});

it('reads one event by its number', function () {
    $this->wpdb->rows = ['id' => '5', 'kind' => 'library', 'item' => 'hero', 'name' => 'Hero', 'action' => 'changed', 'author_id' => '2', 'tab' => '', 'created_at' => '100', 'before_hash' => 'b', 'after_hash' => 'a', 'group_id' => 'g', 'label' => null];

    expect($this->store->get(5))->toEqual(new Event(5, Kind::Library, 'hero', 'Hero', 'changed', 2, null, 100, 'b', 'a', 'g', null))
        ->and($this->wpdb->queries)->toBe(['SELECT * FROM `wp_layoutsync_events` WHERE id = 5']);

    $this->wpdb->rows = null;
    expect($this->store->get(6))->toBeNull();
});

it('lists events by what was asked for, newest first', function () {
    $this->store->query();
    $this->store->query(Kind::Library, 'hero', 10, 20, 3, 100, 200);
    $this->store->query(author: 0, limit: 2_000_000, offset: -5);

    expect($this->wpdb->queries)->toBe([
        'SELECT * FROM `wp_layoutsync_events` WHERE 1 = 1 ORDER BY id DESC LIMIT 50 OFFSET 0',
        'SELECT * FROM `wp_layoutsync_events` WHERE 1 = 1 AND kind = library AND item = hero AND author_id = 3 AND created_at >= 100 AND created_at <= 200 ORDER BY id DESC LIMIT 10 OFFSET 20',
        'SELECT * FROM `wp_layoutsync_events` WHERE 1 = 1 AND author_id = 0 ORDER BY id DESC LIMIT 1000000 OFFSET 0',
    ]);
});

it('gives no events when the database gives no rows', function (mixed $rows) {
    $this->wpdb->rows = $rows;

    expect($this->store->query())->toBe([])->and($this->store->items())->toBe([]);
})->with(['a failed query' => [null], 'no rows' => [[]]]);

it('names every item once, and skips a kind it does not know', function () {
    $this->wpdb->rows = [['kind' => 'library', 'item' => 'hero'], ['kind' => 'from a newer version', 'item' => 'x'], ['kind' => 'page', 'item' => 12]];

    expect($this->store->items())->toBe([[Kind::Library, 'hero'], [Kind::Page, '12']])
        ->and($this->wpdb->queries)->toBe(['SELECT DISTINCT kind, item FROM wp_layoutsync_events']);
});

it('deletes events by their numbers, five hundred at a time', function () {
    $this->store->delete([3, '4', 5]);
    $this->store->delete(range(1, 501));

    expect($this->wpdb->queries[0])->toBe('DELETE FROM `wp_layoutsync_events` WHERE id IN (3,4,5)')
        ->and($this->wpdb->queries[1])->toStartWith('DELETE FROM `wp_layoutsync_events` WHERE id IN (1,2,')->toEndWith(',499,500)')
        ->and($this->wpdb->queries[2])->toBe('DELETE FROM `wp_layoutsync_events` WHERE id IN (501)');
});

it('reads a page layout only from a post', function () {
    $layout = ['type' => 'layout', 'children' => []];
    FakeWordpress::$posts = [7 => new WP_Post('<p>Hello</p><!-- ' . json_encode($layout) . ' -->'), 8 => new WP_Post('<p>No builder</p>'), 9 => ['post_content' => 'an array, not a post']];

    expect(WordpressTarget::page(7))->toBe($layout)
        ->and(WordpressTarget::page(8))->toBeNull()
        ->and(WordpressTarget::page(9))->toBeNull()
        ->and(WordpressTarget::page(10))->toBeNull();
});
