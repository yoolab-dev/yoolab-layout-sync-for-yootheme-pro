<?php

declare(strict_types=1);

namespace LayoutSync\Wordpress;

/** Creates and upgrades the plugin's two tables (dbDelta), once per schema version. */
final class Schema
{
    /** 2: same tables as 1; the option itself became autoloaded. */
    public const VERSION = '2';
    public const OPTION = 'layoutsync_db_version';
    private const RETRY = 'retry:';

    public static function db(): \wpdb
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;

        return $wpdb instanceof \wpdb ? $wpdb : throw new \RuntimeException('Layout Sync: WordPress has no database connection');
    }

    public static function events(): string
    {
        $wpdb = self::db();
        return $wpdb->prefix . 'layoutsync_events';
    }

    public static function blobs(): string
    {
        $wpdb = self::db();
        return $wpdb->prefix . 'layoutsync_blobs';
    }

    /**
     * `wpmu_drop_tables`: when a network deletes a site, WordPress drops these with the site's own tables.
     *
     * @param array<string> $tables
     * @return array<string>
     */
    public static function withSite(array $tables, int $site): array
    {
        $wpdb = self::db();
        $prefix = $wpdb->get_blog_prefix($site);

        return [...$tables, "{$prefix}layoutsync_events", "{$prefix}layoutsync_blobs"];
    }

    public static function ensure(): void
    {
        $installed = get_option(self::OPTION);
        // A database that refuses new tables is asked again after an hour, not on every page.
        if ($installed === self::VERSION || (is_string($installed) && str_starts_with($installed, self::RETRY) && time() < (int) substr($installed, strlen(self::RETRY)))) {
            return;
        }

        $wpdb = self::db();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $events = self::events();
        $blobs = self::blobs();

        // dbDelta syntax: one column per line, two spaces after PRIMARY KEY.
        dbDelta("CREATE TABLE {$events} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  kind varchar(20) NOT NULL,
  item varchar(191) NOT NULL,
  name varchar(255) NOT NULL DEFAULT '',
  action varchar(20) NOT NULL,
  author_id bigint(20) unsigned NOT NULL DEFAULT 0,
  tab varchar(64) DEFAULT NULL,
  created_at bigint(20) unsigned NOT NULL,
  before_hash char(64) DEFAULT NULL,
  after_hash char(64) DEFAULT NULL,
  group_id varchar(32) NOT NULL,
  label varchar(255) DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY kind_item (kind,item,id),
  KEY created_at (created_at),
  KEY before_hash (before_hash),
  KEY after_hash (after_hash)
) {$charset};
CREATE TABLE {$blobs} (
  hash char(64) NOT NULL,
  data longblob NOT NULL,
  size int(10) unsigned NOT NULL,
  PRIMARY KEY  (hash)
) {$charset};");

        // Read on every request (init), so it is autoloaded: no query of its own.
        $missing = array_filter([$events, $blobs], static fn(string $table): bool => $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table);
        update_option(self::OPTION, $missing === [] ? self::VERSION : self::RETRY . (time() + HOUR_IN_SECONDS), true);
        if ($missing !== []) {
            throw new \RuntimeException('Layout Sync: the database did not create ' . implode(' and ', $missing) . ': ' . $wpdb->last_error);
        }
    }

    public static function drop(): void
    {
        $wpdb = self::db();
        $wpdb->query('DROP TABLE IF EXISTS ' . self::events());
        $wpdb->query('DROP TABLE IF EXISTS ' . self::blobs());
        delete_option(self::OPTION);
    }
}
