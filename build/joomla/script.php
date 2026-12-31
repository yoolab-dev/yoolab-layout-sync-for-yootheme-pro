<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\QueryInterface;

defined('_JEXEC') or exit;

/**
 * Enables the plugin on a fresh install (as YOOtheme's own plugin does). On uninstall the history
 * tables are dropped only when the setting "Delete the history when the plugin is uninstalled" is
 * on: the history may be the only copy of a deleted template or library item.
 */
return new class () implements InstallerScriptInterface {
    private const TABLES = ['#__layoutsync_events', '#__layoutsync_blobs', '#__layoutsync_state'];

    public function install(InstallerAdapter $adapter): bool
    {
        $db = $this->db();
        $query = $this->query($db)
            ->update($this->name($db, '#__extensions'))
            ->set($this->name($db, 'enabled') . ' = 1')
            ->where($this->plugin($db));
        $db->setQuery($query)->execute();

        return true;
    }

    public function update(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function uninstall(InstallerAdapter $adapter): bool
    {
        $db = $this->db();
        $query = $this->query($db)
            ->select($this->name($db, 'params'))
            ->from($this->name($db, '#__extensions'))
            ->where($this->plugin($db));
        $params = json_decode(is_string($stored = $db->setQuery($query)->loadResult()) ? $stored : '', true);

        if (is_array($params) && filter_var($params['delete_on_uninstall'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            foreach (self::TABLES as $table) {
                $db->setQuery('DROP TABLE IF EXISTS ' . $this->name($db, $table))->execute();
            }
        }

        return true;
    }

    public function preflight(string $type, InstallerAdapter $adapter): bool
    {
        if ($type === 'uninstall') {
            return true;
        }

        $problems = [];
        // Joomla ignores a minimum PHP in the install manifest; this is the only guard. The plugin's
        // code targets PHP 8.4 and would break every request on older PHP with a parse error.
        if (PHP_VERSION_ID < 80400) {
            $problems[] = 'PHP 8.4 or newer (this site runs ' . PHP_VERSION . ')';
        }
        // The oldest supported branch and the current one, at the releases that fixed the critical
        // 2026 core advisories (CVE-2026-123214, CVE-2026-133347).
        $minimum = version_compare(JVERSION, '6.0', '>=') ? '6.2.2' : '5.4.12';
        if (version_compare(JVERSION, $minimum, '<')) {
            $problems[] = 'Joomla ' . $minimum . ' or newer (this site runs ' . JVERSION . ')';
        }
        // Joomla skips the SQL files of another database without a word, and the plugin would record nothing.
        // MariaDB answers "mysql" too, with either driver.
        $database = $this->db()->getServerType();
        if ($database !== 'mysql') {
            $problems[] = 'a MySQL or MariaDB database (this site uses ' . $database . ')';
        }
        if ($problems === []) {
            return true;
        }

        Factory::getApplication()->enqueueMessage(
            htmlspecialchars('Yoolab Layout Sync for YOOtheme Pro needs ' . implode(' and ', $problems) . '. Nothing was installed.', ENT_QUOTES, 'UTF-8'),
            'error',
        );

        return false;
    }

    public function postflight(string $type, InstallerAdapter $adapter): bool
    {
        return true;
    }

    // The plugin's own classes are not loaded while Joomla installs or removes it, so the three helpers stand here too.

    private function db(): DatabaseInterface
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        return $db instanceof DatabaseInterface ? $db : throw new \UnexpectedValueException('Joomla has no database');
    }

    /** Joomla 5.4's DatabaseInterface has no createQuery(), only its drivers have it; getQuery(true) exists on both lines. */
    private function query(DatabaseInterface $db): QueryInterface
    {
        return $db instanceof DatabaseDriver ? $db->createQuery() : $db->getQuery(true);
    }

    /** quoteName() declares "array|string" whatever it is given; one name gives one string. */
    private function name(DatabaseInterface $db, string $name): string
    {
        $quoted = $db->quoteName($name);

        return is_string($quoted) ? $quoted : throw new \UnexpectedValueException('quoteName() gave no string for ' . $name);
    }

    /** @return list<string> the conditions that name this plugin's row in #__extensions */
    private function plugin(DatabaseInterface $db): array
    {
        return [
            $this->name($db, 'element') . ' = ' . $db->quote('layoutsync'),
            $this->name($db, 'folder') . ' = ' . $db->quote('system'),
            $this->name($db, 'type') . ' = ' . $db->quote('plugin'),
        ];
    }
};
