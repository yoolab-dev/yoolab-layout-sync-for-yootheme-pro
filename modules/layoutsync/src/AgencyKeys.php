<?php

declare(strict_types=1);

namespace LayoutSync;

use WhiteLabel\Platform as WhiteLabel;
use WhiteLabel\ProtectedKeyStore;
use YOOtheme\Storage;

use function YOOtheme\app;

/**
 * Theme settings Yoolab White Label keeps from the agency's clients. White Label resets them in the
 * customizer's save; a restore writes the stored config directly, so it has to ask first.
 */
final class AgencyKeys
{
    public static function protects(Event $event): bool
    {
        // Not registered: White Label is missing, inactive or not running, and protects nothing.
        if ($event->kind !== Kind::ConfigGroup || !app()->has(WhiteLabel::class)) {
            return false;
        }
        $whiteLabel = app(WhiteLabel::class);
        if (!$whiteLabel->settings()->hideTechnical || !$whiteLabel->isClient()) {
            return false;
        }
        $setting = Items::configKey($event->item);
        foreach (ProtectedKeyStore::load(app(Storage::class)) as $key) {
            // A restore replaces a whole top-level key, nested protected keys included.
            if (explode('.', $key, 2)[0] === $setting) {
                return true;
            }
        }

        return false;
    }
}
