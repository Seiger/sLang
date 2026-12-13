<?php

declare(strict_types=1);

namespace EvolutionCMS {
    if (!class_exists(ServiceProvider::class, false)) {
        abstract class ServiceProvider
        {
            public array $migrationPaths = [];
            public array $published = [];

            public function __construct(public object $app)
            {
            }

            protected function loadMigrationsFrom($paths): void
            {
                $this->migrationPaths = array_merge($this->migrationPaths, (array) $paths);
            }

            protected function publishes(array $paths, $groups = null): void
            {
                $this->published[(string) $groups] = $paths;
            }

            protected function mergeConfigFrom($path, $key): void
            {
            }
        }
    }
}

namespace Illuminate\Pagination {
    if (!class_exists(Paginator::class, false)) {
        class Paginator
        {
            public static function currentPathResolver(\Closure $resolver): void
            {
            }
        }
    }
}

namespace Livewire {
    if (!class_exists(Livewire::class, false)) {
        class Livewire
        {
            public static function component(string $name, string $class): void
            {
            }
        }
    }
}

namespace {
    if (!function_exists('config_path')) {
        function config_path(string $path = '', bool $custom = false): string
        {
            return '/core/' . ($custom ? 'custom/' : '') . 'config/' . $path;
        }
    }

    if (!function_exists('public_path')) {
        function public_path(string $path = ''): string
        {
            return '/public/' . $path;
        }
    }

    final class SlangProviderAppStub
    {
        public function __construct(private bool $console)
        {
        }

        public function runningInConsole(): bool
        {
            return $this->console;
        }

        public function scoped(string $abstract): void
        {
        }

        public function alias(string $abstract, string $alias): void
        {
        }
    }

    if (!class_exists('Event', false)) {
        class_alias(SlangProviderAppStub::class, 'Event');
    }

    require_once slang_path('src/sLangServiceProvider.php');

    slang_group('service-provider', function (): void {
        slang_test('console scripts without IN_MANAGER_MODE register migrations and publishable files', function (): void {
            slang_assert(!defined('IN_MANAGER_MODE'), 'This test needs IN_MANAGER_MODE to stay undefined, as in a console script that does not define it.');

            $provider = new \Seiger\sLang\sLangServiceProvider(new SlangProviderAppStub(true));
            $provider->boot();

            slang_assert(
                array_map('realpath', $provider->migrationPaths) === [realpath(slang_path('database/migrations'))],
                'Console boot must register the sLang migrations for `php artisan migrate`.'
            );
            $published = $provider->published['sLang'] ?? [];
            slang_assert(
                in_array('/core/custom/config/app/aliases/sLang.php', $published, true),
                'Console boot must publish the sLang facade alias for `php artisan vendor:publish`.'
            );
        });

        slang_test('frontend requests register neither migrations nor publishable files', function (): void {
            $provider = new \Seiger\sLang\sLangServiceProvider(new SlangProviderAppStub(false));
            $provider->boot();

            slang_assert($provider->migrationPaths === [], 'Frontend boot must not register migrations.');
            slang_assert($provider->published === [], 'Frontend boot must not register publishable files.');
        });
    });
}
