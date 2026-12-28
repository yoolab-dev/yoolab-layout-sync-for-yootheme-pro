<?php

declare(strict_types=1);

// The few Joomla calls JoomlaPlatform::canRestore() makes, for unit tests only.

namespace Joomla\Database {
    if (!interface_exists(DatabaseInterface::class)) {
        interface DatabaseInterface {}

        final class ParameterType
        {
            public const INTEGER = 'int';
        }
    }
}

namespace Joomla\CMS {
    if (!class_exists(Factory::class)) {
        final class Factory
        {
            /** Every right the user has: "action asset" or "action". */
            public static array $rights = [];

            /** Article id => author, for the articles that exist. */
            public static array $articles = [];

            public static function getApplication(): object
            {
                return new class {
                    public function getIdentity(): object
                    {
                        return new class {
                            public int $id = 7;

                            // Joomla falls back to the component's rules when the article has no asset (deleted).
                            public function authorise(string $action, ?string $asset = null): bool
                            {
                                $asset = preg_match('/^com_content\.article\.(\d+)$/', (string) $asset, $m) && !isset(Factory::$articles[(int) $m[1]]) ? 'com_content' : $asset;

                                return in_array(trim("{$action} {$asset}"), Factory::$rights, true);
                            }
                        };
                    }
                };
            }

            public static function getContainer(): object
            {
                return new class {
                    public function get(string $id): object
                    {
                        return new class implements \Joomla\Database\DatabaseInterface {
                            private int $id = 0;

                            public function getQuery(bool $new): static
                            {
                                return $this;
                            }

                            public function bind(string $key, int $id, string $type): static
                            {
                                $this->id = $id;

                                return $this;
                            }

                            public function loadResult(): ?string
                            {
                                return isset(Factory::$articles[$this->id]) ? (string) Factory::$articles[$this->id] : null;
                            }

                            public function quoteName(string $name): string
                            {
                                return $name;
                            }

                            public function __call(string $method, array $args): static
                            {
                                return $this;
                            }
                        };
                    }
                };
            }
        }
    }
}
