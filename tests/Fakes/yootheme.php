<?php

declare(strict_types=1);

// Minimal stand-ins for the YOOtheme classes the customizer listeners write to, for unit tests only (never shipped).
// Same method names as the parts the listeners use; what was set is kept, so a test can read it.

namespace YOOtheme\View;

if (!class_exists(MetadataObject::class)) {
    final class MetadataObject {}
}

namespace YOOtheme;

if (!class_exists(Config::class)) {
    class Config
    {
        /** @param array<string, mixed> $values */
        public function __construct(public array $values = []) {}

        public function get(string $key, mixed $default = null): mixed
        {
            return $this->values[$key] ?? $default;
        }

        public function set(string $key, mixed $value): static
        {
            $this->values[$key] = $value;

            return $this;
        }
    }
}

if (!class_exists(Metadata::class)) {
    class Metadata
    {
        /** @var array<string, mixed> */
        public array $values = [];

        /**
         * @param string|array<string, mixed> $value
         * @param array<string, mixed> $attributes
         */
        public function set(string $name, string|array $value, array $attributes = []): View\MetadataObject
        {
            $this->values[$name] = $value;

            return new View\MetadataObject();
        }
    }
}

if (!class_exists(Path::class)) {
    final class Path
    {
        public static function get(string $path, ?string $base = null): string
        {
            return basename($path);
        }
    }
}
