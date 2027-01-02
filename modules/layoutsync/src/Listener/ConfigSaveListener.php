<?php

declare(strict_types=1);

namespace LayoutSync\Listener;

use LayoutSync\ConflictGuard;
use LayoutSync\Guard;
use LayoutSync\Log;
use LayoutSync\Platform;
use LayoutSync\SaveContext;
use LayoutSync\Settings;
use LayoutSync\Texts;
use YOOtheme\Http\Exception;

/**
 * `config.save` filter at +100, the first one: refuse a stale tab with HTTP 409 before anything
 * is written, and strip the token so it is never stored. The customizer shows the message as
 * "Saving failed: …".
 */
final class ConfigSaveListener
{
    public function __construct(private readonly Platform $platform) {}

    /**
     * @param array<mixed> $values
     * @return array<mixed>
     */
    public function handle(array $values): array
    {
        $token = $values[ConflictGuard::TOKEN_KEY] ?? null;
        unset($values[ConflictGuard::TOKEN_KEY]);

        // The guard must never be the reason a save fails: if its own data cannot be read (a
        // missing table, a database error), the save goes through and the log says so.
        $refusal = Guard::run('save guard', fn(): ?string => $this->refusal($token));
        if ($refusal !== null) {
            throw new Exception(409, $refusal);
        }

        return $values;
    }

    /** Why this save must not go through, or null. */
    private function refusal(mixed $token): ?string
    {
        SaveContext::setTab(ConflictGuard::tab($token));

        // Turned off in the settings (single-editor sites that dislike reloads): never refuse.
        if (!Settings::load($this->platform)->guard) {
            return null;
        }
        $last = $this->platform->lastConfigWriter();
        if (ConflictGuard::accepts($token, ConflictGuard::hash($this->platform->storedConfigRaw()), $last)) {
            return null;
        }
        Log::write('WARN', 'stale_save_refused', ['tab' => SaveContext::tab(), 'last_author' => $last['author'] ?? null]);

        return $this->message($last);
    }

    /** @param array{tab: ?string, hash: string, author: int, time: int}|null $last */
    private function message(?array $last): string
    {
        // A name that cannot be read must not let a stale tab through.
        $who = $last !== null ? Guard::run('user name', fn(): string => $this->platform->userName($last['author']), '') : '';
        $texts = new Texts(Guard::run('language', $this->platform->locale(...), ''));

        return $last !== null && $who !== ''
            ? $texts->get('%s saved the theme settings at %s, after this tab was opened (or a version was restored). Reload the customizer to get those changes, then save again. Your unsaved changes stay in this tab until you leave it.', $who, gmdate('H:i', $last['time']) . ' UTC')
            : $texts->get('The theme settings were saved elsewhere, after this tab was opened (or a version was restored). Reload the customizer to get those changes, then save again. Your unsaved changes stay in this tab until you leave it.');
    }
}
