<?php

declare(strict_types=1);

namespace LayoutSync\Joomla;

use LayoutSync\Typed;
use Joomla\Database\DatabaseQuery;
use Joomla\Database\ParameterType;
use LayoutSync\Event;
use LayoutSync\Kind;
use LayoutSync\Store;

/** Store on `#__layoutsync_events` / `#__layoutsync_blobs` (created by the install SQL). Bound parameters only. */
final class JoomlaStore implements Store
{
    private const MAX_ROWS = 1_000_000;
    private const EVENTS = '#__layoutsync_events';
    private const BLOBS = '#__layoutsync_blobs';

    public function putBlob(string $hash, string $json): void
    {
        $db = Db::db();
        $compressed = gzcompress($json, 6);
        $data = $compressed === false ? $json : $compressed;
        $size = strlen($json);
        // The query builder has no INSERT IGNORE; values stay bound. Joomla 5.4 promises setQuery() only on its query class.
        $query = Db::query();
        $query instanceof DatabaseQuery || throw new \UnexpectedValueException('Joomla gave a query that takes no SQL text');
        $query
            ->setQuery('INSERT IGNORE INTO ' . Db::name(self::BLOBS) . ' (' . implode(', ', array_map(Db::name(...), ['hash', 'data', 'size'])) . ') VALUES (:hash, :data, :size)')
            ->bind(':hash', $hash)
            ->bind(':data', $data, ParameterType::LARGE_OBJECT)
            ->bind(':size', $size, ParameterType::INTEGER);
        $db->setQuery($query)->execute();
    }

    public function blob(string $hash): ?string
    {
        $db = Db::db();
        $query = Db::query()
            ->select(Db::name('data'))
            ->from(Db::name(self::BLOBS))
            ->where(Db::name('hash') . ' = :hash')
            ->bind(':hash', $hash);
        $data = $db->setQuery($query)->loadResult();
        if (!is_string($data)) {
            return null;
        }

        $json = @gzuncompress($data);

        return $json === false ? $data : $json;
    }

    public function add(Event $event): int
    {
        $db = Db::db();
        $row = (object) [
            'id' => null,
            'kind' => $event->kind->value,
            'item' => $event->item,
            'name' => mb_substr($event->name, 0, 255),
            'action' => $event->action,
            'author_id' => $event->authorId,
            'tab' => $event->tab,
            'created_at' => $event->createdAt,
            'before_hash' => $event->beforeHash,
            'after_hash' => $event->afterHash,
            'group_id' => $event->groupId,
            'label' => $event->label,
        ];
        $db->insertObject(self::EVENTS, $row, 'id');

        // insertObject() writes the auto-increment id back into the object.
        return Typed::int($row->id ?? 0);
    }

    public function get(int $id): ?Event
    {
        $db = Db::db();
        $query = Db::query()
            ->select('*')
            ->from(Db::name(self::EVENTS))
            ->where(Db::name('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);
        $row = $db->setQuery($query)->loadAssoc();

        return is_array($row) ? self::event(Typed::map($row)) : null;
    }

    public function query(?Kind $kind = null, ?string $item = null, int $limit = 50, int $offset = 0, ?int $author = null, ?int $since = null, ?int $until = null): array
    {
        $db = Db::db();
        $query = Db::query()
            ->select('*')
            ->from(Db::name(self::EVENTS))
            ->order(Db::name('id') . ' DESC')
            ->setLimit(max(0, min($limit, self::MAX_ROWS)), max(0, $offset));
        if ($kind !== null) {
            $value = $kind->value;
            $query->where(Db::name('kind') . ' = :kind')->bind(':kind', $value);
        }
        if ($item !== null) {
            $query->where(Db::name('item') . ' = :item')->bind(':item', $item);
        }
        if ($author !== null) {
            $query->where(Db::name('author_id') . ' = :author')->bind(':author', $author, ParameterType::INTEGER);
        }
        if ($since !== null) {
            $query->where(Db::name('created_at') . ' >= :since')->bind(':since', $since, ParameterType::INTEGER);
        }
        if ($until !== null) {
            $query->where(Db::name('created_at') . ' <= :until')->bind(':until', $until, ParameterType::INTEGER);
        }

        return array_map(self::event(...), Db::rows($query));
    }

    public function items(): array
    {
        $db = Db::db();
        $query = Db::query()
            ->select('DISTINCT ' . Db::name('kind') . ', ' . Db::name('item'))
            ->from(Db::name(self::EVENTS));
        $pairs = [];
        foreach (Db::rows($query) as $row) {
            $kind = Kind::tryFrom(Typed::string($row['kind'] ?? ''));
            if ($kind !== null) {
                $pairs[] = [$kind, Typed::string($row['item'] ?? '')];
            }
        }

        return $pairs;
    }

    public function label(int $id, ?string $label): void
    {
        $db = Db::db();
        $row = (object) ['id' => $id, 'label' => $label === null ? null : mb_substr($label, 0, 255)];
        $db->updateObject(self::EVENTS, $row, 'id', true);
    }

    public function forgetAuthor(int $author): int
    {
        $db = Db::db();
        $query = Db::query()
            ->update(Db::name(self::EVENTS))
            ->set(Db::name('author_id') . ' = 0')
            ->where(Db::name('author_id') . ' = :author')
            ->bind(':author', $author, ParameterType::INTEGER);
        $db->setQuery($query)->execute();

        return $db->getAffectedRows();
    }

    public function delete(array $ids): void
    {
        $db = Db::db();
        foreach (array_chunk(array_map('intval', $ids), 500) as $chunk) {
            $query = Db::query()
                ->delete(Db::name(self::EVENTS))
                ->whereIn(Db::name('id'), $chunk);
            $db->setQuery($query)->execute();
        }
    }

    public function pruneBlobs(): int
    {
        $db = Db::db();
        $blobs = Db::name(self::BLOBS);
        $events = Db::name(self::EVENTS);
        $db->setQuery("DELETE b FROM {$blobs} b
            LEFT JOIN {$events} e1 ON e1.before_hash = b.hash
            LEFT JOIN {$events} e2 ON e2.after_hash = b.hash
            WHERE e1.id IS NULL AND e2.id IS NULL")->execute();

        return $db->getAffectedRows();
    }

    /** @param array<string, mixed> $row */
    private static function event(array $row): Event
    {
        $str = static fn(string $key): ?string => isset($row[$key]) && $row[$key] !== '' ? Typed::string($row[$key]) : null;

        return new Event(
            Typed::int($row['id']),
            Kind::from(Typed::string($row['kind'])),
            Typed::string($row['item']),
            Typed::string($row['name']),
            Typed::string($row['action']),
            Typed::int($row['author_id']),
            $str('tab'),
            Typed::int($row['created_at']),
            $str('before_hash'),
            $str('after_hash'),
            Typed::string($row['group_id']),
            $str('label'),
        );
    }
}
