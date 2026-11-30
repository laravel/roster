<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Laravel\Roster\Ecosystems\Ecosystem;
use Laravel\Roster\Enums\PackageSource;
use Laravel\Roster\Scanners\ComposerLock;

it('parses installed packages with raw names', function (): void {
    $packages = (new ComposerLock(__DIR__.'/../../fixtures/fog/'))->scan();

    $laravel = $packages->first(fn ($p): bool => $p->name() === 'laravel/framework');
    expect($laravel)->not->toBeNull();
    expect($laravel->version())->toEqual('11.44.2');
    expect($laravel->isDev())->toBeFalse();
    expect($laravel->isDirect())->toBeTrue();
    expect($laravel->constraint())->toEqual('^11.0');
    expect($laravel->source())->toBe(PackageSource::Composer);
    expect($laravel->path())->toEndWith('vendor'.DIRECTORY_SEPARATOR.'laravel'.DIRECTORY_SEPARATOR.'framework');

    $pest = $packages->first(fn ($p): bool => $p->name() === 'pestphp/pest');
    expect($pest)->not->toBeNull();
    expect($pest->version())->toEqual('3.8.1');
    expect($pest->isDev())->toBeTrue();
});

it('strips composer version prefixes', function (): void {
    $base = tempBase();

    file_put_contents($base.'composer.lock', json_encode([
        'packages' => [
            ['name' => 'inertiajs/inertia-laravel', 'version' => 'v2.0.5'],
        ],
        'packages-dev' => [],
    ]));

    $packages = (new ComposerLock($base))->scan();

    $inertia = $packages->first(fn ($p): bool => $p->name() === 'inertiajs/inertia-laravel');
    expect($inertia)->not->toBeNull();
    expect($inertia->version())->toEqual('2.0.5');

    cleanup($base);
});

it('preserves branch versions and resolves declared branch aliases', function (): void {
    $base = tempBase();

    file_put_contents($base.'composer.lock', json_encode([
        'packages' => [
            ['name' => 'laravel/wayfinder', 'version' => 'dev-next'],
            ['name' => 'livewire/livewire', 'version' => 'dev-main', 'extra' => ['branch-alias' => ['dev-main' => '3.x-dev']]],
            ['name' => 'pestphp/pest', 'version' => 'dev-next', 'extra' => ['branch-alias' => ['dev-main' => '4.x-dev']]],
        ],
        'packages-dev' => [],
    ]));

    $packages = (new ComposerLock($base))->scan();

    $wayfinder = $packages->first(fn ($p): bool => $p->name() === 'laravel/wayfinder');
    expect($wayfinder)->not->toBeNull();
    expect($wayfinder->version())->toEqual('dev-next');
    expect($wayfinder->major())->toBeNull();

    $livewire = $packages->first(fn ($p): bool => $p->name() === 'livewire/livewire');
    expect($livewire)->not->toBeNull();
    expect($livewire->version())->toEqual('3.x-dev');
    expect($livewire->major())->toBe(3);

    $pest = $packages->first(fn ($p): bool => $p->name() === 'pestphp/pest');
    expect($pest)->not->toBeNull();
    expect($pest->version())->toEqual('dev-next');
    expect($pest->major())->toBeNull();

    $php = new Ecosystem($packages);
    expect($php->uses('livewire/livewire', '^3.2'))->toBeTrue();
    expect($php->uses('livewire/livewire', '^4.0'))->toBeFalse();
    expect($php->uses('laravel/wayfinder', 'dev-next'))->toBeTrue();
    expect($php->uses('laravel/wayfinder', '^1.0'))->toBeFalse();

    cleanup($base);
});

it('respects composer vendor-dir config', function (): void {
    $base = tempBase();

    file_put_contents($base.'composer.json', json_encode([
        'require' => ['laravel/framework' => '^11.0'],
        'config' => ['vendor-dir' => 'lib/packages'],
    ]));
    file_put_contents($base.'composer.lock', json_encode([
        'packages' => [['name' => 'laravel/framework', 'version' => 'v11.0.0']],
        'packages-dev' => [],
    ]));

    $packages = (new ComposerLock($base))->scan();
    $laravel = $packages->first(fn ($p): bool => $p->name() === 'laravel/framework');

    expect($laravel->path())->toEndWith('lib'.DIRECTORY_SEPARATOR.'packages'.DIRECTORY_SEPARATOR.'laravel'.DIRECTORY_SEPARATOR.'framework');

    cleanup($base);
});

it('marks transitive dependencies as indirect', function (): void {
    $packages = (new ComposerLock(__DIR__.'/../../fixtures/fog/'))->scan();

    $livewire = $packages->first(fn ($p): bool => $p->name() === 'livewire/livewire');
    expect($livewire->isDirect())->toBeTrue();

    $prompts = $packages->first(fn ($p): bool => $p->name() === 'laravel/prompts');
    expect($prompts)->not->toBeNull();
    expect($prompts->isDirect())->toBeFalse();
});

it('returns an empty collection for a malformed composer.lock', function (): void {
    $base = tempBase();
    file_put_contents($base.'composer.lock', '{truncated');

    expect((new ComposerLock($base))->scan())->toHaveCount(0);

    cleanup($base);
});

it('warns when composer.lock decodes but lacks a packages key', function (): void {
    $logger = new class
    {
        /** @var list<string> */
        public array $warnings = [];

        public function warning(string $message): void
        {
            $this->warnings[] = $message;
        }
    };

    Container::getInstance()->instance('log', $logger);

    $base = tempBase();
    file_put_contents($base.'composer.lock', json_encode(['packages-dev' => []]));

    $packages = (new ComposerLock($base))->scan();

    expect($packages)->toHaveCount(0)
        ->and($logger->warnings)->not->toBeEmpty();

    Container::getInstance()->forgetInstance('log');
    cleanup($base);
});

it('classifies dev from the lockfile section even when require-dev disagrees', function (): void {
    $base = tempBase();

    file_put_contents($base.'composer.lock', json_encode([
        'packages' => [
            ['name' => 'symfony/var-dumper', 'version' => 'v7.2.0'],
        ],
        'packages-dev' => [],
    ]));
    file_put_contents($base.'composer.json', json_encode([
        'require-dev' => ['symfony/var-dumper' => '^7.0'],
    ]));

    $packages = (new ComposerLock($base))->scan();

    $dumper = $packages->first(fn ($p): bool => $p->name() === 'symfony/var-dumper');
    expect($dumper)->not->toBeNull()
        ->and($dumper->isDev())->toBeFalse()
        ->and($dumper->isDirect())->toBeTrue()
        ->and($dumper->constraint())->toEqual('^7.0');

    cleanup($base);
});

it('leaves the constraint blank for transitive packages and normalizes the version', function (): void {
    $base = tempBase();

    file_put_contents($base.'composer.lock', json_encode([
        'packages' => [
            ['name' => 'laravel/prompts', 'version' => 'v0.3.5'],
        ],
        'packages-dev' => [],
    ]));
    file_put_contents($base.'composer.json', json_encode([
        'require' => ['laravel/framework' => '^11.0'],
    ]));

    $packages = (new ComposerLock($base))->scan();

    $prompts = $packages->first(fn ($p): bool => $p->name() === 'laravel/prompts');
    expect($prompts)->not->toBeNull()
        ->and($prompts->isDirect())->toBeFalse()
        ->and($prompts->version())->toEqual('0.3.5')
        ->and($prompts->constraint())->toBeEmpty();

    cleanup($base);
});

it('finds the minimum PHP minor version from the root requirement', function (string $constraint, string $version): void {
    $base = tempBase();

    file_put_contents($base.'composer.json', json_encode([
        'require' => ['php' => $constraint],
    ]));

    expect((new ComposerLock($base))->minimumPhpVersion())->toBe($version);

    cleanup($base);
})->with([
    'caret' => ['^8.3', '8.3'],
    'tilde with patch' => ['~8.2.5', '8.2'],
    'bounded range' => ['>=8.1 <8.5', '8.1'],
    'disjunction' => ['^8.2 || ^8.4', '8.2'],
    'exclusive lower bound' => ['>8.3.0', '8.3'],
    'wildcard minor' => ['8.4.*', '8.4'],
]);

it('does not infer a minimum PHP version from an unusable requirement', function (?string $constraint): void {
    $base = tempBase();

    if ($constraint !== null) {
        file_put_contents($base.'composer.json', json_encode([
            'require' => ['php' => $constraint],
        ]));
    }

    expect((new ComposerLock($base))->minimumPhpVersion())->toBeNull();

    cleanup($base);
})->with([
    'missing manifest' => [null],
    'unbounded wildcard' => ['*'],
    'upper bound only' => ['<8.4'],
    'development branch' => ['dev-main'],
    'invalid constraint' => ['not-a-version'],
]);
