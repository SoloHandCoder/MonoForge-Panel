<?php

declare(strict_types=1);

namespace Pterodactyl\Tests\Pest\Unit\Services\Helpers\AssetHashServiceTest;

use Illuminate\Filesystem\FilesystemManager;
use Pterodactyl\Services\Helpers\AssetHashService;
use Pterodactyl\Tests\TestCase;

uses(TestCase::class);
test('reads native vite entries for the panel and extension runtime', function (): void {
    // The service memoizes the manifest statically; clear any manifest another
    // test in the same process may have loaded so the fixture below is honored.
    (function (): void {
        static::$manifest = null;
    })->bindTo(null, AssetHashService::class)();
    config()->set('pterodactyl.assets.use_hash', true);
    $manifest = [AssetHashService::MAIN_ENTRY => ['file' => 'bundle.abc.js', 'integrity' => 'sha384-main', 'imports' => ['_api.abc.js', 'gone.js', 7], 'css' => ['main.abc.css'], 'cssIntegrity' => ['main.abc.css' => 'sha384-css']], '_api.abc.js' => ['file' => 'api.abc.js', 'integrity' => 'sha384-api', 'imports' => ['_shared.abc.js', '_api.abc.js']], '_shared.abc.js' => ['file' => 'shared.abc.js'], AssetHashService::HOME_ENTRY => ['file' => 'HomePage.abc.js', 'imports' => ['_shared.abc.js', AssetHashService::MAIN_ENTRY], 'css' => ['HomePage.abc.css'], 'cssIntegrity' => ['HomePage.abc.css' => 'sha384-home-css']], 'resources/scripts/ext-runtime/react.ts' => ['file' => 'ext-runtime.react.abc.js', 'integrity' => 'sha384-react'], 'invalid.ts' => ['file' => false]];
    $root = sys_get_temp_dir().'/pterodactyl-asset-hash-'.uniqid();
    mkdir($root.'/assets', 0777, true);
    file_put_contents($root.'/'.AssetHashService::MANIFEST_PATH, json_encode($manifest, JSON_THROW_ON_ERROR));
    try {
        $service = new AssetHashService($this->app->make(FilesystemManager::class), $root);
        expect($service->url(AssetHashService::MAIN_ENTRY))->toBe('/assets/bundle.abc.js');
        $this->assertStringContainsString('href="/assets/main.abc.css"', $service->cssImports(AssetHashService::MAIN_ENTRY));
        $this->assertStringContainsString('integrity="sha384-css"', $service->cssImports(AssetHashService::MAIN_ENTRY));
        $this->assertStringContainsString('src="/assets/bundle.abc.js"', $service->js(AssetHashService::MAIN_ENTRY));
        $this->assertStringContainsString('integrity="sha384-main"', $service->js(AssetHashService::MAIN_ENTRY));
        expect($service->url('invalid.ts'))->toBe('invalid.ts');
        $preloads = $service->modulePreloads();
        expect($preloads)->toBe('<link rel="modulepreload" href="/assets/api.abc.js" crossorigin="anonymous" integrity="sha384-api"><link rel="modulepreload" href="/assets/shared.abc.js" crossorigin="anonymous">');
        expect($service->modulePreloads([AssetHashService::HOME_ENTRY]))
            ->toContain('href="/assets/HomePage.abc.js"')
            ->toContain('<link rel="preload" href="/assets/HomePage.abc.css" crossorigin="anonymous" as="style" integrity="sha384-home-css">')
            // Each file once, although the homepage imports it too, and never the entry itself.
            ->and(mb_substr_count($service->modulePreloads([AssetHashService::HOME_ENTRY]), 'shared.abc.js'))->toBe(1)
            ->and($service->modulePreloads([AssetHashService::HOME_ENTRY, 'missing.tsx']))->not->toContain('bundle.abc.js');
        $map = $service->importMap();
        $this->assertStringContainsString('"react":"/assets/ext-runtime.react.abc.js"', $map);
        $this->assertStringContainsString('"/assets/ext-runtime.react.abc.js":"sha384-react"', $map);
    } finally {
        unlink($root.'/'.AssetHashService::MANIFEST_PATH);
        rmdir($root.'/assets');
        rmdir($root);
    }
});
