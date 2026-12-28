<?php

declare(strict_types=1);

// Stand-ins for Yoolab White Label 0.5's classes and YOOtheme's container, for unit tests only.

namespace WhiteLabel {
    if (!interface_exists(Platform::class)) {
        interface Platform
        {
            public function settings(): object;

            public function isClient(): bool;
        }

        final class ProtectedKeyStore
        {
            /** @return list<string> */
            public static function load(\YOOtheme\Storage $storage): array
            {
                return ['webp', 'custom.nested', 'yootheme_apikey'];
            }
        }
    }
}

namespace YOOtheme {
    if (!class_exists(Storage::class)) {
        class Storage {}
    }

    if (!function_exists('YOOtheme\\app')) {
        final class FakeContainer
        {
            /** @var array<string, object> */
            public static array $services = [];

            public function has(string $id): bool
            {
                return isset(self::$services[$id]);
            }
        }

        function app(?string $id = null): object
        {
            return $id === null ? new FakeContainer() : (FakeContainer::$services[$id] ?? throw new \RuntimeException("no service {$id}"));
        }
    }
}
