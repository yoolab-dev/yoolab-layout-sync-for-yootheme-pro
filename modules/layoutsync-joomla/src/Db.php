<?php

declare(strict_types=1);

namespace LayoutSync\Joomla;

use LayoutSync\Typed;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Database\QueryInterface;

/**
 * Where YOOtheme keeps its data on Joomla, read and written the way YOOtheme does:
 * templates/library in `#__extensions.custom_data` (element `yootheme`, folder `system`),
 * theme config in `#__template_styles.params['config']`. Plus the plugin's small state table.
 */
final class Db
{
    public static function db(): DatabaseInterface
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        return $db instanceof DatabaseInterface ? $db : throw new \UnexpectedValueException('Joomla has no database');
    }

    /**
     * A new query. Joomla 5.4's DatabaseInterface has no createQuery(), only its drivers have it; Joomla 6 declares it.
     * getQuery(true) exists on both and logs a deprecation. For the release that drops Joomla 5: self::db()->createQuery().
     */
    public static function query(): QueryInterface
    {
        $db = self::db();

        return $db instanceof DatabaseDriver ? $db->createQuery() : $db->getQuery(true);
    }

    /**
     * The rows of a query, each as column => value. loadAssocList() declares "mixed".
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(QueryInterface|string $query): array
    {
        $rows = self::db()->setQuery($query)->loadAssocList();

        return array_map(Typed::map(...), is_array($rows) ? array_values($rows) : []);
    }

    /** quoteName() declares "array|string" whatever it is given; one name gives one string. */
    public static function name(string $name): string
    {
        $quoted = self::db()->quoteName($name);

        return is_string($quoted) ? $quoted : throw new \UnexpectedValueException('quoteName() gave no string for ' . $name);
    }

    public static function storageRaw(): string
    {
        $db = self::db();
        $query = self::query()
            ->select(self::name('custom_data'))
            ->from(self::name('#__extensions'))
            ->where([self::name('element') . ' = ' . $db->quote('yootheme'), self::name('folder') . ' = ' . $db->quote('system')]);

        return Typed::string($db->setQuery($query)->loadResult());
    }

    public static function setStorageRaw(string $json): void
    {
        $db = self::db();
        $query = self::query()
            ->update(self::name('#__extensions'))
            ->set(self::name('custom_data') . ' = :data')
            ->where([self::name('element') . ' = ' . $db->quote('yootheme'), self::name('folder') . ' = ' . $db->quote('system')])
            ->bind(':data', $json);
        $db->setQuery($query)->execute();
    }

    /** The site style the customizer edits: YOOtheme's `theme.id` when known, else the default YOOtheme style. */
    public static function styleId(mixed $fromConfig = null): int
    {
        if (is_numeric($fromConfig) && Typed::int($fromConfig) > 0) {
            return Typed::int($fromConfig);
        }

        $db = self::db();
        $query = self::query()
            ->select(self::name('id'))
            ->from(self::name('#__template_styles'))
            ->where([self::name('template') . ' = ' . $db->quote('yootheme'), self::name('client_id') . ' = 0'])
            ->order([self::name('home') . ' DESC', self::name('id') . ' ASC'])
            ->setLimit(1);

        return Typed::int($db->setQuery($query)->loadResult());
    }

    /** The theme config JSON exactly as YOOtheme's CustomizerController stored it. */
    public static function configRaw(int $styleId): string
    {
        $params = json_decode(self::styleParams($styleId), true);

        return is_array($params) && is_string($params['config'] ?? null) ? $params['config'] : '';
    }

    public static function setConfigRaw(int $styleId, string $encoded): void
    {
        $params = json_decode(self::styleParams($styleId), true);
        $params = ['config' => $encoded] + (is_array($params) ? $params : []);
        $json = json_encode($params, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $db = self::db();
        $query = self::query()
            ->update(self::name('#__template_styles'))
            ->set(self::name('params') . ' = :params')
            ->where(self::name('id') . ' = :id')
            ->bind(':params', $json)
            ->bind(':id', $styleId, ParameterType::INTEGER);
        $db->setQuery($query)->execute();
    }

    public static function articleFulltext(int $id): ?string
    {
        $db = self::db();
        $query = self::query()
            ->select(self::name('fulltext'))
            ->from(self::name('#__content'))
            ->where(self::name('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);
        $value = $db->setQuery($query)->loadResult();

        return is_string($value) ? $value : null;
    }

    public static function articleTitle(int $id): string
    {
        $db = self::db();
        $query = self::query()
            ->select(self::name('title'))
            ->from(self::name('#__content'))
            ->where(self::name('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);

        return Typed::string($db->setQuery($query)->loadResult());
    }

    /** The article's author (0 = nobody), or null when there is no such article. */
    public static function articleAuthor(int $id): ?int
    {
        $db = self::db();
        $query = self::query()
            ->select(self::name('created_by'))
            ->from(self::name('#__content'))
            ->where(self::name('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);

        $author = $db->setQuery($query)->loadResult();

        return $author === null ? null : Typed::int($author);
    }

    /** @return array<mixed> params of plg_system_layoutsync */
    public static function pluginParams(): array
    {
        $db = self::db();
        $query = self::query()
            ->select(self::name('params'))
            ->from(self::name('#__extensions'))
            ->where([self::name('element') . ' = ' . $db->quote('layoutsync'), self::name('folder') . ' = ' . $db->quote('system'), self::name('type') . ' = ' . $db->quote('plugin')]);
        $params = json_decode(Typed::string($db->setQuery($query)->loadResult()), true);

        return is_array($params) ? $params : [];
    }

    /** @param array<mixed> $params */
    public static function setPluginParams(array $params): void
    {
        $db = self::db();
        $json = json_encode($params, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $query = self::query()
            ->update(self::name('#__extensions'))
            ->set(self::name('params') . ' = :params')
            ->where([self::name('element') . ' = ' . $db->quote('layoutsync'), self::name('folder') . ' = ' . $db->quote('system'), self::name('type') . ' = ' . $db->quote('plugin')])
            ->bind(':params', $json);
        $db->setQuery($query)->execute();
    }

    public static function state(string $name): mixed
    {
        $db = self::db();
        $query = self::query()
            ->select(self::name('value'))
            ->from(self::name('#__layoutsync_state'))
            ->where(self::name('name') . ' = :name')
            ->bind(':name', $name);
        $raw = $db->setQuery($query)->loadResult();

        return is_string($raw) ? json_decode($raw, true) : null;
    }

    /** @return array<string, mixed> the states whose name starts with $prefix */
    public static function states(string $prefix): array
    {
        $db = self::db();
        $query = self::query()
            ->select([self::name('name'), self::name('value')])
            ->from(self::name('#__layoutsync_state'));
        $states = [];
        foreach (self::rows($query) as $row) {
            if (str_starts_with(Typed::string($row['name'] ?? ''), $prefix)) {
                $states[Typed::string($row['name'] ?? '')] = json_decode(Typed::string($row['value'] ?? ''), true);
            }
        }

        return $states;
    }

    public static function setState(string $name, mixed $value): void
    {
        $db = self::db();
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        // REPLACE keeps it one statement; name is the primary key.
        $db->setQuery(
            'REPLACE INTO ' . self::name('#__layoutsync_state') . ' (' . self::name('name') . ', ' . self::name('value') . ') VALUES (' . $db->quote($name) . ', ' . $db->quote($json) . ')',
        )->execute();
    }

    private static function styleParams(int $styleId): string
    {
        $db = self::db();
        $query = self::query()
            ->select(self::name('params'))
            ->from(self::name('#__template_styles'))
            ->where(self::name('id') . ' = :id')
            ->bind(':id', $styleId, ParameterType::INTEGER);

        return Typed::string($db->setQuery($query)->loadResult());
    }
}
