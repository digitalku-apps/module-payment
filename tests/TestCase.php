<?php

declare(strict_types=1);

namespace Digitalku\Modules\Payment\Tests;

use BladeUI\Icons\BladeIconsServiceProvider;
use Digitalku\Core\CoreServiceProvider;
use Livewire\LivewireServiceProvider;
use MallardDuck\LucideIcons\BladeLucideIconsServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Spatie\Permission\PermissionServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        $cache = base_path('bootstrap/cache/dk-modules.php');
        if (is_file($cache)) {
            unlink($cache);
        }
        parent::tearDown();
    }

    protected function getPackageProviders($app): array
    {
        return [
            PermissionServiceProvider::class,
            LivewireServiceProvider::class,
            BladeIconsServiceProvider::class,
            BladeLucideIconsServiceProvider::class,
            CoreServiceProvider::class,
        ];
    }

    protected function resolveApplicationConfiguration($app): void
    {
        parent::resolveApplicationConfiguration($app);

        $app['config']->set('dk.modules.paths', [dirname(__DIR__)]);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        $app['config']->set('auth.providers.users.model', Fixtures\User::class);
        $app->afterResolving('migrator', fn ($migrator) => $migrator->path(__DIR__.'/Fixtures/database/migrations'));
    }
}
