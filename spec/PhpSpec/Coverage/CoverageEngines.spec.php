<?php

use PhpSpec\Coverage\CoverageAdapter;
use PhpSpec\Coverage\CoverageEngines;
use PhpSpec\Coverage\CoverageRefusal;
use PhpSpec\Coverage\PhpRuntime;

describe(CoverageEngines::class, function () {

    $runtime = function (PhpRuntime $php, array $loaded = [], array $enabled = [], string $pcovDirectory = 'src', array $untraced = [], array $ini = [], ?string $turbocovProblem = null, array $missing = [], array $uncollected = []): void {
        allow($php->loaded(any()))->toReturnUsing(fn(CoverageAdapter $adapter) => in_array($adapter, $loaded, true));
        allow($php->enabled(any()))->toReturnUsing(fn(CoverageAdapter $adapter) => in_array($adapter, $enabled, true));
        allow($php->pcovDirectory())->toReturn($pcovDirectory);
        allow($php->traces(any()))->toReturnUsing(fn(string $directory) => !in_array($directory, $untraced, true));
        allow($php->ini(any()))->toReturnUsing(fn(string $name) => $ini[$name] ?? '');
        allow($php->turbocovProblem())->toReturn($turbocovProblem);
        allow($php->turbocovTakes(any()))->toReturnUsing(fn(string $path) => !in_array($path, $missing, true));
        allow($php->turbocovCollects(any()))->toReturnUsing(fn(string $directory) => !in_array($directory, $uncollected, true));
    };

    context('in this process', function () use ($runtime) {

        it('collects with PCOV when nothing is named and PCOV is enabled', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Pcov, CoverageAdapter::Xdebug], enabled: [CoverageAdapter::Pcov, CoverageAdapter::Xdebug]);

            expect((new CoverageEngines(null, $php, 'vendor/bin/phpspec run --coverage'))->inThisProcess(['src']))->toBe(CoverageAdapter::Pcov);
        });

        it('collects with Xdebug when nothing is named and only Xdebug is enabled', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Pcov, CoverageAdapter::Xdebug], enabled: [CoverageAdapter::Xdebug]);

            expect((new CoverageEngines(null, $php, 'vendor/bin/phpspec run --coverage'))->inThisProcess(['src']))->toBe(CoverageAdapter::Xdebug);
        });

        it('collects with the engine the config names, whatever else is enabled', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Pcov, CoverageAdapter::Xdebug], enabled: [CoverageAdapter::Pcov, CoverageAdapter::Xdebug]);

            expect((new CoverageEngines(CoverageAdapter::Xdebug, $php, 'vendor/bin/phpspec run --coverage'))->inThisProcess(['src']))->toBe(CoverageAdapter::Xdebug);
        });

        it('refuses naming the engines it takes when nothing is named and none is enabled, with the command under the loaded one', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Xdebug]);

            $refusal = (new CoverageEngines(null, $php, 'vendor/bin/phpspec run --coverage'))->inThisProcess(['src']);

            expect($refusal)->toBeAnInstanceOf(CoverageRefusal::class);
            expect($refusal->reason)->toBe('Code coverage requires PCOV, Xdebug in coverage mode, or turbocov');
            expect($refusal->remedy)->toBe('XDEBUG_MODE=coverage vendor/bin/phpspec run --coverage');
        });

        it('prefers the command under PCOV when both are loaded and neither is enabled', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Pcov, CoverageAdapter::Xdebug]);

            expect((new CoverageEngines(null, $php, 'vendor/bin/phpspec run --coverage'))->inThisProcess(['src'])->remedy)->toBe('php -d pcov.enabled=1 vendor/bin/phpspec run --coverage');
        });

        it('has no command to offer when no engine is loaded', function (PhpRuntime $php) use ($runtime) {
            $runtime($php);

            $refusal = (new CoverageEngines(null, $php, 'vendor/bin/phpspec run --coverage'))->inThisProcess(['src']);

            expect($refusal->reason)->toBe('Code coverage requires PCOV, Xdebug in coverage mode, or turbocov');
            expect($refusal->remedy)->toBeNull();
        });

        it('refuses for the named engine when it is loaded but not enabled, with the command under it', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Pcov, CoverageAdapter::Xdebug], enabled: [CoverageAdapter::Xdebug]);

            $refusal = (new CoverageEngines(CoverageAdapter::Pcov, $php, 'vendor/bin/phpspec run --coverage'))->inThisProcess(['src']);

            expect($refusal->reason)->toBe('Code coverage requires PCOV enabled');
            expect($refusal->remedy)->toBe('php -d pcov.enabled=1 vendor/bin/phpspec run --coverage');
        });

        it('refuses for the named engine with no command when it is not loaded', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Pcov], enabled: [CoverageAdapter::Pcov]);

            $refusal = (new CoverageEngines(CoverageAdapter::Xdebug, $php, 'vendor/bin/phpspec run --coverage'))->inThisProcess(['src']);

            expect($refusal->reason)->toBe('Code coverage requires Xdebug with coverage mode enabled');
            expect($refusal->remedy)->toBeNull();
        });

        it('refuses PCOV when a directory the run reports on is outside what PCOV traces, naming the ways past it', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Pcov, CoverageAdapter::Xdebug], enabled: [CoverageAdapter::Pcov], pcovDirectory: 'src', untraced: ['lib']);

            $refusal = (new CoverageEngines(null, $php, 'vendor/bin/phpspec run --coverage'))->inThisProcess(['lib']);

            expect($refusal->reason)->toBe('PCOV traces src, not lib');
            expect($refusal->remedy)->toBe('php -d pcov.enabled=1 -d pcov.directory=lib vendor/bin/phpspec run --coverage');
            expect($refusal->options)->toBe([
                'Set pcov.directory=lib in php.ini to trace it in every run.',
                'Set coverage_adapter: xdebug in the config to collect with Xdebug.',
            ]);
        });

        it('says how to run phpspec again under PCOV tracing what the run reports on, when it knows the command it was started by', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Pcov], enabled: [CoverageAdapter::Pcov], pcovDirectory: 'src', untraced: ['lib']);

            $started = new CoverageEngines(null, $php, 'vendor/bin/phpspec run --coverage', ['vendor/bin/phpspec', 'run', '--coverage']);
            $unknown = new CoverageEngines(null, $php, 'vendor/bin/phpspec run --coverage');

            expect($started->inThisProcess(['./src', 'lib'])->restart)->toBe(['-d', 'pcov.enabled=1', '-d', 'pcov.directory=.', 'vendor/bin/phpspec', 'run', '--coverage']);
            expect($unknown->inThisProcess(['./src', 'lib'])->restart)->toBe([]);
        });

        it('offers Xdebug as a way past only when Xdebug is loaded', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Pcov], enabled: [CoverageAdapter::Pcov], untraced: ['lib']);

            expect((new CoverageEngines(null, $php, 'vendor/bin/phpspec run --coverage'))->inThisProcess(['lib'])->options)->toBe([
                'Set pcov.directory=lib in php.ini to trace it in every run.',
            ]);
        });

        it('names the directory that holds every reported one when several are outside', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Pcov], enabled: [CoverageAdapter::Pcov], untraced: ['lib/one', 'lib/two']);

            $refusal = (new CoverageEngines(null, $php, 'vendor/bin/phpspec run --coverage'))->inThisProcess(['lib/one', 'lib/two']);

            expect($refusal->reason)->toBe('PCOV traces src, not lib/one or lib/two');
            expect($refusal->remedy)->toBe('php -d pcov.enabled=1 -d pcov.directory=lib vendor/bin/phpspec run --coverage');
        });

        it('names the project root when the reported directories share nothing closer', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Pcov], enabled: [CoverageAdapter::Pcov], untraced: ['lib']);

            expect((new CoverageEngines(null, $php, 'vendor/bin/phpspec run --coverage'))->inThisProcess(['./src', 'lib'])->remedy)->toBe('php -d pcov.enabled=1 -d pcov.directory=. vendor/bin/phpspec run --coverage');
        });

        it('collects with turbocov when nothing is named and it is the engine that is enabled', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Turbocov], enabled: [CoverageAdapter::Turbocov]);

            expect((new CoverageEngines(null, $php, 'vendor/bin/phpspec run --coverage'))->inThisProcess(['src']))->toBe(CoverageAdapter::Turbocov);
        });

        it('takes PCOV or Xdebug before turbocov when more than one is enabled', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: CoverageAdapter::cases(), enabled: [CoverageAdapter::Xdebug, CoverageAdapter::Turbocov]);

            expect((new CoverageEngines(null, $php, 'vendor/bin/phpspec run --coverage'))->inThisProcess(['src']))->toBe(CoverageAdapter::Xdebug);
        });

        it('refuses turbocov that was not told what to collect, naming the ways past it', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Turbocov], enabled: [CoverageAdapter::Turbocov], uncollected: ['src', 'lib']);
            $paths = 'src' . PATH_SEPARATOR . 'lib';

            $refusal = (new CoverageEngines(null, $php, 'vendor/bin/phpspec run --coverage'))->inThisProcess(['src', 'lib']);

            expect($refusal->reason)->toBe('turbocov.collect_paths is not set');
            expect($refusal->remedy)->toBe(sprintf('php -d turbocov.collect_paths=%s vendor/bin/phpspec run --coverage', $paths));
            expect($refusal->options)->toBe([sprintf('Set turbocov.collect_paths=%s in php.ini to collect it in every run.', $paths)]);
        });

        it('refuses turbocov told to collect less than the run reports on, naming what it misses', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Turbocov], enabled: [CoverageAdapter::Turbocov], ini: ['turbocov.collect_paths' => 'src'], uncollected: ['lib', 'app']);

            $refusal = (new CoverageEngines(null, $php, 'vendor/bin/phpspec run --coverage'))->inThisProcess(['src', 'lib', 'app']);

            expect($refusal->reason)->toBe('turbocov collects src, not lib or app');
            expect($refusal->remedy)->toBe(sprintf('php -d turbocov.collect_paths=%s vendor/bin/phpspec run --coverage', implode(PATH_SEPARATOR, ['src', 'lib', 'app'])));
        });

        it('says how to run phpspec again with turbocov collecting what the run reports on, when it knows the command it was started by', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Turbocov], enabled: [CoverageAdapter::Turbocov], uncollected: ['src', 'lib']);

            $started = new CoverageEngines(null, $php, 'vendor/bin/phpspec run --coverage', ['vendor/bin/phpspec', 'run', '--coverage']);
            $unknown = new CoverageEngines(null, $php, 'vendor/bin/phpspec run --coverage');

            expect($started->inThisProcess(['src', 'lib'])->restart)->toBe(['-d', 'turbocov.collect_paths=src' . PATH_SEPARATOR . 'lib', 'vendor/bin/phpspec', 'run', '--coverage']);
            expect($unknown->inThisProcess(['src', 'lib'])->restart)->toBe([]);
        });

        it('tells turbocov of the directories that are there only, which is all it takes', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Turbocov], enabled: [CoverageAdapter::Turbocov], missing: ['lib'], uncollected: ['src', 'lib']);

            $refusal = (new CoverageEngines(null, $php, 'vendor/bin/phpspec run --coverage'))->inThisProcess(['src', 'lib']);

            expect($refusal->remedy)->toBe('php -d turbocov.collect_paths=src vendor/bin/phpspec run --coverage');
        });

        it('has turbocov collect the working directory when no directory the run reports on is there yet', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Turbocov], enabled: [CoverageAdapter::Turbocov], missing: ['src'], uncollected: ['src', '.']);

            $refusal = (new CoverageEngines(null, $php, 'vendor/bin/phpspec run --coverage'))->inThisProcess(['src']);

            expect($refusal->remedy)->toBe('php -d turbocov.collect_paths=. vendor/bin/phpspec run --coverage');
        });

        it('collects with turbocov whatever it misses of directories that are not there', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Turbocov], enabled: [CoverageAdapter::Turbocov], ini: ['turbocov.collect_paths' => 'src'], missing: ['lib'], uncollected: ['lib']);

            expect((new CoverageEngines(null, $php, 'vendor/bin/phpspec run --coverage'))->inThisProcess(['src', 'lib']))->toBe(CoverageAdapter::Turbocov);
        });

        it('refuses in the words of turbocov when it collects what the run reports on and still cannot', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Turbocov], enabled: [CoverageAdapter::Turbocov], ini: ['turbocov.collect_paths' => 'src'], turbocovProblem: 'the optimizer of OPcache is on. Set opcache.optimization_level=0');

            $refusal = (new CoverageEngines(null, $php, 'vendor/bin/phpspec run --coverage', ['vendor/bin/phpspec', 'run', '--coverage']))->inThisProcess(['src']);

            expect($refusal->reason)->toBe('turbocov cannot collect coverage: the optimizer of OPcache is on. Set opcache.optimization_level=0');
            expect($refusal->remedy)->toBeNull();
            expect($refusal->restart)->toBe([]);
        });

        it('refuses the named turbocov in its own words beside an engine it cannot collect with', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: CoverageAdapter::cases(), enabled: [CoverageAdapter::Xdebug], turbocovProblem: 'the Xdebug extension is loaded. Do not load it together with turbocov');

            $refusal = (new CoverageEngines(CoverageAdapter::Turbocov, $php, 'vendor/bin/phpspec run --coverage', ['vendor/bin/phpspec', 'run', '--coverage']))->inThisProcess(['src']);

            expect($refusal->reason)->toBe('turbocov cannot collect coverage: the Xdebug extension is loaded. Do not load it together with turbocov');
            expect($refusal->remedy)->toBeNull();
            expect($refusal->restart)->toBe([]);
        });

        it('refuses the named turbocov that is switched off, with the command that switches it on', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Turbocov]);

            $refusal = (new CoverageEngines(CoverageAdapter::Turbocov, $php, 'vendor/bin/phpspec run --coverage'))->inThisProcess(['src']);

            expect($refusal->reason)->toBe('Code coverage requires turbocov enabled');
            expect($refusal->remedy)->toBe('php -d turbocov.enabled=1 vendor/bin/phpspec run --coverage');
        });

        it('refuses the named turbocov with no command when it is not loaded', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Xdebug], enabled: [CoverageAdapter::Xdebug]);

            $refusal = (new CoverageEngines(CoverageAdapter::Turbocov, $php, 'vendor/bin/phpspec run --coverage'))->inThisProcess(['src']);

            expect($refusal->reason)->toBe('Code coverage requires turbocov enabled');
            expect($refusal->remedy)->toBeNull();
        });

    });

    context('for the processes it starts', function () use ($runtime) {

        it('names the engine a child collects with: the named one, else the first loaded', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, loaded: [CoverageAdapter::Pcov, CoverageAdapter::Xdebug]);

            expect((new CoverageEngines(CoverageAdapter::Xdebug, $php, ''))->forChildren())->toBe(CoverageAdapter::Xdebug);
            expect((new CoverageEngines(null, $php, ''))->forChildren())->toBe(CoverageAdapter::Pcov);
        });

        it('names no engine for a child when none is loaded', function (PhpRuntime $php) use ($runtime) {
            $runtime($php);

            expect((new CoverageEngines(null, $php, ''))->forChildren())->toBeNull();
        });

        it('switches every engine off in a child that collects nothing', function (PhpRuntime $php) use ($runtime) {
            $runtime($php);

            expect((new CoverageEngines(null, $php, ''))->switches(null))->toBe(['-d', 'pcov.enabled=0', '-d', 'xdebug.mode=off', '-d', 'turbocov.enabled=0']);
        });

        it('switches the engine on, and the other off, in a child that collects', function (PhpRuntime $php) use ($runtime) {
            $runtime($php);

            expect((new CoverageEngines(null, $php, ''))->switches(CoverageAdapter::Xdebug))->toBe(['-d', 'xdebug.mode=coverage', '-d', 'pcov.enabled=0']);
        });

        it('carries the PCOV directory and exclusions this process was given to a child collecting with PCOV', function (PhpRuntime $php) {
            allow($php->ini('pcov.directory'))->toReturn('lib');
            allow($php->ini('pcov.exclude'))->toReturn('~vendor~');

            expect((new CoverageEngines(null, $php, ''))->switches(CoverageAdapter::Pcov))->toBe([
                '-d', 'pcov.enabled=1', '-d', 'xdebug.mode=off', '-d', 'pcov.directory=lib', '-d', 'pcov.exclude=~vendor~',
            ]);
        });

        it('carries what turbocov was told to collect and to leave out to a child collecting with turbocov', function (PhpRuntime $php) use ($runtime) {
            $runtime($php, ini: ['turbocov.collect_paths' => 'src:lib', 'turbocov.exclude_paths' => 'src/Generated', 'turbocov.exclude_pattern' => '~Test\\.php$~']);

            expect((new CoverageEngines(null, $php, ''))->switches(CoverageAdapter::Turbocov))->toBe([
                '-d', 'turbocov.enabled=1', '-d', 'turbocov.collect_paths=src:lib', '-d', 'turbocov.exclude_paths=src/Generated', '-d', 'turbocov.exclude_pattern=~Test\\.php$~',
            ]);
        });

    });

});
