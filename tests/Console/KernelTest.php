<?php

use Illuminate\Console\Scheduling\SchedulePauseCommand;
use Illuminate\Console\Scheduling\ScheduleResumeCommand;
use Illuminate\Console\Signals;
use Illuminate\Database\Console\Factories\FactoryMakeCommand;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Console\EventCacheCommand;
use Illuminate\Foundation\Console\EventClearCommand;
use Illuminate\Foundation\Console\PolicyMakeCommand;
use Illuminate\Foundation\Console\RequestMakeCommand;
use Illuminate\Foundation\Console\TestMakeCommand;
use Roots\Acorn\Application;
use Roots\Acorn\Console\Kernel;
use Roots\Acorn\Tests\Test\TestCase;

uses(TestCase::class);

beforeEach(function () {
    Signals::resolveAvailabilityUsing(null);

    $this->app = new Application();

    $this->signalsEnabled = function (): bool {
        $ran = false;

        Signals::whenAvailable(function () use (&$ran) {
            $ran = true;
        });

        return $ran;
    };
});

afterEach(function () {
    Signals::resolveAvailabilityUsing(null);
});

it('enables signals in the console when pcntl is available', function () {
    $this->app['env'] = 'production';

    new Kernel($this->app, new Dispatcher($this->app));

    expect(($this->signalsEnabled)())->toBe(extension_loaded('pcntl'));
});

it('disables signals when running unit tests', function () {
    $this->app['env'] = 'testing';

    new Kernel($this->app, new Dispatcher($this->app));

    expect(($this->signalsEnabled)())->toBeFalse();
});

it('registers schedule:pause and schedule:resume', function () {
    $this->app->instance('files', new Filesystem());

    $kernel = new Kernel($this->app, new Dispatcher($this->app));

    expect($kernel->findCommand('schedule:pause'))
        ->toBeInstanceOf(SchedulePauseCommand::class)
        ->and($kernel->findCommand('schedule:resume'))
        ->toBeInstanceOf(ScheduleResumeCommand::class)
        ->and($kernel->findCommand('schedule:continue'))
        ->toBeInstanceOf(ScheduleResumeCommand::class);
});

it('registers event:cache and event:clear', function () {
    $this->app->instance('files', new Filesystem());

    $kernel = new Kernel($this->app, new Dispatcher($this->app));

    expect($kernel->findCommand('event:cache'))
        ->toBeInstanceOf(EventCacheCommand::class)
        ->and($kernel->findCommand('event:clear'))
        ->toBeInstanceOf(EventClearCommand::class);
});

it('registers the commands that make:model and make:controller call', function () {
    $this->app->instance('files', new Filesystem());

    $kernel = new Kernel($this->app, new Dispatcher($this->app));

    expect($kernel->findCommand('make:factory'))
        ->toBeInstanceOf(FactoryMakeCommand::class)
        ->and($kernel->findCommand('make:policy'))
        ->toBeInstanceOf(PolicyMakeCommand::class)
        ->and($kernel->findCommand('make:request'))
        ->toBeInstanceOf(RequestMakeCommand::class)
        ->and($kernel->findCommand('make:test'))
        ->toBeInstanceOf(TestMakeCommand::class);
});
