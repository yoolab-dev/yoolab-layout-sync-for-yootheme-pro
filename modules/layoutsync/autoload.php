<?php

declare(strict_types=1);

// The packages have no third-party code, so this replaces Composer's vendor/ folder.
spl_autoload_register(static function (string $class): void {
    foreach (['LayoutSync\\Wordpress\\' => 'layoutsync-wordpress', 'LayoutSync\\Joomla\\' => 'layoutsync-joomla', 'LayoutSync\\' => 'layoutsync'] as $prefix => $module) {
        if (str_starts_with($class, $prefix)) {
            $file = dirname(__DIR__) . "/{$module}/src/" . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }

            return;
        }
    }
});

// All of it or nothing: an update that stopped halfway leaves files out or cuts them short, and a missing part must not be
// found out in the middle of a save. The entry files catch this and leave the site to YOOtheme.
(static function (): void {
    $joomla = defined('_JEXEC');
    $classes = [
        'LayoutSync\\' => ['AgencyKeys', 'Change', 'ConflictGuard', 'Diff', 'Event', 'Guard', 'History', 'Http\\HistoryController', 'Items', 'Json', 'Kind',
            'Listener\\ClipboardListener', 'Listener\\ConfigSaveListener', 'Listener\\CustomizerListener', 'Listener\\PanelListener', 'Log', 'PageLayout',
            'Platform', 'Restorer', 'Retention', 'SaveContext', 'Settings', 'Store', 'Target', 'Texts', 'Translations', 'Typed', 'WipeGuard'],
        ...($joomla
            ? ['LayoutSync\\Joomla\\' => ['Console\\Command', 'Db', 'JoomlaPlatform', 'JoomlaStore', 'JoomlaTarget', 'Maintenance', 'Privacy', 'Recorder']]
            : ['LayoutSync\\Wordpress\\' => ['Cli', 'Maintenance', 'Privacy', 'Recorder', 'Schema', 'WordpressPlatform', 'WordpressTarget', 'WpdbStore']]),
    ];
    foreach ($classes as $namespace => $names) {
        foreach ($names as $name) {
            class_exists($namespace . $name) || interface_exists($namespace . $name) || throw new RuntimeException("Missing file: {$name}.php");
        }
    }
    foreach (['layoutsync', $joomla ? 'layoutsync-joomla' : 'layoutsync-wordpress'] as $module) {
        $file = dirname(__DIR__) . "/{$module}/bootstrap.php";
        // Requiring a missing file ends the request; no catch would see it.
        is_file($file) && is_array(require $file) || throw new RuntimeException("Missing file: {$module}/bootstrap.php");
    }
})();
