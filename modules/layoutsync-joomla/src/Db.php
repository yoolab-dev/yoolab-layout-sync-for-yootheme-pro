<?php

declare(strict_types=1);

namespace LayoutSync\Joomla;

use LayoutSync\Typed;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Where YOOtheme keeps its data on Joomla, read and written the way YOOtheme does:
 * templates/library in `#__extensions.custom_data` (element `yootheme`, folder `system`),
 * theme config in `#__template_styles.params['config']`. Plus the plugin's small state table.
 */
final class Db
{
    public static function db(): DatabaseInterface
    {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }

    public static function storageRaw(): string
    {
        $db = self::db();
        $query = $db->createQuery()
            ->select($db->quoteName('custom_data'))
            ->from($db->quoteName('#__extensions'))
            ->where([$db->quoteName('element') . ' = ' . $db->quote('yootheme'), $db->quoteName('folder') . ' = ' . $db->quote('system')]);

        return Typed::string($db->setQuery($query)->loadResult());
    }

    public static function setStorageRaw(string $json): void
    {
        $db = self::db();
        $query = $db->createQuery()
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('custom_data') . ' = :data')
            ->where([$db->quoteName('element') . ' = ' . $db->quote('yootheme'), $db->quoteName('folder') . ' = ' . $db->quote('system')])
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
        $query = $db->createQuery()
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__template_styles'))
            ->where([$db->quoteName('template') . ' = ' . $db->quote('yootheme'), $db->quoteName('client_id') . ' = 0'])
            ->order([$db->quoteName('home') . ' DESC', $db->quoteName('id') . ' ASC'])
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
        $query = $db->createQuery()
            ->update($db->quoteName('#__template_styles'))
            ->set($db->quoteName('params') . ' = :params')
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':params', $json)
            ->bind(':id', $styleId, ParameterType::INTEGER);
        $db->setQuery($query)->execute();
    }

    public static function articleFulltext(int $id): ?string
    {
        $db = self::db();
        $query = $db->createQuery()
            ->select($db->quoteName('fulltext'))
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);
        $value = $db->setQuery($query)->loadResult();

        return is_string($value) ? $value : null;
    }

    public static function articleTitle(int $id): string
    {
        $db = self::db();
        $query = $db->createQuery()
            ->select($db->quoteName('title'))
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);

        return Typed::string($db->setQuery($query)->loadResult());
    }

    /** The article's author (0 = nobody), or null when there is no such article. */
    public static function articleAuthor(int $id): ?int
    {
        $db = self::db();
        $query = $db->createQuery()
            ->select($db->quoteName('created_by'))
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);

        $author = $db->setQuery($query)->loadResult();

        return $author === null ? null : Typed::int($author);
    }

    /** @return array<mixed> params of plg_system_layoutsync */
    public static function pluginParams(): array
    {
        $db = self::db();
        $query = $db->createQuery()
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__extensions'))
            ->where([$db->quoteName('element') . ' = ' . $db->quote('layoutsync'), $db->quoteName('folder') . ' = ' . $db->quote('system'), $db->quoteName('type') . ' = ' . $db->quote('plugin')]);
        $params = json_decode(Typed::string($db->setQuery($query)->loadResult()), true);

        return is_array($params) ? $params : [];
    }

    /** @param array<mixed> $params */
    public static function setPluginParams(array $params): void
    {
        $db = self::db();
        $json = json_encode($params, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $query = $db->createQuery()
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = :params')
            ->where([$db->quoteName('element') . ' = ' . $db->quote('layoutsync'), $db->quoteName('folder') . ' = ' . $db->quote('system'), $db->quoteName('type') . ' = ' . $db->quote('plugin')])
            ->bind(':params', $json);
        $db->setQuery($query)->execute();
    }

    public static function state(string $name): mixed
    {
        $db = self::db();
        $query = $db->createQuery()
            ->select($db->quoteName('value'))
            ->from($db->quoteName('#__layoutsync_state'))
            ->where($db->quoteName('name') . ' = :name')
            ->bind(':name', $name);
        $raw = $db->setQuery($query)->loadResult();

        return is_string($raw) ? json_decode($raw, true) : null;
    }

    /** @return array<string, mixed> the states whose name starts with $prefix */
    public static function states(string $prefix): array
    {
        $db = self::db();
        $query = $db->createQuery()
            ->select($db->quoteName(['name', 'value']))
            ->from($db->quoteName('#__layoutsync_state'));
        $states = [];
        foreach ($db->setQuery($query)->loadAssocList() as $row) {
            if (str_starts_with(Typed::string($row['name']), $prefix)) {
                $states[Typed::string($row['name'])] = json_decode(Typed::string($row['value']), true);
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
            'REPLACE INTO ' . $db->quoteName('#__layoutsync_state') . ' (' . $db->quoteName('name') . ', ' . $db->quoteName('value') . ') VALUES (' . $db->quote($name) . ', ' . $db->quote($json) . ')',
        )->execute();
    }

    private static function styleParams(int $styleId): string
    {
        $db = self::db();
        $query = $db->createQuery()
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__template_styles'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $styleId, ParameterType::INTEGER);

        return Typed::string($db->setQuery($query)->loadResult());
    }
}
