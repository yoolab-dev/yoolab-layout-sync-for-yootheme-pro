<?php

declare(strict_types=1);

// The few Joomla calls JoomlaPlatform::canRestore(), the privacy tools and the install script make, for unit tests only.

namespace Joomla\Database {
    if (!interface_exists(DatabaseInterface::class)) {
        interface DatabaseInterface {}

        final class ParameterType
        {
            public const INTEGER = 'int';
        }
    }
}

namespace Joomla\CMS\Installer {
    if (!interface_exists(InstallerScriptInterface::class)) {
        interface InstallerScriptInterface {}

        class InstallerAdapter {}
    }
}

namespace Joomla\Component\Privacy\Administrator\Export {
    if (!class_exists(Domain::class)) {
        class Domain
        {
            public $name;
            public $description;
            public array $items = [];

            public function addItem(Item $item): void
            {
                $this->items[] = $item;
            }
        }

        class Item
        {
            public $id;
            public array $fields = [];

            public function addField(Field $field): void
            {
                $this->fields[$field->name] = $field->value;
            }
        }

        class Field
        {
            public $name;
            public $value;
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

            /** What the database object answers for its server type. */
            public static string $server = 'mysql';

            /** The table #__layoutsync_state: name => JSON. */
            public static array $states = [];

            public static array $messages = [];

            public static function getApplication(): object
            {
                return new class {
                    public function enqueueMessage(string $message, string $type): void
                    {
                        Factory::$messages[] = "{$type}: {$message}";
                    }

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

                            public function getServerType(): string
                            {
                                return Factory::$server;
                            }

                            public function createQuery(): static
                            {
                                return $this;
                            }

                            public function setQuery(string|object $query): static
                            {
                                if (is_string($query) && preg_match("/^REPLACE INTO #__layoutsync_state .* VALUES \\('(.*?)', '(.*)'\\)$/", $query, $m) === 1) {
                                    Factory::$states[$m[1]] = $m[2];
                                }

                                return $this;
                            }

                            public function loadAssocList(): array
                            {
                                return array_map(static fn(string $name, string $value) => ['name' => $name, 'value' => $value], array_keys(Factory::$states), Factory::$states);
                            }

                            public function quote(string $text): string
                            {
                                return "'{$text}'";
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

                            public function quoteName(string|array $name): string|array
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
