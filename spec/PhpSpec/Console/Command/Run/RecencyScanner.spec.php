<?php

use PhpSpec\Console\Command\Run\RecencyScanner;
use PhpSpec\Filesystem;

describe(RecencyScanner::class, function () {

    it('returns the most recently modified .feature file', function (Filesystem $fs) {
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p): bool => $p === 'features');
        allow($fs->scandir(any()))->toReturn(['.', '..', 'a.feature', 'b.feature', 'notes.txt']);
        allow($fs->mtime(any()))->toReturnUsing(fn(string $p): int => match ($p) {
            'features/a.feature' => 100,
            'features/b.feature' => 200,
            default => 0,
        });

        $scanner = new RecencyScanner($fs);

        expect($scanner->mostRecentFeature('features'))->toBe('features/b.feature');
    });

    it('finds the most recent .feature in nested subdirectories', function (Filesystem $fs) {
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p): bool => in_array($p, ['features', 'features/cli'], true));
        allow($fs->scandir(any()))->toReturnUsing(fn(string $p): array => match ($p) {
            'features' => ['.', '..', 'top.feature', 'cli'],
            'features/cli' => ['.', '..', 'deep.feature'],
            default => [],
        });
        allow($fs->mtime(any()))->toReturnUsing(fn(string $p): int => match ($p) {
            'features/top.feature' => 50,
            'features/cli/deep.feature' => 500,
            default => 0,
        });

        $scanner = new RecencyScanner($fs);

        expect($scanner->mostRecentFeature('features'))->toBe('features/cli/deep.feature');
    });

    it('returns null when the features directory does not exist', function (Filesystem $fs) {
        allow($fs->exists(any()))->toReturn(false);

        $scanner = new RecencyScanner($fs);

        expect($scanner->mostRecentFeature('features'))->toBeNull();
    });

    it('returns null when no .feature files are present', function (Filesystem $fs) {
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p): bool => $p === 'features');
        allow($fs->scandir(any()))->toReturn(['.', '..', 'readme.md']);

        $scanner = new RecencyScanner($fs);

        expect($scanner->mostRecentFeature('features'))->toBeNull();
    });

    it('returns the most recently modified source file, recursing into subdirectories', function (Filesystem $fs) {
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p): bool => $p === 'src' || $p === 'src/App');
        allow($fs->scandir(any()))->toReturnUsing(fn(string $p): array => match ($p) {
            'src' => ['.', '..', 'App'],
            'src/App' => ['.', '..', 'Calculator.php', 'Basket.php'],
            default => [],
        });
        allow($fs->mtime(any()))->toReturnUsing(fn(string $p): int => match ($p) {
            'src/App/Calculator.php' => 10,
            'src/App/Basket.php' => 20,
            default => 0,
        });

        $scanner = new RecencyScanner($fs);

        expect($scanner->mostRecentSource('src'))->toBe('src/App/Basket.php');
    });

    it('returns the most recently modified file of a given name under a directory, wherever it sits', function (Filesystem $fs) {
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p): bool => in_array($p, ['src', 'src/App', 'src/App/Legacy'], true));
        allow($fs->scandir(any()))->toReturnUsing(fn(string $p): array => match ($p) {
            'src' => ['App'],
            'src/App' => ['Till.php', 'Basket.php', 'Legacy'],
            'src/App/Legacy' => ['Till.php'],
            default => [],
        });
        allow($fs->mtime(any()))->toReturnUsing(fn(string $p): int => match ($p) {
            'src/App/Legacy/Till.php' => 300,
            'src/App/Basket.php' => 400,
            default => 100,
        });

        expect((new RecencyScanner($fs))->mostRecentNamed('Till.php', 'src'))->toBe('src/App/Legacy/Till.php')
            ->and((new RecencyScanner($fs))->mostRecentNamed('Nope.php', 'src'))->toBeNull();
    });

    it('looks through several directories as through one, skipping one that is not there', function (Filesystem $fs) {
        allow($fs->exists(any()))->toReturnUsing(fn(string $p): bool => $p !== 'gone');
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p): bool => in_array($p, ['src', 'lib'], true));
        allow($fs->scandir(any()))->toReturnUsing(fn(string $p): array => match ($p) {
            'src' => ['Till.php'],
            'lib' => ['Till.php', 'Ledger.php'],
            default => [],
        });
        allow($fs->mtime(any()))->toReturnUsing(fn(string $p): int => match ($p) {
            'src/Till.php' => 300,
            'lib/Till.php' => 200,
            'lib/Ledger.php' => 400,
            default => 0,
        });
        $scanner = new RecencyScanner($fs);

        expect($scanner->mostRecentSource('src', 'gone', 'lib'))->toBe('lib/Ledger.php')
            ->and($scanner->mostRecentNamed('Till.php', 'lib', 'src'))->toBe('src/Till.php');
    });
});
