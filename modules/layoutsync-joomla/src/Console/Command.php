<?php

declare(strict_types=1);

namespace LayoutSync\Joomla\Console;

use LayoutSync\Typed;
use Joomla\Console\Command\AbstractCommand;
use LayoutSync\Joomla\JoomlaPlatform;
use LayoutSync\Kind;
use LayoutSync\Restorer;
use LayoutSync\Retention;
use LayoutSync\Store;
use LayoutSync\Texts;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function YOOtheme\app;

/**
 * `php cli/joomla.php layoutsync:<list|show|restore|label|prune>`. The console is trusted like a
 * shell: restores run without a Joomla user and are recorded with author 0 ("unknown user").
 */
final class Command extends AbstractCommand
{
    public const NAMES = ['list', 'show', 'restore', 'label', 'prune'];

    /** The answers; the help stays in English, like that of Joomla's own commands. */
    private Texts $texts;

    /** @param \Closure(): void $boot loads YOOtheme and the plugin modules (the console does not fire onAfterInitialise) */
    public function __construct(private readonly string $verb, private readonly \Closure $boot)
    {
        parent::__construct("layoutsync:{$verb}");
    }

    protected function configure(): void
    {
        [$description, $define] = match ($this->verb) {
            'list' => ['Lists recorded changes, newest first', fn() => $this
                ->addOption('kind', null, InputOption::VALUE_REQUIRED, 'config-group, template, library, storage or page')
                ->addOption('item', null, InputOption::VALUE_REQUIRED, 'item key (<style>:<group>, template/library id, article id)')
                ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'how many', '20')
                ->addOption('format', null, InputOption::VALUE_REQUIRED, 'table or csv', 'table')],
            'show' => ['Shows what restoring an event would change', fn() => $this
                ->addArgument('id', InputArgument::REQUIRED, 'event id')
                ->addOption('before', null, InputOption::VALUE_NONE, 'compare with the value before the event')],
            'restore' => ['Restores an item to its value after (or --before) an event', fn() => $this
                ->addArgument('id', InputArgument::REQUIRED, 'event id')
                ->addOption('before', null, InputOption::VALUE_NONE, 'restore the value before the event')],
            'label' => ['Names a version so it is never pruned (empty text removes it)', fn() => $this
                ->addArgument('id', InputArgument::REQUIRED, 'event id')
                ->addArgument('text', InputArgument::REQUIRED, 'name')],
            'prune' => ['Applies the retention policy now', fn() => $this],
            default => throw new \LogicException("unknown verb {$this->verb}"),
        };
        // Joomla's setDescription() returns void, so it cannot be chained.
        $this->setDescription($description);
        $define();
    }

    protected function doExecute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        ($this->boot)();
        $this->texts = new Texts(app(JoomlaPlatform::class)->locale());

        try {
            return match ($this->verb) {
                'list' => $this->list($input, $io),
                'show' => $this->show($input, $io),
                'restore' => $this->restore($input, $io),
                'label' => $this->label($input, $io),
                default => $this->prune($io),
            };
        } catch (\InvalidArgumentException|\DomainException $e) {
            $io->error($this->texts->get($e->getMessage()));

            return 1;
        }
    }

    private function list(InputInterface $input, SymfonyStyle $io): int
    {
        $kindOption = $input->getOption('kind');
        $kind = is_string($kindOption) ? (Kind::tryFrom($kindOption) ?? throw new \InvalidArgumentException($this->texts->get("unknown kind '%s'", $kindOption))) : null;
        $item = $input->getOption('item');
        $platform = app(JoomlaPlatform::class);
        $rows = array_map(fn($e) => [
            $e->id, gmdate('Y-m-d H:i:s', $e->createdAt), $e->kind->value, $e->item, $e->name, $e->action,
            $platform->userName($e->authorId) ?: ($e->authorId === 0 ? $this->texts->get('unknown user') : "#{$e->authorId}"), $e->label ?? '',
        ], app(Store::class)->query($kind, is_string($item) ? $item : null, Typed::int($input->getOption('limit'))));
        $head = ['id', 'when', 'kind', 'item', 'name', 'action', 'author', 'label'];

        if ($input->getOption('format') === 'csv') {
            $out = fopen('php://output', 'w');
            if ($out !== false) {
                foreach ([$head, ...$rows] as $row) {
                    fputcsv($out, $row, ',', '"', '');
                }
            }
        } else {
            $io->table($head, $rows);
        }

        return 0;
    }

    private function show(InputInterface $input, SymfonyStyle $io): int
    {
        $preview = app(Restorer::class)->preview(Typed::int($input->getArgument('id')), $input->getOption('before') ? 'before' : 'after');
        if ($preview['changes'] === []) {
            $io->success($this->texts->get('No difference: the live value already matches.'));

            return 0;
        }
        foreach ($preview['changes'] as $c) {
            $io->writeln("[{$c['op']}] {$c['label']}: {$c['before']} → {$c['after']}");
        }
        if ($preview['total'] > count($preview['changes'])) {
            $io->writeln($this->texts->get('… and %d more', $preview['total'] - count($preview['changes'])));
        }

        return 0;
    }

    private function restore(InputInterface $input, SymfonyStyle $io): int
    {
        $id = Typed::int($input->getArgument('id'));
        $event = app(Store::class)->get($id) ?? throw new \InvalidArgumentException($this->texts->get('event %s not found', $id));
        if ($event->kind === Kind::Page) {
            // YOOtheme renders the article's HTML with services that need a web application.
            throw new \InvalidArgumentException($this->texts->get('Article layouts cannot be restored from the console: YOOtheme Pro cannot render them here. Restore them from the Joomla administrator.'));
        }
        $restored = app(Restorer::class)->restore($id, 0, $input->getOption('before') ? 'before' : 'after');

        $restored === null
            ? $io->success($this->texts->get('Nothing to do: the live value already matches.'))
            : $io->success($this->texts->get("Restored %s '%s' (event %d; undo with: %s).", $event->kind->value, $event->name, (int) $restored->id, "layoutsync:restore {$restored->id} --before"));

        return 0;
    }

    private function label(InputInterface $input, SymfonyStyle $io): int
    {
        $id = Typed::int($input->getArgument('id'));
        $store = app(Store::class);
        $store->get($id) ?? throw new \InvalidArgumentException($this->texts->get('event %s not found', $id));
        $text = trim(Typed::string($input->getArgument('text')));
        $store->label($id, $text === '' ? null : $text);
        $io->success($this->texts->get('Labelled.'));

        return 0;
    }

    private function prune(SymfonyStyle $io): int
    {
        $io->success($this->texts->get('Pruned %d event(s).', Retention::run(app(Store::class), app(\LayoutSync\Platform::class), time())));

        return 0;
    }
}
