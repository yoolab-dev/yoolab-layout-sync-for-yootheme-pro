<?php

declare(strict_types=1);

// The few WordPress calls the privacy tools and Schema make, for unit tests only.

if (!function_exists('get_option')) {
    final class WP_User
    {
        public function __construct(public int $ID, public string $display_name) {}
    }

    final class WP_Post
    {
        public function __construct(public string $post_content) {}
    }

    /** One WordPress site: its options, its posts, the accounts by e-mail address, the suggested policy texts. */
    final class FakeWordpress
    {
        /** @var array<int, mixed> what get_post() answers, by id */
        public static array $posts = [];

        /** @var array<string, mixed> */
        public static array $options = [];

        /** @var array<string, int> */
        public static array $accounts = [];

        /** @var array<string, string> */
        public static array $policy = [];
    }

    /** A database that keeps nothing: `$fails` makes every write fail, `$tables` are the tables it has. */
    class wpdb
    {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;
        public bool $fails = false;

        /** @var list<string> */
        public array $tables = [];

        public function get_blog_prefix(int $site): string
        {
            return "wp_{$site}_";
        }

        public function get_charset_collate(): string
        {
            return '';
        }

        public function esc_like(string $text): string
        {
            return $text;
        }

        /** Every query it was asked to run or to read from, in order. */
        public array $queries = [];

        /** What get_row() and get_results() answer. */
        public mixed $rows = null;

        /** Like WordPress: %i is a table's or a column's name, in backticks. Texts go in without quotes here. */
        public function prepare(string $query, mixed ...$args): string
        {
            return (string) preg_replace_callback('/%[isd]/', static function (array $m) use (&$args): string {
                $value = array_shift($args);

                return match ($m[0]) {
                    '%i' => "`{$value}`",
                    '%d' => (string) (int) $value,
                    default => (string) $value,
                };
            }, $query);
        }

        public function get_var(string $query): ?string
        {
            $this->queries[] = $query;

            return array_find($this->tables, static fn(string $table): bool => str_ends_with($query, " {$table}"));
        }

        public function query(string $query): int|bool
        {
            $this->queries[] = $query;

            return !$this->fails;
        }

        public function get_row(string $query, string $output = 'OBJECT'): mixed
        {
            $this->queries[] = $query;

            return $this->rows;
        }

        public function get_results(string $query, string $output = 'OBJECT'): mixed
        {
            $this->queries[] = $query;

            return $this->rows;
        }

        /** @param array<string, mixed> $data */
        public function insert(string $table, array $data): int|false
        {
            $this->last_error = $this->fails ? 'no such table' : '';

            return $this->fails ? false : ++$this->insert_id;
        }
    }

    function get_post(int $id): mixed
    {
        return FakeWordpress::$posts[$id] ?? null;
    }

    function delete_option(string $name): bool
    {
        unset(FakeWordpress::$options[$name]);

        return true;
    }

    function dbDelta(string $queries): void
    {
        FakeWordpress::$options['asked'] = (FakeWordpress::$options['asked'] ?? 0) + 1;
    }

    function get_option(string $name, mixed $default = false): mixed
    {
        return FakeWordpress::$options[$name] ?? $default;
    }

    function update_option(string $name, mixed $value, ?bool $autoload = null): bool
    {
        FakeWordpress::$options[$name] = $value;

        return true;
    }

    function get_user_by(string $field, string $value): WP_User|false
    {
        $id = $field === 'email' ? (FakeWordpress::$accounts[$value] ?? 0) : 0;

        return $id > 0 ? new WP_User($id, "User {$id}") : false;
    }

    function wp_add_privacy_policy_content(string $plugin, string $text): void
    {
        FakeWordpress::$policy[$plugin] = $text;
    }

    function wp_kses_post(string $text): string
    {
        return $text;
    }

    function __(string $text, string $domain): string
    {
        return $text;
    }

    function _n(string $one, string $many, int $number, string $domain): string
    {
        return $number === 1 ? $one : $many;
    }

    function esc_html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES);
    }
}
