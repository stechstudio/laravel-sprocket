<?php

namespace STS\Sprocket;

use Illuminate\Support\Facades\Event;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use STS\Sprocket\Commands\PollCommand;
use STS\Sprocket\Engine\Dispatcher;
use STS\Sprocket\Engine\Runner;
use STS\Sprocket\Models\Workflow;

class SprocketServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('sprocket')
            ->hasConfigFile()
            ->hasCommand(PollCommand::class)
            ->hasMigration('2026_04_14_000001_create_sprocket_tables');
    }

    public function registeringPackage(): void
    {
        $this->app->singleton(SprocketManager::class);
        $this->app->singleton(Runner::class);
        $this->app->singleton(Dispatcher::class);
    }

    public function bootingPackage(): void
    {
        $this->registerEventListeners();
    }

    protected function registerEventListeners(): void
    {
        Event::listen('*', function (string $eventName, array $data) {
            if (!$this->shouldHandle($eventName)) {
                return;
            }

            $event = $data[0] ?? null;

            if (!is_object($event)) {
                return;
            }

            app(Dispatcher::class)->handleEvent($eventName, $event);
        });
    }

    protected function shouldHandle(string $eventName): bool
    {
        if (str_starts_with($eventName, 'Illuminate\\')) {
            return false;
        }

        if (str_starts_with($eventName, 'eloquent.')) {
            return false;
        }

        return Workflow::where('event', $eventName)->active()->exists()
            || \STS\Sprocket\Models\WorkflowStepRun::where('wait_event', $eventName)
                ->where('status', 'suspended')
                ->exists();
    }
}
