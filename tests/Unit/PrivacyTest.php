<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use LayoutSync\Event;
use LayoutSync\Joomla\Privacy as JoomlaPrivacy;
use LayoutSync\Kind;
use LayoutSync\Tests\Support\MemoryStore;
use LayoutSync\Wordpress\Privacy;
use LayoutSync\Wordpress\Schema;
use LayoutSync\Wordpress\WordpressPlatform;

require_once __DIR__ . '/../Fakes/wordpress.php';
require_once __DIR__ . '/../Fakes/joomla.php';

/** Ana (1) made 230 changes, Ben (2) made 3 in between. */
beforeEach(function () {
    $this->store = new MemoryStore();
    foreach (range(1, 233) as $n) {
        $author = in_array($n, [5, 100, 200], true) ? 2 : 1;
        $this->store->add(new Event(null, Kind::Template, "t{$n}", "Template {$n}", 'changed', $author, 'tab', 1_790_000_000 + $n, null, 'hash', "g{$n}"));
    }
    FakeWordpress::$accounts = ['ana@example.test' => 1, 'ben@example.test' => 2, 'new@example.test' => 3];
    FakeWordpress::$options = [
        Schema::OPTION => Schema::VERSION,
        WordpressPlatform::LAST_WRITER => ['tab' => 'tab', 'hash' => 'h', 'author' => 1, 'time' => 1_790_000_500],
    ];
    $this->authors = fn(): array => array_count_values(array_map(static fn(Event $e) => $e->authorId, $this->store->events));
});

it('exports what one person changed, page by page, and nothing of anyone else', function (string $email, array $perPage) {
    $privacy = new Privacy($this->store);
    $pages = [];
    do {
        $answer = $privacy->export($email, count($pages) + 1);
        $pages[] = $answer['data'];
    } while (!$answer['done'] && count($pages) < 9);
    $ids = array_column(array_merge(...$pages), 'item_id');

    expect(array_map('count', $pages))->toBe($perPage)
        ->and(array_unique($ids))->toHaveCount(array_sum($perPage));
})->with([
    'Ana, with her last save of the settings' => ['ana@example.test', [100, 100, 31]],
    'Ben, spaces around the address' => [' ben@example.test ', [3]],
    'an account without changes' => ['new@example.test', [0]],
    'an address without an account' => ['nobody@example.test', [0]],
]);

it('names the item, the action and the date in the export', function () {
    expect((new Privacy($this->store))->export('ben@example.test')['data'][0])->toBe([
        'group_id' => 'layoutsync',
        'group_label' => 'Changes to the site design (Yoolab Layout Sync)',
        'item_id' => 'layoutsync-200',
        'data' => [
            ['name' => 'Date', 'value' => gmdate('Y-m-d H:i:s', 1_790_000_200) . ' UTC'],
            ['name' => 'Item', 'value' => 'Template: Template 200'],
            ['name' => 'Action', 'value' => 'changed'],
        ],
    ]);
});

it('takes a person off the history and keeps every version', function () {
    $answer = (new Privacy($this->store))->erase('ana@example.test');

    expect($answer['items_removed'])->toBeTrue()
        ->and($answer['items_retained'])->toBeFalse()
        ->and($answer['messages'])->toHaveCount(1)
        ->and($answer['messages'][0])->toContain('230 history entries')
        ->and($answer['done'])->toBeTrue()
        ->and(($this->authors)())->toBe([0 => 230, 2 => 3])
        ->and($this->store->get(1)?->afterHash)->toBe('hash')
        // The guard still knows the tab that saved last.
        ->and(FakeWordpress::$options[WordpressPlatform::LAST_WRITER])->toEqual(['tab' => 'tab', 'hash' => 'h', 'author' => 0, 'time' => 1_790_000_500])
        ->and((new Privacy($this->store))->export('ana@example.test'))->toBe(['data' => [], 'done' => true]);
});

it('erases nothing for an address without an account, or without changes', function (string $email) {
    // Entries without a person belong to nobody: they must not match an unknown address.
    $this->store->forgetAuthor(2);
    $before = $this->store->events;

    expect((new Privacy($this->store))->erase($email))->toBe(['items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true])
        ->and($this->store->events)->toBe($before);
})->with(['nobody@example.test', 'new@example.test', '']);

it('answers a request on a site where the tables were never created', function () {
    unset(FakeWordpress::$options[Schema::OPTION]);

    expect((new Privacy($this->store))->export('ana@example.test')['data'])->toBe([])
        ->and((new Privacy($this->store))->erase('ana@example.test')['items_removed'])->toBeFalse();
});

it('suggests a policy text with the retention this site uses', function () {
    FakeWordpress::$options[WordpressPlatform::SETTINGS] = ['keep' => 20, 'days' => 30];
    (new Privacy($this->store))->suggestPolicy();

    expect(FakeWordpress::$policy['Yoolab Layout Sync'])->toContain('at least 30 days')->toContain('last 20 versions')->toContain('privacy-policy-tutorial');
});

it('answers the requests of Joomla the same way, for every template style', function () {
    Factory::$states = [
        'last_config_save.9' => '{"tab":"t","hash":"h","author":2,"time":1790000500}',
        'last_config_save.12' => '{"tab":"t","hash":"h","author":1,"time":1790000500}',
        'last_prune' => '1790000500',
    ];
    $privacy = new JoomlaPrivacy($this->store);
    $exported = $privacy->export(2)->items;
    $privacy->erase(2);

    expect(array_map(static fn($item) => $item->id, $exported))->toBe(['200', '100', '5', 'last_config_save.9'])
        ->and($exported[0]->fields)->toBe(['date' => gmdate('Y-m-d H:i:s', 1_790_000_200) . ' UTC', 'kind' => 'template', 'item' => 'Template 200', 'action' => 'changed'])
        ->and(($this->authors)())->toBe([1 => 230, 0 => 3])
        ->and(array_map(static fn(string $json) => json_decode($json, true)['author'] ?? null, Factory::$states))->toBe(['last_config_save.9' => 0, 'last_config_save.12' => 1, 'last_prune' => null])
        ->and($privacy->export(2)->items)->toBe([]);
});
