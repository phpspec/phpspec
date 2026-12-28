<?php

use PhpSpec\Coverage\Branches;
use PhpSpec\Coverage\CoverageDriver;
use PhpSpec\Coverage\Exclusions;
use PhpSpec\Coverage\JsonReportBuilder;
use PhpSpec\Coverage\PerExampleCollector;
use PhpSpec\Filesystem;

describe(JsonReportBuilder::class, function () {

    beforeEach(function (CoverageDriver $driver) {
        allow($driver->start());
        allow($driver->stop())->toReturn([
            '/project/src/App/Calculator.php' => [12 => 1, 13 => -1],
            '/project/spec/App/Calculator.spec.php' => [5 => 1],
            '/project/vendor/lib/functions.php' => [3 => 1],
        ]);

        $this->collector = new PerExampleCollector($driver);
        $this->collector->beginSpec('spec/App/Calculator.spec.php');
        $this->collector->pushContext('Calculator');
        $this->collector->beginExample();
        $this->collector->endExample('adds two numbers');
    });

    it('leaves out what the exclusions leave out, and a method none of whose lines are left', function (CoverageDriver $driver, Filesystem $filesystem) {
        $source = "<?php\nnamespace App;\nclass Calculator\n{\n    public function add(int \$a, int \$b): int\n    {\n        return \$a + \$b;\n    }\n    public function sub(int \$a, int \$b): int\n    {\n        return \$a - \$b;\n    }\n}\n";
        allow($driver->start());
        allow($driver->stop())->toReturn(['/project/src/App/Calculator.php' => [7 => 1, 11 => -1]]);
        $collector = new PerExampleCollector($driver);
        $collector->beginSpec('spec/App/Calculator.spec.php');
        $collector->beginExample();
        $collector->endExample('adds');
        allow($filesystem->exists(any()))->toReturn(true);
        allow($filesystem->read(any()))->toReturn($source);

        $report = (new JsonReportBuilder($filesystem, new Exclusions(['App\\Calculator::sub'], $filesystem, '/project')))->build($collector, ['/project/src'], '/project');
        $sources = iterator_to_array($report['sources']);

        expect($sources['src/App/Calculator.php']['lines'])->toBe([7 => ['spec/App/Calculator.spec.php::adds']])
            ->and($sources['src/App/Calculator.php']['executable'])->toBe([7])
            ->and(array_keys($sources['src/App/Calculator.php']['methods']))->toBe(['add']);
    });

    it('reads each source only as the report asks for it, so it never holds the whole report', function (Filesystem $filesystem) {
        $read = [];
        allow($filesystem->read(any()))->toReturnUsing(function (string $path) use (&$read): string {
            $read[] = $path;

            return 'source';
        });

        $report = (new JsonReportBuilder($filesystem))->build($this->collector, ['/project/src'], '/project');

        expect($read)->not()->toContain('/project/src/App/Calculator.php');

        iterator_to_array($report['sources']);

        expect($read)->toContain('/project/src/App/Calculator.php');
    });

    it('keeps only sources under the src path, relative to the project root, with checksums', function (Filesystem $filesystem) {
        allow($filesystem->read(any()))->toReturnUsing(
            fn(string $path) => $path === '/project/src/App/Calculator.php' ? 'source code' : 'other',
        );
        $builder = new JsonReportBuilder($filesystem);

        $report = $builder->build($this->collector, ['/project/src'], '/project');
        $sources = iterator_to_array($report['sources']);

        expect($sources)->toBe([
            'src/App/Calculator.php' => [
                'checksum' => md5('source code'),
                'lines' => [
                    12 => ['spec/App/Calculator.spec.php::Calculator > adds two numbers'],
                ],
                // What there was to run, as against what ran: line 13 was
                // executable and nothing reached it, which is precisely what a
                // reader of the artifact could not tell before.
                'executable' => [12, 13],
                'methods' => [],
            ],
        ]);
    });

    it('tells how many of the branches that start on each line of a source ran, when it is given them', function (Filesystem $filesystem) {
        $source = "<?php\nnamespace App;\nclass Calculator\n{\n    public function sub(int \$a, int \$b): int\n    {\n        return \$a - \$b;\n    }\n    public function sign(int \$a): int\n    {\n        \$b = \$a;\n        return \$b < 0 ? -1 : 1;\n    }\n}\n";
        allow($filesystem->exists(any()))->toReturn(true);
        allow($filesystem->read(any()))->toReturn($source);
        $branches = new Branches();
        $branches->saw('/project/src/App/Calculator.php', 'App\\Calculator::sign', [[11, 11], [12, 12], [12, 12], [12, 12]], [1, 2]);
        $branches->saw('/project/src/App/Calculator.php', 'App\\Calculator::sub', [[7, 7]], [0]);
        $branches->saw('/project/src/App/Unrun.php', 'App\\Unrun::all', [[5, 5]], []);

        $report = (new JsonReportBuilder($filesystem, new Exclusions(['App\\Calculator::sub'], $filesystem, '/project')))->build($this->collector, ['/project/src'], '/project', $branches);
        $sources = iterator_to_array($report['sources']);

        expect(array_keys($sources))->toBe(['src/App/Calculator.php'])
            ->and($sources['src/App/Calculator.php']['branches'])->toBe([
                11 => ['covered' => 0, 'total' => 1],
                12 => ['covered' => 2, 'total' => 3],
            ]);
    });

    it('keeps the sources under every source directory it is given', function (Filesystem $filesystem) {
        allow($filesystem->read(any()))->toReturn('source code');

        $report = (new JsonReportBuilder($filesystem))->build($this->collector, ['/project/src', '/project/vendor/lib'], '/project');
        $sources = iterator_to_array($report['sources']);

        expect(array_keys($sources))->toBe(['src/App/Calculator.php', 'vendor/lib/functions.php']);
    });

    // A mutation testing tool mutates one method and re-runs the examples that
    // covered it, so it has to know where that method starts and stops.
    it('says which lines each method of a source spans', function (Filesystem $filesystem) {
        allow($filesystem->read(any()))->toReturn("<?php\n\nclass Calculator\n{\n    public function add(int \$a, int \$b): int\n    {\n        return \$a + \$b;\n    }\n}\n");
        $builder = new JsonReportBuilder($filesystem);

        $report = $builder->build($this->collector, ['/project/src'], '/project');
        $sources = iterator_to_array($report['sources']);

        expect($sources['src/App/Calculator.php']['methods'])->toBe([
            'add' => ['start' => 5, 'end' => 8],
        ]);
    });

    it('handles Windows-style backslash paths', function (CoverageDriver $winDriver, Filesystem $filesystem) {
        allow($winDriver->start());
        allow($winDriver->stop())->toReturn([
            'C:\\project\\src\\App\\Calculator.php' => [12 => 1],
        ]);
        allow($filesystem->read(any()))->toReturn('code');
        $collector = new PerExampleCollector($winDriver);
        $collector->beginSpec('spec\\App\\Calculator.spec.php');
        $collector->beginExample();
        $collector->endExample('adds');
        $builder = new JsonReportBuilder($filesystem);

        $report = $builder->build($collector, ['C:\\project\\src'], 'C:\\project');
        $sources = iterator_to_array($report['sources']);

        expect($sources)->toHaveKey('src/App/Calculator.php')
            ->and($report['tests'])->toHaveKey('spec/App/Calculator.spec.php::adds');
    });

    it('adds a checksum of each spec file to the test metadata', function (Filesystem $filesystem) {
        allow($filesystem->read(any()))->toReturnUsing(
            fn(string $path) => $path === 'spec/App/Calculator.spec.php' ? 'spec code' : 'other',
        );
        $builder = new JsonReportBuilder($filesystem);

        $report = $builder->build($this->collector, ['/project/src'], '/project');
        $sources = iterator_to_array($report['sources']);

        $test = $report['tests']['spec/App/Calculator.spec.php::Calculator > adds two numbers'];
        expect($test['spec_file'])->toBe('spec/App/Calculator.spec.php')
            ->and($test['spec_checksum'])->toBe(md5('spec code'))
            ->and($test['time'])->toBeGreaterThan(0)
            ->and($test['memory'])->toBeGreaterThan(0);
    });
});
