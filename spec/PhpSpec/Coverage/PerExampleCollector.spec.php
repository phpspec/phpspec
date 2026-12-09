<?php

use PhpSpec\Coverage\BranchDriver;
use PhpSpec\Coverage\Branches;
use PhpSpec\Coverage\CompilingDriver;
use PhpSpec\Coverage\CoverageDriver;
use PhpSpec\Coverage\PerExampleCollector;
use PhpSpec\Coverage\SourceFiles;
use PhpSpec\Filesystem;
use PhpSpec\ProjectRoot;

describe(PerExampleCollector::class, function () {

    it('attributes executed lines to the running example', function (CoverageDriver $driver) {
        allow($driver->start());
        allow($driver->stop())->toReturn([
            '/project/src/App/Calculator.php' => [12 => 1, 13 => -1, 14 => -2],
        ]);
        $collector = new PerExampleCollector($driver);

        $collector->beginSpec('spec/App/Calculator.spec.php');
        $collector->pushContext('Calculator');
        $collector->beginExample();
        $collector->endExample('adds two numbers');

        expect($collector->coveredFiles())->toBe(['/project/src/App/Calculator.php']);
        expect($collector->linesOf('/project/src/App/Calculator.php'))->toBe([
            12 => ['spec/App/Calculator.spec.php::Calculator > adds two numbers'],
        ]);
    });

    it('records timing, peak memory and spec file per test', function (CoverageDriver $driver) {
        allow($driver->start());
        allow($driver->stop())->toReturn([]);
        $collector = new PerExampleCollector($driver);

        $collector->beginSpec('spec/App/Calculator.spec.php');
        $collector->pushContext('Calculator');
        $collector->beginExample();
        str_repeat('x', 1000);
        $collector->endExample('adds two numbers');

        $tests = $collector->getTests();
        $test = $tests['spec/App/Calculator.spec.php::Calculator > adds two numbers'];
        expect($test['time'])->toBeGreaterThan(0);
        expect($test['memory'])->toBeGreaterThan(0);
        expect($test['spec_file'])->toBe('spec/App/Calculator.spec.php');
    });

    it('merges each cycle into an aggregate usable by the other reports', function (CoverageDriver $driver) {
        allow($driver->start());
        allow($driver->stop())->toReturnUsing(function () {
            static $cycle = 0;
            $cycle++;
            return $cycle === 1
                ? ['/project/src/App/Calculator.php' => [12 => 1, 13 => -1, 14 => -2]]
                : ['/project/src/App/Calculator.php' => [12 => -1, 13 => 1, 14 => -2]];
        });
        $collector = new PerExampleCollector($driver);
        $collector->beginSpec('spec/App/Calculator.spec.php');

        $collector->beginExample();
        $collector->endExample('adds');
        $collector->beginExample();
        $collector->endExample('subtracts');

        expect($collector->getAggregate())->toBe([
            '/project/src/App/Calculator.php' => [12 => 1, 13 => 1, 14 => -2],
        ]);
    });

    it('pauses after each example when crediting none, and collects once when it finishes', function (CoverageDriver $driver) {
        allow($driver->start());
        allow($driver->pause());
        allow($driver->stop())->toReturn(['/project/src/App/Calculator.php' => [12 => 1, 13 => -1]]);
        $collector = new PerExampleCollector($driver, crediting: false);

        $collector->beginSpec('spec/App/Calculator.spec.php');
        $collector->beginExample();
        $collector->endExample('adds');
        $collector->beginExample();
        $collector->endExample('subtracts');
        $collector->finish();
        $collector->finish();

        expect($driver->pause())->toHaveBeenCalled()->twice();
        expect($driver->stop())->toHaveBeenCalled()->once();
        expect($collector->getAggregate())->toBe(['/project/src/App/Calculator.php' => [12 => 1, 13 => -1]]);
        expect($collector->coveredFiles())->toBe([]);
        expect($collector->getTests())->toBe([]);
    });

    it('counts an example run inside another as part of the outer one', function (CoverageDriver $driver) {
        allow($driver->start());
        allow($driver->stop())->toReturn(['/project/src/App/Calculator.php' => [12 => 1]]);
        $collector = new PerExampleCollector($driver);

        $collector->beginSpec('spec/App/Calculator.spec.php');
        $collector->pushContext('Calculator');
        $collector->beginExample();
        $collector->beginSpec('/tmp/Inner.spec.php');
        $collector->pushContext('Inner');
        $collector->beginExample();
        $collector->endExample('runs inside');
        $collector->popContext();
        $collector->endExample('runs a spec');

        expect($driver->start())->toHaveBeenCalled()->once();
        expect($driver->stop())->toHaveBeenCalled()->once();
        expect(array_keys($collector->getTests()))->toBe(['spec/App/Calculator.spec.php::Calculator > runs a spec']);
    });

    it('keeps each line at the most any example made of it: run, then code, then no code', function (CoverageDriver $driver) {
        allow($driver->start());
        allow($driver->stop())->toReturnUsing(function () {
            static $cycle = 0;
            $cycle++;

            return [
                1 => ['/project/src/App/Calculator.php' => [12 => -1, 13 => -2, 14 => 1, 15 => -2]],
                2 => ['/project/src/App/Calculator.php' => [12 => 1, 13 => -1, 14 => -1, 16 => -1], '/project/src/App/Other.php' => [3 => 1]],
                3 => ['/project/src/App/Calculator.php' => [12 => -1, 13 => -2, 15 => -2, 17 => 1]],
            ][$cycle];
        });
        $collector = new PerExampleCollector($driver);
        $collector->beginSpec('spec/App/Calculator.spec.php');

        foreach (['adds', 'subtracts', 'divides'] as $title) {
            $collector->beginExample();
            $collector->endExample($title);
        }

        expect($collector->getAggregate())->toBe([
            '/project/src/App/Calculator.php' => [12 => 1, 13 => -1, 14 => 1, 15 => -2, 16 => -1, 17 => 1],
            '/project/src/App/Other.php' => [3 => 1],
        ]);
        expect($collector->linesOf('/project/src/App/Calculator.php'))->toBe([
            14 => ['spec/App/Calculator.spec.php::adds'],
            12 => ['spec/App/Calculator.spec.php::subtracts'],
            17 => ['spec/App/Calculator.spec.php::divides'],
        ]);
    });

    it('normalises away a leading ./ from the spec path in test identifiers', function (CoverageDriver $driver) {
        allow($driver->start());
        allow($driver->stop())->toReturn(['/project/src/App/Calculator.php' => [12 => 1]]);
        $collector = new PerExampleCollector($driver);

        $collector->beginSpec('./spec/App/Calculator.spec.php');
        $collector->beginExample();
        $collector->endExample('adds');

        expect($collector->linesOf('/project/src/App/Calculator.php')[12])->toBe([
            'spec/App/Calculator.spec.php::adds',
        ]);
        expect($collector->getTests()['spec/App/Calculator.spec.php::adds']['spec_file'])
            ->toBe('spec/App/Calculator.spec.php');
    });

    it('attributes a line to every example that executes it, without duplicates', function (CoverageDriver $driver) {
        allow($driver->start());
        allow($driver->stop())->toReturn(['/project/src/App/Calculator.php' => [12 => 1]]);
        $collector = new PerExampleCollector($driver);
        $collector->beginSpec('spec/App/Calculator.spec.php');

        $collector->beginExample();
        $collector->endExample('adds');
        $collector->beginExample();
        $collector->endExample('adds');
        $collector->beginExample();
        $collector->endExample('subtracts');

        expect($collector->linesOf('/project/src/App/Calculator.php')[12])->toBe([
            'spec/App/Calculator.spec.php::adds',
            'spec/App/Calculator.spec.php::subtracts',
        ]);
    });

    it('exports each line by the place of its tests in the test list, not by their names', function (CoverageDriver $driver) {
        allow($driver->start());
        allow($driver->stop())->toReturn(['/project/src/App/Calculator.php' => [12 => 1]]);
        $collector = new PerExampleCollector($driver);
        $collector->beginSpec('spec/App/Calculator.spec.php');

        $collector->beginExample();
        $collector->endExample('adds');
        $collector->beginExample();
        $collector->endExample('subtracts');

        $state = $collector->toArray();
        expect(array_keys($state['tests']))->toBe(['spec/App/Calculator.spec.php::adds', 'spec/App/Calculator.spec.php::subtracts']);
        expect($state['lines'])->toBe(['/project/src/App/Calculator.php' => [12 => base64_encode(pack('V*', 0, 1))]]);
    });

    it('takes a test numbered past a byte from another process, and reads it back by name', function (CoverageDriver $driver) {
        $names = array_map(static fn(int $number): string => "spec/A.spec.php::test {$number}", range(0, 299));
        $tests = array_fill_keys($names, ['time' => 0.1, 'memory' => 1, 'spec_file' => 'spec/A.spec.php']);
        $collector = new PerExampleCollector($driver);

        $collector->applyState(['tests' => $tests, 'lines' => ['/project/src/A.php' => [7 => base64_encode(pack('V*', 299, 256, 3))]], 'aggregate' => []]);

        expect($collector->linesOf('/project/src/A.php'))->toBe([7 => ['spec/A.spec.php::test 299', 'spec/A.spec.php::test 256', 'spec/A.spec.php::test 3']]);
    });

    it('adds a test named again to a line whose other tests only look like it, byte by byte', function (CoverageDriver $driver) {
        $names = array_map(static fn(int $number): string => "spec/A.spec.php::test {$number}", range(0, 256));
        $tests = array_fill_keys($names, ['time' => 0.1, 'memory' => 1, 'spec_file' => 'spec/A.spec.php']);
        $collector = new PerExampleCollector($driver);

        $collector->applyState(['tests' => $tests, 'lines' => ['/project/src/A.php' => [7 => base64_encode(pack('V*', 0, 1))]], 'aggregate' => []]);
        $collector->applyState(['tests' => ['spec/A.spec.php::test 256' => $tests['spec/A.spec.php::test 256']], 'lines' => ['/project/src/A.php' => [7 => base64_encode(pack('V*', 0))]], 'aggregate' => []]);

        expect($collector->linesOf('/project/src/A.php')[7])->toBe(['spec/A.spec.php::test 0', 'spec/A.spec.php::test 1', 'spec/A.spec.php::test 256']);
    });

    it('tells the branches its driver recorded, with those another process hands over', function (BranchDriver $driver, BranchDriver $workerDriver) {
        $own = new Branches();
        $own->saw('/project/src/Gate.php', 'Gate::answer', [[9, 9], [9, 9]], [0]);
        $theirs = new Branches();
        $theirs->saw('/project/src/Gate.php', 'Gate::answer', [[9, 9], [9, 9]], [1]);
        allow($driver->branches())->toReturn($own);
        allow($workerDriver->branches())->toReturn($theirs);
        $collector = new PerExampleCollector($driver);

        $collector->applyState(json_decode((string) json_encode((new PerExampleCollector($workerDriver))->toArray()), true));

        expect($collector->branches()?->byLine())->toBe(['/project/src/Gate.php' => [9 => [2, 2]]]);
    });

    it('has no branches to tell of, nor to hand over, when its driver records lines only', function (CoverageDriver $driver) {
        $collector = new PerExampleCollector($driver);

        expect($collector->branches())->toBeNull();
        expect(array_keys($collector->toArray()))->toBe(['tests', 'lines', 'aggregate']);
    });

    it('has none either when its driver could record branches and its engine is not recording them', function (BranchDriver $driver) {
        allow($driver->branches())->toReturn(null);

        expect((new PerExampleCollector($driver))->branches())->toBeNull();
    });

    it('counts the source files nothing was recorded of as code that did not run, when its driver can tell what there is to run in them', function (CompilingDriver $driver, Filesystem $fs) {
        allow($driver->start());
        allow($driver->stop())->toReturn(['/app/src/Gate.php' => [9 => 1]]);
        allow($driver->compile(['/app/src/Bell.php']))->toReturn(['/app/src/Bell.php' => [9 => -1, 10 => -1]]);
        allow($fs->isDir(any()))->toReturnUsing(static fn(string $path): bool => $path === '/app/src');
        allow($fs->scandir('/app/src'))->toReturn(['.', '..', 'Gate.php', 'Bell.php']);
        $collector = new PerExampleCollector($driver);
        $collector->beginSpec('spec/Gate.spec.php');
        $collector->beginExample();
        $collector->endExample('opens');

        $collector->accountFor(new SourceFiles($fs, ['/app/src'], ProjectRoot::at('/app')));

        expect($collector->getAggregate())->toBe(['/app/src/Gate.php' => [9 => 1], '/app/src/Bell.php' => [9 => -1, 10 => -1]]);
        expect($collector->coveredFiles())->toBe(['/app/src/Gate.php']);
    });

    it('looks for no such file when its driver cannot', function (CoverageDriver $driver, Filesystem $fs) {
        allow($fs->isDir(any()))->toReturnUsing(static function (): never {
            throw new LogicException('The source directories were read.');
        });
        $collector = new PerExampleCollector($driver);

        $collector->accountFor(new SourceFiles($fs, ['/app/src'], ProjectRoot::at('/app')));

        expect($collector->getAggregate())->toBe([]);
    });

    it('exports its state and merges state from another collector', function (CoverageDriver $driver, CoverageDriver $otherDriver) {
        allow($driver->start());
        allow($driver->stop())->toReturn(['/project/src/App/Calculator.php' => [12 => 1, 13 => -1]]);
        $collector = new PerExampleCollector($driver);
        $collector->beginSpec('spec/App/Calculator.spec.php');
        $collector->beginExample();
        $collector->endExample('adds');

        allow($otherDriver->start());

        allow($otherDriver->stop())->toReturn(['/project/src/App/Calculator.php' => [12 => 1, 13 => 1]]);
        $other = new PerExampleCollector($otherDriver);
        $other->beginSpec('spec/App/Greeter.spec.php');
        $other->beginExample();
        $other->endExample('greets');

        $collector->applyState($other->toArray());

        expect($collector->linesOf('/project/src/App/Calculator.php')[12])->toBe([
            'spec/App/Calculator.spec.php::adds',
            'spec/App/Greeter.spec.php::greets',
        ]);
        expect($collector->getAggregate()['/project/src/App/Calculator.php'])->toBe([12 => 1, 13 => 1]);
        expect($collector->getTests())->toHaveKey('spec/App/Greeter.spec.php::greets');
        expect($collector->getTests())->toHaveKey('spec/App/Calculator.spec.php::adds');
    });

    it('merges what another process recorded by what each of them compiled', function (CoverageDriver $driver, CoverageDriver $otherDriver) {
        $file = sys_get_temp_dir() . '/phpspec_recorded_' . uniqid() . '.php';
        file_put_contents($file, "<?php\nfunction filtered(\$id) {\n    return [\n        'id' => \$id,\n        'on' => ON,\n    ];\n}\n");

        try {
            allow($driver->start());
            allow($driver->stop())->toReturn([$file => [3 => 1, 4 => 1, 6 => 1]]);
            $collector = new PerExampleCollector($driver);
            $collector->beginSpec('spec/Filtered.spec.php');
            $collector->beginExample();
            $collector->endExample('filters');

            allow($otherDriver->start());
            allow($otherDriver->stop())->toReturn([$file => [3 => -1, 4 => -1, 5 => -1, 6 => -1]]);
            $other = new PerExampleCollector($otherDriver);
            $other->beginSpec('spec/Other.spec.php');
            $other->beginExample();
            $other->endExample('does not filter');

            $collector->applyState($other->toArray());

            expect($collector->getAggregate()[$file])->toBe([3 => 1, 4 => 1, 6 => 1, 5 => -2]);
            expect($collector->toArray()['aggregate'][$file])->toBe([3 => 1, 4 => 1, 6 => 1]);
        } finally {
            unlink($file);
        }
    });
});
