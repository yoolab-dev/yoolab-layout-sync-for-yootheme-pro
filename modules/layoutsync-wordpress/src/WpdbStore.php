<?php

declare(strict_types=1);

namespace LayoutSync\Wordpress;

use LayoutSync\Typed;
use LayoutSync\Event;
use LayoutSync\Kind;
use LayoutSync\Store;

/** Store on two custom tables; content gzip-compressed. Every query is prepared. */
final class WpdbStore implements Store
{
    private const MAX_ROWS = 1_000_000;

    public function putBlob(string $hash, string $json): void
    {
        $wpdb = Schema::db();
        $data = gzcompress($json, 6);
        $stored = $wpdb->query(self::sql(
            'INSERT IGNORE INTO %i (hash, data, size) VALUES (%s, %s, %d)',
            Schema::blobs(),
            $hash,
            $data === false ? $json : $data,
            strlen($json),
        ));
        if ($stored === false) {
            throw new \RuntimeException('Layout Sync: content could not be stored: ' . $wpdb->last_error);
        }
    }

    public function blob(string $hash): ?string
    {
        $wpdb = Schema::db();
        $data = $wpdb->get_var(self::sql('SELECT data FROM %i WHERE hash = %s', Schema::blobs(), $hash));
        if (!is_string($data)) {
            return null;
        }

        $json = @gzuncompress($data);

        return $json === false ? $data : $json;
    }

    public function add(Event $event): int
    {
        $wpdb = Schema::db();
        $stored = $wpdb->insert(Schema::events(), [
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
        ], ['%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s']);
        if ($stored === false) {
            $error = $wpdb->last_error;
            // The table may be gone, after a partial restore of the database for example: the next request checks and creates it.
            delete_option(Schema::OPTION);
            throw new \RuntimeException('Layout Sync: the change could not be stored: ' . $error);
        }

        return Typed::int($wpdb->insert_id);
    }

    public function get(int $id): ?Event
    {
        $wpdb = Schema::db();
        $row = $wpdb->get_row(self::sql('SELECT * FROM %i WHERE id = %d', Schema::events(), $id), ARRAY_A);

        return is_array($row) ? self::event(Typed::map($row)) : null;
    }

    public function query(?Kind $kind = null, ?string $item = null, int $limit = 50, int $offset = 0, ?int $author = null, ?int $since = null, ?int $until = null): array
    {
        $wpdb = Schema::db();
        // Every part of the query text is written here; the values, the table's name included, go in through placeholders.
        $where = '1 = 1';
        $args = [Schema::events()];
        if ($kind !== null) {
            $where .= ' AND kind = %s';
            $args[] = $kind->value;
        }
        if ($item !== null) {
            $where .= ' AND item = %s';
            $args[] = $item;
        }
        if ($author !== null) {
            $where .= ' AND author_id = %d';
            $args[] = $author;
        }
        if ($since !== null) {
            $where .= ' AND created_at >= %d';
            $args[] = $since;
        }
        if ($until !== null) {
            $where .= ' AND created_at <= %d';
            $args[] = $until;
        }
        $args[] = max(0, min($limit, self::MAX_ROWS));
        $args[] = max(0, $offset);

        $rows = $wpdb->get_results(self::sql('SELECT * FROM %i WHERE ' . $where . ' ORDER BY id DESC LIMIT %d OFFSET %d', ...$args), ARRAY_A);

        return array_map(self::event(...), self::rows($rows));
    }

    public function items(): array
    {
        $wpdb = Schema::db();
        $rows = $wpdb->get_results('SELECT DISTINCT kind, item FROM ' . Schema::events(), ARRAY_A);
        $pairs = [];
        foreach (self::rows($rows) as $row) {
            $kind = Kind::tryFrom(Typed::string($row['kind'] ?? ''));
            if ($kind !== null) {
                $pairs[] = [$kind, Typed::string($row['item'] ?? '')];
            }
        }

        return $pairs;
    }

    public function label(int $id, ?string $label): void
    {
        $wpdb = Schema::db();
        $wpdb->update(Schema::events(), ['label' => $label === null ? null : mb_substr($label, 0, 255)], ['id' => $id], ['%s'], ['%d']);
    }

    public function forgetAuthor(int $author): int
    {
        $wpdb = Schema::db();
        $changed = $wpdb->update(Schema::events(), ['author_id' => 0], ['author_id' => $author], ['%d'], ['%d']);
        if ($changed === false) {
            throw new \RuntimeException('Layout Sync: the author could not be removed: ' . $wpdb->last_error);
        }

        return $changed;
    }

    public function delete(array $ids): void
    {
        $wpdb = Schema::db();
        foreach (array_chunk(array_map('intval', $ids), 500) as $chunk) {
            $wpdb->query(self::sql('DELETE FROM %i WHERE id IN (' . implode(',', array_fill(0, count($chunk), '%d')) . ')', Schema::events(), ...$chunk));
        }
    }

    public function pruneBlobs(): int
    {
        $wpdb = Schema::db();
        $events = Schema::events();
        $deleted = $wpdb->query('DELETE b FROM ' . Schema::blobs() . " b
            LEFT JOIN {$events} e1 ON e1.before_hash = b.hash
            LEFT JOIN {$events} e2 ON e2.after_hash = b.hash
            WHERE e1.id IS NULL AND e2.id IS NULL");

        return is_int($deleted) ? $deleted : 0;
    }

    /**
     * The query with its values put in by WordPress. The text itself must be written in this file (WordPress's own rule for
     * prepare()): a table's name goes in as a value too, through %i.
     *
     * @param literal-string $query
     */
    private static function sql(string $query, mixed ...$args): string
    {
        return Schema::db()->prepare($query, ...$args) ?? throw new \RuntimeException('Layout Sync: WordPress refused a query');
    }

    /**
     * What WordPress read, each row as column => value; no rows when the query failed.
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(mixed $rows): array
    {
        return array_map(Typed::map(...), is_array($rows) ? array_values($rows) : []);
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
