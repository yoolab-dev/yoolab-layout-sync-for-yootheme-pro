<?php

declare(strict_types=1);

namespace LayoutSync\Wordpress;

use LayoutSync\Guard;
use LayoutSync\Log;
use LayoutSync\Platform;
use LayoutSync\Retention;
use LayoutSync\Store;

/** Tables on `init`, daily retention through WP-Cron. */
final class Maintenance
{
    public const CRON = 'layoutsync_prune';

    public function __construct(
        private readonly Store $store,
        private readonly Platform $platform,
    ) {}

    public function init(): void
    {
        Guard::run('tables', Schema::ensure(...));
        Guard::run('schedule', static fn() => wp_next_scheduled(self::CRON) || wp_schedule_event(time() + 3600, 'daily', self::CRON));
    }

    public function prune(): void
    {
        Guard::run('prune', function (): void {
            $deleted = Retention::run($this->store, $this->platform, time());
            Log::write('INFO', 'pruned', ['events' => $deleted]);
        });
    }
}
