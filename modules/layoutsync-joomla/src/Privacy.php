<?php

declare(strict_types=1);

namespace LayoutSync\Joomla;

use LayoutSync\Typed;
use Joomla\Component\Privacy\Administrator\Export\Domain;
use Joomla\Component\Privacy\Administrator\Export\Field;
use Joomla\Component\Privacy\Administrator\Export\Item;
use LayoutSync\Store;

/**
 * Users → Privacy → Requests. The history holds one thing about a person: the number of the account that made a
 * change (and of the last one to save the theme settings). Names are read from the account when they are shown.
 *
 * Needs no YOOtheme Pro: the history stays when the site moves to another template.
 */
final class Privacy
{
    public function __construct(private readonly Store $store) {}

    /** What this person changed and when. The versions themselves are the site's content, not data about them. */
    public function export(int $user): Domain
    {
        $domain = new Domain();
        $domain->name = 'layoutsync_history';
        $domain->description = 'yoolab_layout_sync_history_data';

        foreach ($this->store->query(null, null, PHP_INT_MAX, 0, $user) as $event) {
            $domain->addItem(self::item(Typed::string($event->id), [
                'date' => self::date($event->createdAt),
                'kind' => $event->kind->value,
                'item' => $event->name,
                'action' => $event->action,
            ]));
        }
        foreach (Db::states(JoomlaPlatform::LAST_WRITER) as $name => $last) {
            if (self::isBy($last, $user)) {
                $domain->addItem(self::item($name, ['date' => self::date(Typed::int($last['time'] ?? 0)), 'action' => 'last save of the theme settings']));
            }
        }

        return $domain;
    }

    /** Takes the person off the history. The versions stay: they are the site's restore points. */
    public function erase(int $user): void
    {
        $this->store->forgetAuthor($user);
        foreach (Db::states(JoomlaPlatform::LAST_WRITER) as $name => $last) {
            if (self::isBy($last, $user)) {
                Db::setState($name, ['author' => 0] + $last);
            }
        }
    }

    /** @phpstan-assert-if-true array<mixed> $last */
    private static function isBy(mixed $last, int $user): bool
    {
        return is_array($last) && Typed::int($last['author'] ?? 0) === $user;
    }

    /** @param array<string, string> $fields */
    private static function item(string $id, array $fields): Item
    {
        $item = new Item();
        $item->id = $id;
        foreach ($fields as $name => $value) {
            $field = new Field();
            $field->name = $name;
            $field->value = $value;
            $item->addField($field);
        }

        return $item;
    }

    private static function date(int $time): string
    {
        return gmdate('Y-m-d H:i:s', $time) . ' UTC';
    }
}
