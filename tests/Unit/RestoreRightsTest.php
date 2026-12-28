<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use LayoutSync\AgencyKeys;
use LayoutSync\Event;
use LayoutSync\Joomla\JoomlaPlatform;
use LayoutSync\Kind;
use YOOtheme\FakeContainer;

require_once __DIR__ . '/../Fakes/white-label.php';
require_once __DIR__ . '/../Fakes/joomla.php';

function restoreEvent(Kind $kind, string $item): Event
{
    return new Event(1, $kind, $item, $item, 'changed', 1, null, 0, null, null, 'g');
}

function whiteLabel(bool $client, bool $hideTechnical = true): void
{
    FakeContainer::$services = [
        \YOOtheme\Storage::class => new \YOOtheme\Storage(),
        \WhiteLabel\Platform::class => new class ($client, $hideTechnical) implements \WhiteLabel\Platform {
            public function __construct(private bool $client, private bool $hide) {}

            public function settings(): object
            {
                return (object) ['hideTechnical' => $this->hide];
            }

            public function isClient(): bool
            {
                return $this->client;
            }
        },
    ];
}

beforeEach(function () {
    FakeContainer::$services = [];
    Factory::$rights = ['core.edit com_templates', 'core.edit com_content'];
    Factory::$articles = [];
});

it('does not let a White Label client restore a setting the agency keeps', function () {
    whiteLabel(client: true);

    expect(AgencyKeys::protects(restoreEvent(Kind::ConfigGroup, 'webp')))->toBeTrue()
        ->and(AgencyKeys::protects(restoreEvent(Kind::ConfigGroup, 'custom')))->toBeTrue() // holds custom.nested
        ->and(AgencyKeys::protects(restoreEvent(Kind::ConfigGroup, '13:webp')))->toBeTrue() // Joomla: style:key
        ->and(AgencyKeys::protects(restoreEvent(Kind::ConfigGroup, '13:custom')))->toBeTrue()
        ->and(AgencyKeys::protects(restoreEvent(Kind::ConfigGroup, '13:header')))->toBeFalse()
        ->and(AgencyKeys::protects(restoreEvent(Kind::ConfigGroup, 'header')))->toBeFalse()
        ->and(AgencyKeys::protects(restoreEvent(Kind::Library, 'webp')))->toBeFalse()
        ->and((new JoomlaPlatform())->canRestore(restoreEvent(Kind::ConfigGroup, 'webp')))->toBeFalse()
        ->and((new JoomlaPlatform())->canRestore(restoreEvent(Kind::ConfigGroup, 'header')))->toBeTrue();
});

it('restores everything for the agency, without White Label, or with its technical panels shown', function (?bool $client, bool $hide) {
    if ($client !== null) {
        whiteLabel($client, $hide);
    }
    expect(AgencyKeys::protects(restoreEvent(Kind::ConfigGroup, 'webp')))->toBeFalse();
})->with(['agency' => [false, true], 'White Label not running' => [null, true], 'panels shown' => [true, false]]);

it('keeps the history of a deleted Joomla article to those who manage the plugin', function () {
    $deleted = restoreEvent(Kind::Page, '12');
    expect((new JoomlaPlatform())->canRestore($deleted))->toBeFalse();

    // Every Manager has this one, from Joomla's general rules.
    Factory::$rights[] = 'core.edit com_plugins';
    expect((new JoomlaPlatform())->canManage())->toBeFalse()
        ->and((new JoomlaPlatform())->canRestore($deleted))->toBeFalse();

    Factory::$rights[] = 'core.manage com_plugins';
    expect((new JoomlaPlatform())->canManage())->toBeTrue()
        ->and((new JoomlaPlatform())->canRestore($deleted))->toBeTrue();

    Factory::$rights = ['core.edit com_plugins', 'core.manage com_plugins'];
    expect((new JoomlaPlatform())->canRestore($deleted))->toBeFalse();
});

it('follows the rights of an existing Joomla article, or of its author', function () {
    Factory::$articles = [12 => 7, 13 => 8];
    expect((new JoomlaPlatform())->canRestore(restoreEvent(Kind::Page, '12')))->toBeFalse();

    Factory::$rights = ['core.edit.own com_content.article.12', 'core.edit.own com_content.article.13'];
    expect((new JoomlaPlatform())->canRestore(restoreEvent(Kind::Page, '12')))->toBeTrue()
        ->and((new JoomlaPlatform())->canRestore(restoreEvent(Kind::Page, '13')))->toBeFalse();
});
