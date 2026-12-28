<?php

use PhpSpec\Configuration;
use PhpSpec\Console\Command\Run;
use PhpSpec\Filesystem;
use PhpSpec\Loader;
use PhpSpec\Parallel\Wire;
use PhpSpec\Parallel\WireMark;
use PhpSpec\Result\SpecificationResult;
use PhpSpec\Runner;
use PhpSpec\TemporaryDirectory;
use Symfony\Component\Console\Tester\CommandTester;

describe(Run::class, function () {

    context('execute', function () {

        beforeEach(function (Filesystem $execFs) {
            allow($execFs->exists(any()))->toReturn(false);
            allow($execFs->isFile(any()))->toReturnUsing(fn() => false);
            allow($execFs->isDir(any()))->toReturnUsing(fn() => false);
        });

        it('runs with empty spec directory', function (Filesystem $execFs) {
            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $tester->execute([]);
            $output = $tester->getDisplay();
            expect($output)->toContain('No specs found');
        });

        it('says no features were found when --story finds none', function (Filesystem $execFs) {
            $cmd = new Run(new Loader($execFs), new Runner(), new Configuration());

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $tester->execute(['--story' => true]);

            expect($tester->getDisplay())->toContain('No features found under features/.')
                ->and($tester->getDisplay())->not()->toContain('No specs found');
        });

        it('says neither suite was found when --all finds nothing', function (Filesystem $execFs) {
            $cmd = new Run(new Loader($execFs), new Runner(), new Configuration());

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $tester->execute(['--all' => true]);

            expect($tester->getDisplay())->toContain('No specs or features found.');
        });

        it('runs with dot format', function (Filesystem $execFs) {
            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $tester->execute(['--format' => 'dot']);
            $output = $tester->getDisplay();
            expect($output)->toContain('No specs found');
        });

        it('runs with tap format', function (Filesystem $execFs) {
            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $tester->execute(['--format' => 'tap']);
            $output = $tester->getDisplay();
            expect($output)->toContain('TAP version 13');
        });

        it('runs with junit format', function (Filesystem $execFs) {
            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $tester->execute(['--format' => 'junit']);
            $output = $tester->getDisplay();
            expect($output)->toContain('<?xml');
        });

        it('runs with html format', function (Filesystem $execFs) {
            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $tester->execute(['--format' => 'html']);
            expect($tester->getDisplay())->toContain('<!DOCTYPE html>');
        });

        it('names every format it accepts in the help of --format', function (Filesystem $execFs) {
            $cmd = new Run(new Loader($execFs), new Runner(), new Configuration());

            $help = $cmd->getDefinition()->getOption('format')->getDescription();

            foreach (['pretty', 'dot', 'tap', 'junit', 'html', 'agent'] as $format) {
                expect($help)->toContain($format);
            }
        });

        it('rejects unknown formats', function (Filesystem $execFs) {
            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $exitCode = $tester->execute(['--format' => 'nope']);
            expect($exitCode)->toBe(1)
                ->and($tester->getDisplay())->toContain('Unknown format: nope');
        });

        it('stops when a path it was given does not exist, naming it', function (Filesystem $execFs) {
            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $exitCode = $tester->execute(['files' => ['spec/App/Missing.spec.php:6']]);
            expect($exitCode)->toBe(1)
                ->and($tester->getDisplay())->toContain('Path not found: spec/App/Missing.spec.php:6');
        });

        it('pairs each -o file with its format by position', function (Filesystem $execFs) {
            $dir = sys_get_temp_dir() . '/phpspec_reports_' . uniqid();
            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            try {
                $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
                $tester->execute([
                    '--format' => ['pretty', 'html', 'junit'],
                    '--out' => ['std', $dir . '/report.html', $dir . '/report.xml'],
                ]);
                $output = $tester->getDisplay();

                expect($output)->toContain('No specs found')
                    ->and((string) file_get_contents($dir . '/report.html'))->toContain('<!DOCTYPE html>')
                    ->and((string) file_get_contents($dir . '/report.xml'))->toContain('<testsuites')
                    ->and($output)->toContain('Report written to ' . $dir . '/report.html');
            } finally {
                @unlink($dir . '/report.html');
                @unlink($dir . '/report.xml');
                @rmdir($dir);
            }
        });

        it('defaults the console to pretty when every format writes to a file', function (Filesystem $execFs) {
            $dir = sys_get_temp_dir() . '/phpspec_fileonly_' . uniqid();
            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            try {
                $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
                $tester->execute([
                    '--format' => ['html'],
                    '--out' => [$dir . '/report.html'],
                ]);
                $output = $tester->getDisplay();

                expect($output)->toContain('No specs found')
                    ->and($output)->not()->toContain('<!DOCTYPE html>')
                    ->and((string) file_get_contents($dir . '/report.html'))->toContain('<!DOCTYPE html>');
            } finally {
                @unlink($dir . '/report.html');
                @rmdir($dir);
            }
        });

        it('runs with profile option', function (Filesystem $execFs) {
            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $tester->execute(['--profile' => '5']);
            expect($tester->getStatusCode())->toBe(0);
        });

        it('runs with random order', function (Filesystem $execFs) {
            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $tester->execute(['--order' => 'random', '--seed' => '42']);
            $output = $tester->getDisplay();
            expect($output)->toContain('Randomised with seed 42');
        });

        it('runs with stop-on-failure', function (Filesystem $execFs) {
            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $tester->execute(['--stop-on-failure' => true]);
            expect($tester->getStatusCode())->toBe(0);
        });

        it('fails a filter that matches nothing, saying so', function (Filesystem $execFs) {
            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $tester->execute(['--filter' => 'NonExistent']);
            expect($tester->getStatusCode())->toBe(1)
                ->and($tester->getDisplay())->toContain('No example or scenario matches --filter "NonExistent".');
        });

        it('has a queued worker say it ran a file that met a stop, and wait to be told what next', function () {
            $dir = TemporaryDirectory::create('phpspec_run_queue_');
            file_put_contents($dir->path . '/Fails.spec.php', "<?php\ndescribe('Fails', function () { it('fails', fn() => expect(1)->toBe(2)); });\n");
            file_put_contents($dir->path . '/Next.spec.php', "<?php\ndescribe('Next', function () { it('runs', fn() => expect(1)->toBe(1)); });\n");
            $wire = new Wire();
            $tester = new CommandTester(new Run(new Loader(), new Runner(), new Configuration()));
            $tester->setInputs([$wire->give([$dir->path . '/Fails.spec.php']), $wire->give([$dir->path . '/Next.spec.php'])]);

            try {
                $tester->execute(['--queue' => true, '--format' => ['wire'], '--stop-on-failure' => true]);
                $lines = explode("\n", rtrim($tester->getDisplay(), "\n"));
            } finally {
                $dir->remove();
            }

            expect(array_values(array_filter(array_map(static fn(string $line) => is_object($read = $wire->decode($line)) ? $read::class : $read, $lines))))->toBe([
                SpecificationResult::class,
                WireMark::class,
                SpecificationResult::class,
                WireMark::class,
                WireMark::class,
            ]);
        });

        it('filters examples by title and hides specs left with no examples', function (Filesystem $execFs) {
            $dir = sys_get_temp_dir() . '/phpspec_run_filter_' . uniqid();
            mkdir($dir, 0777, true);
            file_put_contents($dir . '/Alpha.spec.php', <<<'PHP'
            <?php
            describe('Alpha', function () {
                it('does the wanted thing', function () { expect(true)->toBeTrue(); });
                it('does another thing', function () { expect(true)->toBeTrue(); });
            });
            PHP);
            file_put_contents($dir . '/Beta.spec.php', <<<'PHP'
            <?php
            describe('Beta', function () {
                it('does something else', function () { expect(true)->toBeTrue(); });
            });
            PHP);

            $config = new Configuration();
            $cmd = new Run(new Loader(), new Runner(), $config);

            try {
                $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
                $exitCode = $tester->execute(['files' => [$dir], '--filter' => 'wanted']);
                $output = $tester->getDisplay();

                expect($exitCode)->toBe(0)
                    ->and($output)->toContain('does the wanted thing')
                    ->and($output)->not()->toContain('another thing')
                    ->and($output)->not()->toContain('Beta');
            } finally {
                unlink($dir . '/Alpha.spec.php');
                unlink($dir . '/Beta.spec.php');
                rmdir($dir);
            }
        });

        it('runs a single example addressed by spec path and line', function (Filesystem $execFs) {
            $dir = sys_get_temp_dir() . '/phpspec_run_line_' . uniqid();
            mkdir($dir, 0777, true);
            file_put_contents($dir . '/Picky.spec.php', <<<'PHP'
            <?php
            describe('Picky', function () {
                it('first example', function () { expect(true)->toBeTrue(); });
                it('second example', function () { expect(true)->toBeTrue(); });
            });
            PHP);

            $config = new Configuration();
            $cmd = new Run(new Loader(), new Runner(), $config);

            try {
                $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
                $exitCode = $tester->execute(['files' => [$dir . '/Picky.spec.php:4']]);
                $output = $tester->getDisplay();

                expect($exitCode)->toBe(0)
                    ->and($output)->toContain('second example')
                    ->and($output)->not()->toContain('first example');
            } finally {
                unlink($dir . '/Picky.spec.php');
                rmdir($dir);
            }
        });

        it('loads bootstrap file when specified', function (Filesystem $execFs) {
            $tmpBootstrap = tempnam(sys_get_temp_dir(), 'phpspec_bs_') . '.php';
            file_put_contents($tmpBootstrap, '<?php // bootstrap loaded');

            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $tester->execute(['--bootstrap' => $tmpBootstrap]);
            unlink($tmpBootstrap);
            expect($tester->getStatusCode())->toBe(0);
        });

        it('returns error for non-existent bootstrap', function (Filesystem $execFs) {
            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $exitCode = $tester->execute(['--bootstrap' => '/nonexistent/bootstrap.php']);
            expect($exitCode)->toBe(1);
        });

        it('runs with the parallel option on an empty suite', function (Filesystem $execFs) {
            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $exitCode = $tester->execute(['--parallel' => '2']);
            expect($exitCode)->toBe(0)
                ->and($tester->getDisplay())->toContain('No specs found');
        });

        it('errors when the paths file does not exist', function (Filesystem $execFs) {
            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $exitCode = $tester->execute(['--paths-from' => 'missing.txt']);
            expect($exitCode)->toBe(1)
                ->and($tester->getDisplay())->toContain('missing.txt');
        });

        it('reads spec paths from the paths file', function (Filesystem $execFs) {
            $pathsFile = tempnam(sys_get_temp_dir(), 'phpspec_paths_') . '.txt';
            file_put_contents($pathsFile, sys_get_temp_dir() . "\n\n");

            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            try {
                $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
                $exitCode = $tester->execute(['--paths-from' => $pathsFile]);
                expect($exitCode)->toBe(1)
                    ->and($tester->getDisplay())->toContain('No example or scenario in ' . sys_get_temp_dir() . '.');
            } finally {
                unlink($pathsFile);
            }
        });

        it('stops when the paths file names a path that does not exist', function (Filesystem $execFs) {
            $pathsFile = tempnam(sys_get_temp_dir(), 'phpspec_paths_') . '.txt';
            file_put_contents($pathsFile, "spec/App/NotThere.spec.php\n");

            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            try {
                $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
                $exitCode = $tester->execute(['--paths-from' => $pathsFile]);
                expect($exitCode)->toBe(1)
                    ->and($tester->getDisplay())->toContain('Path not found: spec/App/NotThere.spec.php');
            } finally {
                unlink($pathsFile);
            }
        });

        it('registers PSR-4 autoloader from config', function (Filesystem $execFs) {
            $config = new Configuration(['autoload' => ['TestNs\\' => 'src/']]);
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $tester->execute([]);
            expect($tester->getStatusCode())->toBe(0);
        });

        it('PSR-4 autoloader loads matching class from filesystem', function (Filesystem $execFs) {
            $root = sys_get_temp_dir() . '/phpspec_run_autoload_' . uniqid();
            $ns = 'PhpSpecAutoloadTest' . uniqid() . '\\';
            $className = 'TestClass';
            mkdir($root . '/lib', 0777, true);
            file_put_contents($root . '/lib/' . $className . '.php', '<?php namespace ' . rtrim($ns, '\\') . '; class ' . $className . ' {}');

            $config = new Configuration(['autoload' => [$ns => 'lib/']], $root);
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $tester->execute([]);

            $fqcn = $ns . $className;
            $loaded = class_exists($fqcn, true);
            unlink($root . '/lib/' . $className . '.php');
            rmdir($root . '/lib');
            rmdir($root);
            expect($loaded)->toBeTrue();
        });

        it('runs with random order without explicit seed', function (Filesystem $execFs) {
            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $tester->execute(['--order' => 'random']);
            $output = $tester->getDisplay();
            expect($output)->toContain('Randomised with seed');
        });

        it('returns 0 for passing suite', function (Filesystem $execFs) {
            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $exitCode = $tester->execute([]);
            expect($exitCode)->toBe(0);
        });
    });

    context('execute, on a filesystem of its own', function () {

        it('points at the features when a plain run finds no specs but features exist', function (Filesystem $execFs) {
            allow($execFs->isDir(any()))->toReturnUsing(fn(string $p) => $p === './features');
            allow($execFs->scandir(any()))->toReturnUsing(fn(string $p) => $p === './features' ? ['.', '..', 'only.feature'] : []);
            allow($execFs->isFile(any()))->toReturnUsing(fn(string $p) => str_ends_with($p, '.feature'));
            $cmd = new Run(new Loader($execFs), new Runner(), new Configuration());

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $tester->execute([]);

            expect($tester->getDisplay())->toContain('No specs found. The features under features/ run with --story, or with --all alongside the specs.');
        });

        it('PSR-4 autoloader skips non-matching prefix', function (Filesystem $execFs) {
            allow($execFs->isFile(any()))->toReturn(false);
            allow($execFs->isDir(any()))->toReturn(false);
            allow($execFs->exists(any()))->toReturnUsing(fn($p) => str_ends_with($p, 'phpspec.json'));
            allow($execFs->read(any()))->toReturn(json_encode(['autoload' => ['SpecificPrefix\\' => '/tmp/']]));
            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $tester->execute([]);

            $loaded = class_exists('WrongPrefix\\SomeClass', true);
            expect($loaded)->toBeFalse();
        });

        it('uses config format when CLI format is pretty', function (Filesystem $execFs) {
            allow($execFs->isFile(any()))->toReturn(false);
            allow($execFs->isDir(any()))->toReturn(false);
            allow($execFs->exists(any()))->toReturnUsing(fn($p) => str_ends_with($p, 'phpspec.json'));
            allow($execFs->read(any()))->toReturn(json_encode(['format' => 'dot']));
            $config = new Configuration();
            $cmd = new Run(new Loader($execFs), new Runner(), $config);

            $tester = new \Symfony\Component\Console\Tester\CommandTester($cmd);
            $tester->execute([]);
            $output = $tester->getDisplay();
            expect($output)->toContain('No specs found');
        });
    });

});
