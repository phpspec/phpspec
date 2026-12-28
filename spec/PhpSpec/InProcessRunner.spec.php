<?php

use PhpSpec\SymbolConflictException;
use PhpSpec\Coverage\CoverageDriver;
use PhpSpec\Coverage\CoverageRegistry;
use PhpSpec\Coverage\PerExampleCollector;
use PhpSpec\InProcessResult;
use PhpSpec\InProcessRunner;
use PhpSpec\Mock\HeldCalls;
use PhpSpec\Report\DoubleLabels;
use PhpSpec\TemporaryDirectory;

interface InProcessRunnerSpecClock {}

describe(InProcessRunner::class, function () {
    this("inProcessRunner", fn() => new InProcessRunner());

    it("leaves the shell verbosity as it found it after a quiet inner run", function () {
        $project = sys_get_temp_dir() . '/phpspec_quiet_' . uniqid();
        mkdir($project . '/spec', 0777, true);
        file_put_contents($project . '/spec/Quiet.spec.php', '<?php describe("Quiet", function () { it("passes", fn() => expect(true)->toBeTrue()); });');
        putenv('SHELL_VERBOSITY');
        unset($_ENV['SHELL_VERBOSITY'], $_SERVER['SHELL_VERBOSITY']);

        try {
            InProcessRunner::run($project, 'run -q');

            expect(getenv('SHELL_VERBOSITY'))->toBe(false)
                ->and(isset($_ENV['SHELL_VERBOSITY']) || isset($_SERVER['SHELL_VERBOSITY']))->toBe(false);
        } finally {
            unlink($project . '/spec/Quiet.spec.php');
            rmdir($project . '/spec');
            rmdir($project);
        }
    });
    it("leaves the doubles of the example it runs in their numbers, the inner run numbering its own from one", function () {
        $project = sys_get_temp_dir() . '/phpspec_labels_' . uniqid();
        mkdir($project . '/spec', 0777, true);
        file_put_contents($project . '/spec/Inner.spec.php', '<?php interface InnerSpecClock {} describe("Inner", function () { it("compares", function (InnerSpecClock $clock) { expect(mock(InnerSpecClock::class))->toBe($clock); }); });');
        $saved = DoubleLabels::save();
        DoubleLabels::start();

        try {
            $outer = mock(InProcessRunnerSpecClock::class);

            $inner = InProcessRunner::run($project, 'run');

            expect($inner->output)->toContain('Expected InnerSpecClock double #2 to be InnerSpecClock double #1 ($clock)')
                ->and(DoubleLabels::of($outer))->toBe('InProcessRunnerSpecClock double #1')
                ->and(DoubleLabels::of(mock(InProcessRunnerSpecClock::class)))->toBe('InProcessRunnerSpecClock double #2');
        } finally {
            DoubleLabels::restore($saved);
            unlink($project . '/spec/Inner.spec.php');
            rmdir($project . '/spec');
            rmdir($project);
        }
    });
    it("keeps what the inner run did outside its examples, its doubles and the calls it held, out of the example it runs in", function () {
        $project = sys_get_temp_dir() . '/phpspec_outside_' . uniqid();
        mkdir($project . '/spec', 0777, true);
        mkdir($project . '/src', 0777, true);
        file_put_contents($project . '/src/Caller.php', '<?php interface OutsideSpecHandler { public function handle(): void; } final class OutsideSpecCaller { public static function call(OutsideSpecHandler $handler): void { $handler->handle(); } }');
        file_put_contents($project . '/spec/Inner.spec.php', '<?php require_once __DIR__ . "/../src/Caller.php"; describe("Inner", function () { beforeAll(function () { OutsideSpecCaller::call(mock(OutsideSpecHandler::class)); }); it("passes", fn () => expect(true)->toBeTrue()); });');
        $outer = mock(InProcessRunnerSpecClock::class);
        $named = DoubleLabels::of($outer);

        try {
            InProcessRunner::run($project, 'run');

            expect(HeldCalls::take())->toBeNull()
                ->and(DoubleLabels::of($outer))->toBe($named)
                ->and(DoubleLabels::of(mock(InProcessRunnerSpecClock::class)))->toBe(str_replace('#1', '#2', $named));
        } finally {
            unlink($project . '/spec/Inner.spec.php');
            unlink($project . '/src/Caller.php');
            rmdir($project . '/spec');
            rmdir($project . '/src');
            rmdir($project);
        }
    });
    it("instantiates", fn() =>
        expect($this->inProcessRunner)->toBeAnInstanceOf(InProcessRunner::class));

    describe('::parseArgs', function () {
        this('parseArgs', function () {
            $ref = new ReflectionMethod(InProcessRunner::class, 'parseArgs');
            return $ref->getClosure();
        });

        it('keeps a quoted value as one argument, so an expression with spaces reaches its option whole', function () {
            expect(InProcessRunner::argv("run --tags='@smoke and not @wip' \"features/\"  spec/"))->toBe(['run', '--tags=@smoke and not @wip', 'features/', 'spec/'])
                ->and(($this->parseArgs)("run --tags='@smoke and not @wip'"))->toBe(['command' => 'run', '--tags' => '@smoke and not @wip']);
        });

        it('parses a simple run command', function () {
            $result = ($this->parseArgs)('run');
            expect($result)->toBe(['command' => 'run']);
        });

        it('parses run with a long option flag', function () {
            $result = ($this->parseArgs)('run --stop-on-failure');
            expect($result)->toBe([
                'command' => 'run',
                '--stop-on-failure' => true,
            ]);
        });

        it('parses run with a long option that has a value via equals', function () {
            $result = ($this->parseArgs)('run --format=pretty');
            expect($result)->toBe([
                'command' => 'run',
                '--format' => 'pretty',
            ]);
        });

        it('parses run with a long option that has a value via space', function () {
            $result = ($this->parseArgs)('run --format pretty');
            expect($result)->toBe([
                'command' => 'run',
                '--format' => 'pretty',
            ]);
        });

        it('parses run with a short option flag', function () {
            $result = ($this->parseArgs)('run -v');
            expect($result)->toBe([
                'command' => 'run',
                '-v' => true,
            ]);
        });

        it('aggregates repeated options into arrays, preserving order', function () {
            $result = ($this->parseArgs)('run -f pretty -o std -f html -o report.html');
            expect($result)->toBe([
                'command' => 'run',
                '-f' => ['pretty', 'html'],
                '-o' => ['std', 'report.html'],
            ]);
        });

        it('parses run with a short option and value', function () {
            $result = ($this->parseArgs)('run -f pretty');
            expect($result)->toBe([
                'command' => 'run',
                '-f' => 'pretty',
            ]);
        });

        it('parses run with a positional file argument', function () {
            $result = ($this->parseArgs)('run spec/App/Calculator.spec.php');
            expect($result)->toBe([
                'command' => 'run',
                'files' => ['spec/App/Calculator.spec.php'],
            ]);
        });

        it('parses run with multiple positional file arguments', function () {
            $result = ($this->parseArgs)('run spec/Foo.spec.php spec/Bar.spec.php');
            expect($result)->toBe([
                'command' => 'run',
                'files' => ['spec/Foo.spec.php', 'spec/Bar.spec.php'],
            ]);
        });

        it('parses describe with a class argument', function () {
            $result = ($this->parseArgs)('describe App\Calculator');
            expect($result)->toBe([
                'command' => 'describe',
                'class' => 'App\Calculator',
            ]);
        });

        it('parses describe with a class and an option', function () {
            $result = ($this->parseArgs)('describe App\Calculator -e add');
            expect($result)->toBe([
                'command' => 'describe',
                'class' => 'App\Calculator',
                '-e' => 'add',
            ]);
        });

        it('parses exemplify with class and method', function () {
            $result = ($this->parseArgs)('exemplify App\Calculator add');
            expect($result)->toBe([
                'command' => 'exemplify',
                'class' => 'App\Calculator',
                'method' => 'add',
            ]);
        });

        it('parses refactor with a target', function () {
            $result = ($this->parseArgs)('refactor App\Calculator');
            expect($result)->toBe([
                'command' => 'refactor',
                'target' => 'App\Calculator',
            ]);
        });

        it('handles extra whitespace gracefully', function () {
            $result = ($this->parseArgs)('  run   --verbose  ');
            expect($result)->toBe([
                'command' => 'run',
                '--verbose' => true,
            ]);
        });
    });

    describe('::run', function () {
        it('returns an InProcessResult', function () {
            $dir = sys_get_temp_dir() . '/phpspec_inprocess_' . uniqid();
            mkdir($dir . '/spec', 0777, true);
            mkdir($dir . '/src', 0777, true);

            file_put_contents($dir . '/phpspec.json', json_encode([
                'suites' => ['main' => ['spec_prefix' => 'spec', 'src_path' => 'src']],
            ]));

            $result = InProcessRunner::run($dir, 'run');

            expect($result)->toBeAnInstanceOf(InProcessResult::class)
                ->and($result->exitCode)->toBeOfType('int')
                ->and($result->output)->toBeOfType('string');

            // Cleanup
            @unlink($dir . '/phpspec.json');
            @rmdir($dir . '/spec');
            @rmdir($dir . '/src');
            @rmdir($dir);
        });

        it('refuses to run a project that names a class an earlier run declared from another project', function () {
            $namespace = 'InProcessSpec' . bin2hex(random_bytes(6));
            $first = TemporaryDirectory::create('phpspec_inprocess_first_');
            mkdir($first->path . '/spec', 0777, true);
            file_put_contents($first->path . '/spec/Catalogue.spec.php', "<?php\nnamespace {$namespace};\ninterface Catalogue {}\ndescribe('Catalogue', function () { it('is declared', fn() => expect(interface_exists(Catalogue::class))->toBeTrue()); });\n");
            $second = TemporaryDirectory::create('phpspec_inprocess_second_');
            mkdir($second->path . '/spec', 0777, true);
            file_put_contents($second->path . '/spec/Pricing.spec.php', "<?php\ndescribe('Pricing', function () { it('mocks the catalogue', fn() => mock({$namespace}\\Catalogue::class)); });\n");

            try {
                InProcessRunner::run($first->path, 'run');

                expect(fn() => InProcessRunner::run($second->path, 'run'))->toThrow(SymbolConflictException::class);
            } finally {
                $first->remove();
                $second->remove();
            }
        });

        it('isolates the coverage registry from the inner run and restores it', function (CoverageDriver $driver) {
            $cycles = [];
            allow($driver->start())->toReturnUsing(function () use (&$cycles) {
                $cycles[] = 'start';
            });
            allow($driver->stop())->toReturnUsing(function () use (&$cycles) {
                $cycles[] = 'stop';
                return [];
            });
            $outerCollector = new PerExampleCollector($driver);
            $collecting = CoverageRegistry::collector();
            CoverageRegistry::activate($outerCollector);

            $dir = sys_get_temp_dir() . '/phpspec_inprocess_cov_' . uniqid();
            mkdir($dir . '/spec/App', 0777, true);
            mkdir($dir . '/src', 0777, true);
            file_put_contents($dir . '/spec/App/Inner.spec.php', <<<'PHP'
            <?php
            describe('Inner', function () {
                it('passes', function () {
                    expect(true)->toBeTrue();
                });
            });
            PHP);

            try {
                InProcessRunner::run($dir, 'run');

                expect(CoverageRegistry::collector())->toBe($outerCollector)
                    ->and($cycles)->toBe([]);
            } finally {
                $collecting === null ? CoverageRegistry::reset() : CoverageRegistry::activate($collecting);
                @unlink($dir . '/spec/App/Inner.spec.php');
                @rmdir($dir . '/spec/App');
                @rmdir($dir . '/spec');
                @rmdir($dir . '/src');
                @rmdir($dir);
            }
        });
    });
});
