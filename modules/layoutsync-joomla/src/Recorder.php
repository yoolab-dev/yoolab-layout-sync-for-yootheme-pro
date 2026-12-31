<?php

declare(strict_types=1);

namespace LayoutSync\Joomla;

use LayoutSync\Typed;
use Joomla\CMS\Factory;
use Joomla\Event\DispatcherInterface;
use Joomla\Event\Priority;
use LayoutSync\Change;
use LayoutSync\History;
use LayoutSync\Items;
use LayoutSync\Json;
use LayoutSync\Log;
use LayoutSync\PageLayout;
use LayoutSync\SaveContext;
use YOOtheme\Storage;

use function YOOtheme\app;

/**
 * Joomla write paths → history. A failure here is logged and never blocks the save.
 *
 * - Templates/library: YOOtheme's Storage writes `custom_data` in an `onAfterRespond` listener
 *   (NORMAL) added when the service is created. No "before update" hook exists, so this adds an
 *   `onAfterRespond` listener at HIGH once the service exists: it runs first, while the database
 *   still holds the old value.
 * - Theme config: CustomizerController writes the filtered values straight to the database with
 *   no later hook, so the last `config.save` filter (-1000) records the final values.
 * - Articles: `onContentBeforeSave` reads the old layout from the database, `onContentAfterSave`
 *   records once the save succeeded.
 */
final class Recorder
{
    /** @var array<int, array<mixed>|null> article id => layout before the save */
    private array $articlesBefore = [];

    public function __construct(
        private readonly History $history,
        private readonly JoomlaPlatform $platform,
    ) {}

    public function watchStorage(): void
    {
        app()->extend(Storage::class, function (Storage $storage): void {
            // The dispatcher Joomla gave its application, taken from where Joomla keeps it: the application promises
            // getDispatcher() only through an interface that leaves with Joomla 7.
            $dispatcher = Factory::getContainer()->get(DispatcherInterface::class);
            $dispatcher instanceof DispatcherInterface || throw new \UnexpectedValueException('Joomla has no event dispatcher');
            $dispatcher->addListener(
                'onAfterRespond',
                fn() => $this->onStorageWrite($storage),
                Priority::HIGH,
            );
        });
    }

    public function onStorageWrite(Storage $storage): void
    {
        $this->safely('storage', fn() => $storage->isModified() ? $this->history->storage(
            Json::decodeArray(Db::storageRaw()) ?? [],
            Json::decodeArray(json_encode($storage, JSON_THROW_ON_ERROR)) ?? [],
            $this->platform->currentUser(),
        ) : []);
    }

    /**
     * @param array<mixed> $values
     * @return array<mixed>
     */
    public function onConfigSaved(array $values): array
    {
        $tab = SaveContext::tab();

        $this->safely('config', function () use ($values, $tab) {
            $style = JoomlaPlatform::styleId();
            $changes = array_map(
                static fn(Change $c) => new Change($c->kind, "{$style}:{$c->item}", $c->name, $c->before, $c->after),
                Items::config(JoomlaTarget::config($style), $values),
            );
            $this->history->record($changes, $this->platform->currentUser(), $tab);
        });
        $this->safely('last_writer', fn() => $this->platform->recordLastWriter(JoomlaPlatform::styleId(), $tab, $values));

        return $values;
    }

    public function beforeArticle(object $article, bool $isNew): void
    {
        $id = Typed::int($article->id ?? 0);
        if ($id > 0 && !$isNew) {
            $this->articlesBefore[$id] = PageLayout::extract(Typed::string(Db::articleFulltext($id)));
        }
    }

    public function afterArticle(object $article, bool $isNew): void
    {
        $id = Typed::int($article->id ?? 0);
        if ($id <= 0) {
            return;
        }
        $before = $isNew ? null : ($this->articlesBefore[$id] ?? null);
        unset($this->articlesBefore[$id]);

        $this->safely('page', fn() => $this->history->record(
            Items::page(Typed::string($id), Typed::string($article->title ?? ''), $before, PageLayout::extract(Typed::string($article->fulltext ?? ''))),
            $this->platform->currentUser(),
        ), ['article' => $id]);
    }

    /** @param array<string, scalar> $context */
    private function safely(string $what, callable $record, array $context = []): void
    {
        try {
            $record();
        } catch (\Throwable $e) {
            Log::write('ERROR', 'record_failed', ['what' => $what, 'error' => $e->getMessage()] + $context);
        }
    }
}
