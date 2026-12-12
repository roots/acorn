<?php

use Illuminate\Filesystem\Filesystem;
use Roots\Acorn\Console\Commands\ComposerMakeCommand;

function replaceComposerViews($views): string
{
    $command = new ComposerMakeCommand(new Filesystem());
    $method = new ReflectionMethod($command, 'replaceViews');
    $method->setAccessible(true);

    return $method->invoke($command, 'protected static $views = [DummyViews];', $views);
}

it('accepts values for the --views option', function () {
    $command = new ComposerMakeCommand(new Filesystem());
    $option = $command->getDefinition()->getOption('views');

    expect($option->acceptValue())->toBeTrue()
        ->and($option->isArray())->toBeTrue();
});

it('generates the views passed to --views', function () {
    expect(replaceComposerViews(['index', 'partials.header']))
        ->toContain("'index',")
        ->toContain("'partials.header'");
});

it('accepts space and comma separated --views values', function () {
    expect(replaceComposerViews(['index partials.header,partials.footer']))
        ->toContain("'index',")
        ->toContain("'partials.header',")
        ->toContain("'partials.footer'");
});

it('leaves a placeholder when no views are given', function () {
    expect(replaceComposerViews([]))->toContain('[//];')
        ->and(replaceComposerViews(null))->toContain('[//];');
});
