<?php

use Prism\Prism\ValueObjects\Media\Media;

describe('Arch presets', function (): void {
    arch('Security preset')->preset()->security();
    arch('PHP preset')->preset()->php();
    arch('Laravel preset')->preset()->laravel();
});

describe('Custom relaxed preset', function (): void {
    arch('No final classes')
        ->expect('Prism\Prism')
        ->classes()
        ->not
        ->toBeFinal();

    arch('No private methods')
        ->expect('Prism\Prism')
        ->classes()
        ->not
        ->toHavePrivateMethods();
});

it('lets no class in src/ override the guarded media fetch seams', function (): void {
    $seams = ['assertPublicUrl', 'guardedClient', 'curlOptions', 'idleLimitSeconds', 'curlAvailable', 'guardedRequest', 'refuseBy', 'refuseBySink', 'enforceDeadline', 'boundedBody', 'safeUrl', 'callIfDefined'];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__).'/src'));
    $checked = 0;

    foreach ($files as $file) {
        if (! $file->isFile()) {
            continue;
        }
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $relative = substr((string) $file->getPathname(), strlen(dirname(__DIR__).'/src/'));
        $class = 'Prism'.chr(92).'Prism'.chr(92).str_replace(['/', chr(92), '.php'], [chr(92), chr(92), ''], $relative);
        if (! class_exists($class)) {
            continue;
        }
        if (! is_subclass_of($class, Media::class)) {
            continue;
        }

        foreach ($seams as $seam) {
            expect((new ReflectionMethod($class, $seam))->getDeclaringClass()->getName())
                ->toBe(Media::class, "{$class} overrides {$seam}");
        }
        $checked++;
    }

    expect($checked)->toBeGreaterThan(0);
});

it('makes the guarded media fetch seams impossible to override', function (): void {
    foreach (['assertPublicUrl', 'guardedClient', 'curlOptions', 'idleLimitSeconds', 'curlAvailable', 'guardedRequest', 'refuseBy', 'refuseBySink', 'enforceDeadline', 'boundedBody', 'safeUrl', 'callIfDefined'] as $seam) {
        expect((new ReflectionMethod(Media::class, $seam))->isFinal())->toBeTrue("{$seam} is not final");
    }
});
