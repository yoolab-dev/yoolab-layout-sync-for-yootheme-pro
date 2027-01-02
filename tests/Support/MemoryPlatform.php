<?php

declare(strict_types=1);

namespace LayoutSync\Tests\Support;

use LayoutSync\Event;
use LayoutSync\Kind;
use LayoutSync\Platform;

/** A platform with configurable user and rights. */
final class MemoryPlatform implements Platform
{
    /** @param array<int, string> $names */
    public function __construct(
        public int $user = 1,
        public bool $view = true,
        public bool $restorePages = true,
        public bool $manage = true,
        /** Simulates a broken guard state table (database error). */
        public bool $brokenState = false,
        public array $names = [1 => 'Admin', 2 => 'Editor'],
        /** The theme settings as stored, and who stored them last. */
        public string $stored = '{}',
        /** @var array{tab: ?string, hash: string, author: int, time: int}|null */
        public ?array $last = null,
        /** Simulates a user table that cannot be read. */
        public bool $brokenNames = false,
    ) {}

    public function storedConfigRaw(): string
    {
        return $this->stored;
    }

    public function lastConfigWriter(): ?array
    {
        if ($this->brokenState) {
            throw new \RuntimeException('Table layoutsync_state does not exist');
        }

        return $this->last;
    }

    public function currentUser(): int
    {
        return $this->user;
    }

    public function userName(int $id): string
    {
        if ($this->brokenNames) {
            throw new \RuntimeException('Table users does not exist');
        }

        return $this->names[$id] ?? '';
    }

    public string $locale = 'en_GB';

    public function locale(): string
    {
        return $this->locale;
    }

    /** @var array<mixed> */
    public array $settings = [];

    public function loadSettings(): array
    {
        return $this->settings;
    }

    public function storeSettings(array $settings): void
    {
        $this->settings = $settings;
    }

    public function siteRoot(): string
    {
        return 'https://example.test/';
    }

    public function canView(): bool
    {
        return $this->view;
    }

    public function canRestore(Event $event): bool
    {
        return $this->view && ($event->kind !== Kind::Page || $this->restorePages);
    }

    public function canManage(): bool
    {
        return $this->manage;
    }
}
