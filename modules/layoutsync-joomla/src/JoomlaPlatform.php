<?php

declare(strict_types=1);

namespace LayoutSync\Joomla;

use LayoutSync\Typed;
use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\User\UserFactoryInterface;
use LayoutSync\AgencyKeys;
use LayoutSync\Event;
use LayoutSync\Kind;
use LayoutSync\Platform;
use YOOtheme\Config;

use function YOOtheme\app;

final class JoomlaPlatform implements Platform
{
    /** Encoding of YOOtheme's Joomla CustomizerController and Storage. */
    public const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /** State: who stored the config of a style last {tab, hash, author, time}; the style id follows. */
    public const LAST_WRITER = 'last_config_save.';

    public static function lastWriterKey(int $styleId): string
    {
        return self::LAST_WRITER . $styleId;
    }

    public static function styleId(): int
    {
        $id = class_exists(Config::class, false) ? app(Config::class)->get('theme.id') : null;

        return Db::styleId($id);
    }

    public function storedConfigRaw(): string
    {
        return Db::configRaw(self::styleId());
    }

    public function lastConfigWriter(): ?array
    {
        $last = Db::state(self::lastWriterKey(self::styleId()));
        if (!is_array($last) || !is_string($last['hash'] ?? null)) {
            return null;
        }

        return [
            'tab' => is_string($last['tab'] ?? null) ? $last['tab'] : null,
            'hash' => $last['hash'],
            'author' => Typed::int($last['author'] ?? 0),
            'time' => Typed::int($last['time'] ?? 0),
        ];
    }

    public function currentUser(): int
    {
        try {
            return Typed::int(Factory::getApplication()->getIdentity()->id ?? 0);
        } catch (\Throwable) {
            return 0; // console: no user
        }
    }

    public function userName(int $id): string
    {
        if ($id <= 0) {
            return '';
        }
        $users = Factory::getContainer()->get(UserFactoryInterface::class);
        $users instanceof UserFactoryInterface || throw new \UnexpectedValueException('Joomla has no user factory');
        $user = $users->loadUserById($id);

        return Typed::string($user->name ?: $user->username);
    }

    public function locale(): string
    {
        return Factory::getApplication()->getLanguage()->getTag();
    }

    public function loadSettings(): array
    {
        return Db::pluginParams();
    }

    public function storeSettings(array $settings): void
    {
        // Same names as the manifest's <config> fields, so the plugin manager shows them too.
        Db::setPluginParams(array_merge(Db::pluginParams(), array_map(static fn($v) => is_bool($v) ? (int) $v : $v, $settings)));
    }

    public function siteRoot(): string
    {
        return rtrim(Uri::root(), '/') . '/';
    }

    public function canView(): bool
    {
        return (bool) Factory::getApplication()->getIdentity()?->authorise('core.edit', 'com_templates');
    }

    public function canRestore(Event $event): bool
    {
        if ($event->kind !== Kind::Page) {
            return $this->canView() && !AgencyKeys::protects($event);
        }
        $user = Factory::getApplication()->getIdentity();
        $author = Db::articleAuthor(Typed::int($event->item));
        if ($author === null) {
            // Deleted for good: its category's rules went with it, and Joomla answers with the general ones,
            // which are not enough on their own.
            return $user !== null && $user->authorise('core.edit', 'com_content') && $this->canManage();
        }

        // Edit, or edit own for the article's author.
        return $user !== null && ($user->authorise('core.edit', "com_content.article.{$event->item}")
            || ($user->authorise('core.edit.own', "com_content.article.{$event->item}") && $author === Typed::int($user->id)));
    }

    /**
     * The right to edit the plugin in the plugin manager, where the same settings live. Joomla asks for both:
     * `core.edit` alone comes with the general rules, so every Manager has it, but cannot open that screen.
     */
    public function canManage(): bool
    {
        $user = Factory::getApplication()->getIdentity();

        return $user !== null && $user->authorise('core.manage', 'com_plugins') && $user->authorise('core.edit', 'com_plugins');
    }

    /** @param array<mixed> $values */
    public function recordLastWriter(int $styleId, ?string $tab, array $values): void
    {
        Db::setState(self::lastWriterKey($styleId), [
            'tab' => $tab,
            'hash' => \LayoutSync\ConflictGuard::hash(Typed::string(json_encode($values, self::JSON))),
            'author' => $this->currentUser(),
            'time' => time(),
        ]);
    }
}
