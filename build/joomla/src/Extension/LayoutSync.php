<?php

declare(strict_types=1);

namespace Joomla\Plugin\System\LayoutSync\Extension;

defined('_JEXEC') or exit;

use Joomla\Application\ApplicationEvents;
use Joomla\Application\Event\ApplicationEvent;
use Joomla\CMS\Application\ConsoleApplication;
use Joomla\CMS\Event\Privacy\ExportRequestEvent;
use Joomla\CMS\Event\Privacy\RemoveDataEvent;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Event\AbstractEvent;
use Joomla\Event\EventInterface;
use Joomla\Event\Priority;
use Joomla\Event\SubscriberInterface;
use LayoutSync\Guard;
use LayoutSync\Joomla\Console\Command;
use LayoutSync\Joomla\JoomlaStore;
use LayoutSync\Joomla\Maintenance;
use LayoutSync\Joomla\Privacy;
use LayoutSync\Joomla\Recorder;
use YOOtheme\Application;

use function YOOtheme\app;

// Based on the YOOtheme Starter Plugin entry file (MIT, see NOTICE).
final class LayoutSync extends CMSPlugin implements SubscriberInterface
{
    private static bool $booted = false;

    /** @return array<string, string|array{0: string, 1: int}> */
    public static function getSubscribedEvents(): array
    {
        return [
            // YOOtheme boots at onAfterInitialise with Priority::HIGH; run right after it.
            'onAfterInitialise' => ['onAfterInitialise', Priority::NORMAL],
            'onContentBeforeSave' => 'onContentBeforeSave',
            'onContentAfterSave' => 'onContentAfterSave',
            ApplicationEvents::BEFORE_EXECUTE => 'registerCommands',
            // After the response is sent, so the daily retention never slows a page down.
            'onAfterRespond' => ['onAfterRespond', Priority::MIN],
            // The privacy component loads only the "privacy" plugins for these, but asks every loaded one.
            'onPrivacyExportRequest' => 'onPrivacyExportRequest',
            'onPrivacyRemoveData' => 'onPrivacyRemoveData',
        ];
    }

    public function onAfterInitialise(): void
    {
        Guard::run('boot', self::boot(...));
    }

    public function onAfterRespond(): void
    {
        if (self::$booted) {
            Guard::run('prune', static fn() => app(Maintenance::class)->maybePrune(time()));
        }
    }

    public function onContentBeforeSave(EventInterface $event): void
    {
        $this->article($event, 'beforeArticle');
    }

    public function onContentAfterSave(EventInterface $event): void
    {
        $this->article($event, 'afterArticle');
    }

    /**
     * No account with that e-mail address: nothing here is about that person. Not guarded, like the removal below: whoever
     * answers the request must see that it failed.
     */
    public function onPrivacyExportRequest(ExportRequestEvent $event): void
    {
        $user = (int) $event->getUser()?->id;
        if ($user > 0) {
            $event->addResult([(new Privacy(new JoomlaStore()))->export($user)]);
        }
    }

    public function onPrivacyRemoveData(RemoveDataEvent $event): void
    {
        $user = (int) $event->getUser()?->id;
        if ($user > 0) {
            (new Privacy(new JoomlaStore()))->erase($user);
        }
    }

    public function registerCommands(ApplicationEvent $event): void
    {
        $app = $event->getApplication();
        if (!$app instanceof ConsoleApplication) {
            return;
        }
        foreach (Command::NAMES as $verb) {
            $app->addCommand(new Command($verb, static function (): void {
                if (!class_exists(Application::class, false)) {
                    self::bootYoothemeForConsole();
                }
                if (!self::boot()) {
                    throw new \RuntimeException('Layout Sync: YOOtheme Pro is not installed.');
                }
            }));
        }
    }

    /**
     * The console does not fire onAfterInitialise, and YOOtheme's template_bootstrap.php only boots
     * for the site client. Do its two steps here. The package list mirrors YOOtheme Pro 5.0's
     * template_bootstrap.php; re-check it when YOOtheme changes that file.
     */
    private static function bootYoothemeForConsole(): void
    {
        foreach (glob(JPATH_ROOT . '/templates/*/template_bootstrap.php') ?: [] as $file) {
            $dir = dirname($file);
            if (!is_file("{$dir}/bootstrap.php")) {
                continue;
            }
            $app = require "{$dir}/bootstrap.php";
            if ($app instanceof Application) {
                $app->load("{$dir}/{packages/{platform-joomla,theme{,-consent,-highlight,-settings},"
                    . 'builder{,-source*,-templates,-newsletter},styler,theme-joomla*,builder-joomla*}/bootstrap.php,config.php}');

                return;
            }
        }
    }

    /** Loads the plugin modules once YOOtheme is available. */
    private static function boot(): bool
    {
        if (self::$booted) {
            return true;
        }

        // YOOtheme Pro is not installed or not booted in this application: stay inert.
        if (!class_exists(Application::class, false)) {
            return false;
        }

        Application::getInstance()->load(dirname(__DIR__, 2) . '/modules/*/bootstrap.php');
        app(Recorder::class)->watchStorage();

        return self::$booted = true;
    }

    private function article(EventInterface $event, string $method): void
    {
        $args = $event instanceof AbstractEvent ? $event->getArguments() : [];
        $item = $args['subject'] ?? $args['item'] ?? $args[1] ?? null;
        if (!self::$booted || ($args['context'] ?? $args[0] ?? '') !== 'com_content.article' || !is_object($item)) {
            return;
        }

        $new = (bool) ($args['isNew'] ?? $args[2] ?? false);
        Guard::run('article', static fn() => $method === 'beforeArticle' ? app(Recorder::class)->beforeArticle($item, $new) : app(Recorder::class)->afterArticle($item, $new));
    }
}
