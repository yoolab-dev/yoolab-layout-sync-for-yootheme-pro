<?php

declare(strict_types=1);

// The few Joomla calls JoomlaPlatform::canRestore(), the privacy tools and the install script make, for unit tests only.

namespace Joomla\Database {
    if (!interface_exists(DatabaseInterface::class)) {
        interface DatabaseInterface {}

        interface QueryInterface {}

        final class ParameterType
        {
            public const INTEGER = 'int';
        }
    }
}

namespace Joomla\CMS\Language {
    if (!class_exists(Text::class)) {
        class Text
        {
            /** Joomla gives the key back when no language file has it. */
            public static function _(string $key): string
            {
                return \Joomla\CMS\Factory::$texts[$key] ?? $key;
            }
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

namespace Joomla\CMS\User {
    if (!interface_exists(UserFactoryInterface::class)) {
        interface UserFactoryInterface {}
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

            /** What the container hands out instead of its own answer: class name => anything. */
            public static array $services = [];

            /** User id => [name, username], for the accounts that exist. */
            public static array $users = [];

            /** What the database answers to a query that reads this plugin's settings, or null for its usual answer. */
            public static ?string $params = null;

            /** Every call on the database or on a query, in order: "method argument, argument". */
            public static array $calls = [];

            public static ?object $database = null;

            /** What Joomla's language files hold: key => text. */
            public static array $texts = [];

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
                    public function get(string $id): mixed
                    {
                        if (array_key_exists($id, Factory::$services)) {
                            return Factory::$services[$id];
                        }
                        if ($id === \Joomla\CMS\User\UserFactoryInterface::class) {
                            return new class implements \Joomla\CMS\User\UserFactoryInterface {
                                public function loadUserById(int $id): object
                                {
                                    return (object) ['name' => Factory::$users[$id][0] ?? '', 'username' => Factory::$users[$id][1] ?? ''];
                                }
                            };
                        }

                        // One object stands for the database and for the query it is building, in every call.
                        return Factory::$database ??= new class implements \Joomla\Database\DatabaseInterface, \Joomla\Database\QueryInterface {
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
                                Factory::$calls[] = 'setQuery ' . (is_string($query) ? $query : 'the query');
                                if (is_string($query) && preg_match("/^REPLACE INTO #__layoutsync_state .* VALUES \\('(.*?)', '(.*)'\\)$/", $query, $m) === 1) {
                                    Factory::$states[$m[1]] = $m[2];
                                }

                                return $this;
                            }

                            public function loadAssocList(): mixed
                            {
                                if (array_key_exists('loadAssocList', Factory::$services)) {
                                    return Factory::$services['loadAssocList'];
                                }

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
                                return Factory::$params ?? (isset(Factory::$articles[$this->id]) ? (string) Factory::$articles[$this->id] : null);
                            }

                            public function quoteName(string|array $name): string|array
                            {
                                return Factory::$services['quoteName'] ?? $name;
                            }

                            public function __call(string $method, array $args): static
                            {
                                Factory::$calls[] = trim($method . ' ' . implode(', ', array_map(static fn(mixed $arg): string => is_array($arg) ? implode(' AND ', $arg) : (is_scalar($arg) ? (string) $arg : get_debug_type($arg)), $args)));

                                return $this;
                            }
                        };
                    }
                };
            }
        }
    }
}
