<?php

declare(strict_types=1);

// The few WordPress calls the privacy tools and Schema make, for unit tests only.

if (!function_exists('get_option')) {
    final class WP_User
    {
        public function __construct(public int $ID, public string $display_name) {}
    }

    /** One WordPress site: its options, the accounts by e-mail address, the suggested policy texts. */
    final class FakeWordpress
    {
        /** @var array<string, mixed> */
        public static array $options = [];

        /** @var array<string, int> */
        public static array $accounts = [];

        /** @var array<string, string> */
        public static array $policy = [];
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
