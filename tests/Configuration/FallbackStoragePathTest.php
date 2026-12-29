<?php

use Roots\Acorn\Tests\Test\TestCase;
use Symfony\Component\Process\Process;

use function Roots\Acorn\Tests\temp;

uses(TestCase::class);

beforeEach(function () {
    $this->base = temp('fallback_storage/' . uniqid()) . '/base';
    $this->content = dirname($this->base) . '/content';
    $this->storage = "{$this->content}/cache/acorn";

    mkdir($this->base);
    mkdir($this->content);

    $this->bootstrap = function (array $options = [], array $env = []) {
        $process = new Process(
            [
                PHP_BINARY,
                '-d',
                'display_errors=stderr',
                '-d',
                'error_log=',
                __DIR__ . '/__fixtures__/fallback_storage_path.php',
                $this->base,
                $this->content,
                ...array_map(fn ($key) => "{$key}=" . rawurlencode($options[$key]), array_keys($options)),
            ],
            env: $env
            + [
                'ACORN_STORAGE_PATH' => false,
                'ACORN_BOOTSTRAP_PATH' => false,
                'LARAVEL_STORAGE_PATH' => false,
                'APP_PACKAGES_CACHE' => false,
                'APP_SERVICES_CACHE' => false,
            ],
        );

        $result = json_decode($process->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        $this->errors = $process->getErrorOutput();

        return $result;
    };

    // A file in place of a directory can't be written to by any user, including root.
    $this->block = function (string $path) {
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0o755, true);
        }

        file_put_contents($path, '');
    };

    $this->expectStorageException = function (array $result) {
        expect($result['warnings'])
            ->toBe([])
            ->and($result['exception']['class'] ?? null)
            ->toBe(RuntimeException::class)
            ->and($result['exception']['message'])
            ->toContain(
                $this->storage,
                'ACORN_STORAGE_PATH',
                'framework/cache',
                'https://roots.io/acorn/docs/hosting/',
            );
    };
});

it('creates the fallback storage directories', function () {
    $result = ($this->bootstrap)();

    expect($result)
        ->toBe(['storage' => $this->storage, 'warnings' => [], 'exception' => null])
        ->and("{$this->storage}/framework/cache/data")
        ->toBeDirectory()
        ->and("{$this->storage}/framework/views")
        ->toBeDirectory()
        ->and("{$this->storage}/framework/sessions")
        ->toBeDirectory()
        ->and("{$this->storage}/logs")
        ->toBeDirectory()
        ->and("{$this->storage}/framework/cache/packages.php")
        ->toBeFile();
});

it('uses fallback storage directories that already exist', function () {
    ($this->bootstrap)();

    expect(($this->bootstrap)())->toBe(['storage' => $this->storage, 'warnings' => [], 'exception' => null]);
});

it('throws a single exception when the fallback storage directory cannot be created', function () {
    ($this->block)("{$this->content}/cache");

    ($this->expectStorageException)(($this->bootstrap)());
});

it('throws a single exception when only part of the fallback storage directory can be created', function () {
    ($this->block)("{$this->storage}/framework");

    ($this->expectStorageException)(($this->bootstrap)());
});

it('throws when a file is in place of the cache directory', function () {
    ($this->block)("{$this->storage}/framework/cache");

    ($this->expectStorageException)(($this->bootstrap)());
});

it('only logs directories that are not needed to boot when debugging', function (array $options, array $logged) {
    ($this->block)("{$this->storage}/logs");

    $result = ($this->bootstrap)($options);

    expect($result['exception'])
        ->toBeNull()
        ->and($result['warnings'])
        ->toBe([])
        ->and($this->errors)
        ->when($logged === [], fn ($errors) => $errors->toBe(''))
        ->unless($logged === [], fn ($errors) => $errors->toContain($this->storage, ...$logged));
})->with([
    'debugging' => [['debug' => '1'], ['[logs]', 'ACORN_STORAGE_PATH', 'framework/cache']],
    'not debugging' => [[], []],
]);

it('does not log an error when the directories can be created', function () {
    ($this->bootstrap)(['debug' => '1']);

    expect($this->errors)->toBe('');
});

it('does not blame the fallback storage directory for a manifest in a similarly named one', function () {
    $result = ($this->bootstrap)(env: [
        'APP_SERVICES_CACHE' => "{$this->storage}-other/services.php",
    ]);

    expect($result['exception']['message'] ?? '')->not->toContain('ACORN_STORAGE_PATH');
});

it('throws when existing fallback storage directories are read-only', function () {
    mkdir("{$this->storage}/framework/cache/data", 0o755, true);
    chmod("{$this->storage}/framework/cache", 0o555);
    clearstatcache();

    if (is_writable("{$this->storage}/framework/cache")) {
        $this->markTestSkipped('Directory permissions are not enforced for this user.');
    }

    try {
        ($this->expectStorageException)(($this->bootstrap)());
    } finally {
        chmod("{$this->storage}/framework/cache", 0o755);
    }
});

it('does not throw for read-only fallback storage that already contains the manifests', function () {
    ($this->bootstrap)();

    file_put_contents("{$this->storage}/framework/cache/services.php", '<?php return [];');
    chmod("{$this->storage}/framework/cache", 0o555);

    try {
        expect(($this->bootstrap)())->toBe(['storage' => $this->storage, 'warnings' => [], 'exception' => null]);
    } finally {
        chmod("{$this->storage}/framework/cache", 0o755);
    }
});

it('does not require writable fallback storage when the manifests are stored elsewhere', function () {
    ($this->block)("{$this->content}/cache");

    foreach (['packages', 'services'] as $manifest) {
        file_put_contents("{$this->base}/{$manifest}.php", '<?php return [];');
    }

    $result = ($this->bootstrap)(env: [
        'APP_PACKAGES_CACHE' => 'packages.php',
        'APP_SERVICES_CACHE' => 'services.php',
    ]);

    expect($result['exception'])->toBeNull()->and($result['warnings'])->toBe([]);
});

it('does not require writable fallback storage when another storage path is passed to withPaths', function () {
    ($this->block)("{$this->content}/cache");

    $storage = "{$this->base}/custom";

    expect(($this->bootstrap)(['storage' => $storage]))->toBe([
        'storage' => $storage,
        'warnings' => [],
        'exception' => null,
    ]);
});

it('does not use the fallback when ACORN_STORAGE_PATH is set', function (string $type) {
    ($this->block)("{$this->content}/cache");

    $storage = "{$this->base}/custom";

    mkdir("{$storage}/framework/cache", 0o755, true);

    // Relative, since a Windows drive letter isn't recognized as an absolute path in the environment variable.
    $result = $type === 'constant'
        ? ($this->bootstrap)(['constant' => $storage])
        : ($this->bootstrap)(env: ['ACORN_STORAGE_PATH' => 'custom']);

    expect(str_replace('\\', '/', $result['storage']))
        ->toBe(str_replace('\\', '/', $storage))
        ->and($result['warnings'])
        ->toBe([])
        ->and($result['exception'])
        ->toBeNull();
})->with(['constant', 'environment variable']);
