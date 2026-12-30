<?php

declare(strict_types=1);

namespace LayoutSync\Wordpress;

use LayoutSync\Event;
use LayoutSync\Guard;
use LayoutSync\Kind;
use LayoutSync\Settings;
use LayoutSync\Store;
use LayoutSync\Typed;

/**
 * WordPress's privacy tools. The history holds one thing about a person: the number of the account that made a
 * change (and of the last one to save the theme settings). Names are read from the account when they are shown.
 *
 * Needs no YOOtheme Pro: the history stays when the site moves to another theme.
 */
final class Privacy
{
    /** Entries per request of the export. */
    public const PAGE = 100;

    public function __construct(private readonly Store $store) {}

    public static function register(): void
    {
        $privacy = new self(new WpdbStore());

        // Runs on every request of the dashboard, saves included.
        add_action('admin_init', static fn() => Guard::run('privacy text', $privacy->suggestPolicy(...)));
        add_filter('wp_privacy_personal_data_exporters', static fn(array $exporters): array => $exporters + ['layoutsync' => [
            'exporter_friendly_name' => 'Yoolab Layout Sync',
            'callback' => [$privacy, 'export'],
        ]]);
        add_filter('wp_privacy_personal_data_erasers', static fn(array $erasers): array => $erasers + ['layoutsync' => [
            'eraser_friendly_name' => 'Yoolab Layout Sync',
            'callback' => [$privacy, 'erase'],
        ]]);
    }

    /** Settings → Privacy → Policy Guide. Core compares the text on every admin request, so it is added on every one. */
    public function suggestPolicy(): void
    {
        $settings = Settings::load(new WordpressPlatform());
        $guide = __('This plugin keeps the earlier versions of your theme settings, templates, library items and pages. With each one it stores the date and the number of the account that made the change, never a name, an e-mail address or an IP address. The versions hold what your pages and templates held, so they can contain personal data you published.', 'yoolab-layout-sync-for-yootheme-pro');
        $text = sprintf(
            /* translators: 1: number of days, 2: number of versions */
            __('When you change the design or a page of this site while signed in, we keep the earlier version with the date and the number of your account, so that it can be restored. We keep these entries for at least %1$d days. The last %2$d versions of each item, and versions that were given a name, are kept longer. We do not share them with anyone.', 'yoolab-layout-sync-for-yootheme-pro'),
            $settings->days,
            $settings->keep,
        );

        wp_add_privacy_policy_content('Yoolab Layout Sync', wp_kses_post(
            '<p class="privacy-policy-tutorial">' . $guide . '</p>'
            . '<p><strong class="privacy-policy-tutorial">' . __('Suggested text:', 'yoolab-layout-sync-for-yootheme-pro') . ' </strong>' . $text . '</p>',
        ));
    }

    /**
     * What this person changed and when. The versions themselves are the site's content, not data about them.
     *
     * @return array{data: list<array<string, mixed>>, done: bool}
     */
    public function export(string $email, int $page = 1): array
    {
        $user = $this->user($email);
        if ($user === 0) {
            return ['data' => [], 'done' => true];
        }

        $events = $this->store->query(null, null, self::PAGE, (max(1, $page) - 1) * self::PAGE, $user);
        $data = array_map(self::item(...), $events);
        $done = count($events) < self::PAGE;
        $last = (new WordpressPlatform())->lastConfigWriter();
        if ($done && $last !== null && $last['author'] === $user) {
            $data[] = self::group('layoutsync-last-save', [__('Last save of the theme settings', 'yoolab-layout-sync-for-yootheme-pro') => self::date($last['time'])]);
        }

        return ['data' => $data, 'done' => $done];
    }

    /**
     * Takes the person off the history. The versions stay: they are the site's restore points. One statement does it
     * all, so there is no second page.
     *
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
     */
    public function erase(string $email, int $page = 1): array
    {
        $user = $this->user($email);
        $entries = $user === 0 ? 0 : $this->store->forgetAuthor($user);
        $last = get_option(WordpressPlatform::LAST_WRITER);
        $saved = $user !== 0 && is_array($last) && Typed::int($last['author'] ?? 0) === $user;
        if ($saved) {
            update_option(WordpressPlatform::LAST_WRITER, ['author' => 0] + $last, false);
        }

        return [
            'items_removed' => $entries > 0 || $saved,
            'items_retained' => false,
            'messages' => $entries === 0 ? [] : [esc_html(sprintf(
                /* translators: %d: number of history entries */
                _n(
                    'Yoolab Layout Sync: %d history entry no longer says who made the change. The version itself was kept, so that it can still be restored.',
                    'Yoolab Layout Sync: %d history entries no longer say who made the change. The versions themselves were kept, so that they can still be restored.',
                    $entries,
                    'yoolab-layout-sync-for-yootheme-pro',
                ),
                $entries,
            ))],
            'done' => true,
        ];
    }

    /** The account with this address; 0 when there is none, or when the plugin never recorded anything here. */
    private function user(string $email): int
    {
        $user = get_option(Schema::OPTION) === false ? false : get_user_by('email', trim($email));

        return $user === false ? 0 : $user->ID;
    }

    /** @return array<string, mixed> */
    private static function item(Event $event): array
    {
        return self::group("layoutsync-{$event->id}", [
            __('Date', 'yoolab-layout-sync-for-yootheme-pro') => self::date($event->createdAt),
            __('Item', 'yoolab-layout-sync-for-yootheme-pro') => self::kind($event->kind) . ': ' . $event->name,
            __('Action', 'yoolab-layout-sync-for-yootheme-pro') => self::action($event->action),
        ]);
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, mixed>
     */
    private static function group(string $id, array $fields): array
    {
        return [
            'group_id' => 'layoutsync',
            'group_label' => __('Changes to the site design (Yoolab Layout Sync)', 'yoolab-layout-sync-for-yootheme-pro'),
            'item_id' => $id,
            'data' => array_map(static fn(string $name, string $value): array => ['name' => $name, 'value' => $value], array_keys($fields), $fields),
        ];
    }

    private static function date(int $time): string
    {
        return gmdate('Y-m-d H:i:s', $time) . ' UTC';
    }

    /** Same words as the History panel. */
    private static function kind(Kind $kind): string
    {
        return match ($kind) {
            Kind::ConfigGroup => __('Setting', 'yoolab-layout-sync-for-yootheme-pro'),
            Kind::Template => __('Template', 'yoolab-layout-sync-for-yootheme-pro'),
            Kind::Library => __('Library', 'yoolab-layout-sync-for-yootheme-pro'),
            Kind::Storage => __('All templates & library', 'yoolab-layout-sync-for-yootheme-pro'),
            Kind::Page => __('Page', 'yoolab-layout-sync-for-yootheme-pro'),
        };
    }

    private static function action(string $action): string
    {
        return match ($action) {
            'added' => __('added', 'yoolab-layout-sync-for-yootheme-pro'),
            'changed' => __('changed', 'yoolab-layout-sync-for-yootheme-pro'),
            'deleted' => __('deleted', 'yoolab-layout-sync-for-yootheme-pro'),
            'restored' => __('restored', 'yoolab-layout-sync-for-yootheme-pro'),
            'wiped' => __('many items removed', 'yoolab-layout-sync-for-yootheme-pro'),
            default => $action,
        };
    }
}
