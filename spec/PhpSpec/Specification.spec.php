<?php

use PhpSpec\Coverage\CoverageDriver;
use PhpSpec\Coverage\CoverageRegistry;
use PhpSpec\Coverage\PerExampleCollector;
use PhpSpec\FilterRegistry;
use PhpSpec\Specification;
use PhpSpec\Specification\Example;
use PhpSpec\TitleFilter;

describe(Specification::class, function() {

    it("manages spec blocks", function() {
        $spec = new Specification(__FILE__);
        expect($spec->getSpecBlocks())->toHaveCount(0);

        $example = new Example("test", function() {});
        $spec->addSpecBlock($example);
        expect($spec->getSpecBlocks())->toHaveCount(1);
    });

    it("resets spec blocks", function() {
        $spec = new Specification(__FILE__);
        $example = new Example("test", function() {});
        $spec->addSpecBlock($example);
        expect($spec->getSpecBlocks())->toHaveCount(1);

        $spec->reset();
        expect($spec->getSpecBlocks())->toHaveCount(0);
    });

    it("returns the path", function() {
        $spec = new Specification('/some/path/MyClass.spec.php');
        expect($spec->getPath())->toBe('/some/path/MyClass.spec.php');
    });

    it("reports a spec file that does not parse as one errored example, so the run goes on", function() {
        $file = sys_get_temp_dir() . '/phpspec_broken_' . uniqid() . '.spec.php';
        file_put_contents($file, "<?php\ndescribe('Broken', function () {\n    it('never runs', function () {}\n});\n");

        $result = (new Specification($file))->run();
        unlink($file);

        $examples = $result->getResults();
        expect($examples)->toHaveCount(1)
            ->and($examples[0]->isError())->toBeTrue()
            ->and($examples[0]->getError()?->getType())->toBe('ParseError');
    });

    it("reports what the spec file raises as it loads on its first example", function() {
        $file = sys_get_temp_dir() . '/phpspec_loud_' . bin2hex(random_bytes(6)) . '.spec.php';
        file_put_contents($file, "<?php\ntrigger_error('the file loads', E_USER_WARNING);\ndescribe('Loud', function () {\n    it('one', fn() => expect(true)->toBeTrue());\n    it('two', fn() => expect(true)->toBeTrue());\n});\n");

        try {
            [$loud] = (new Specification($file))->run()->getResults();
        } finally {
            unlink($file);
        }

        [$one, $two] = $loud->getResults();
        expect(array_column($one->getWarnings(), 'message'))->toBe(['the file loads'])
            ->and($two->getWarnings())->toBe([]);
    });

    it("announces the spec file to the active coverage collector", function (CoverageDriver $driver) {
        allow($driver->start());
        allow($driver->stop())->toReturn([]);
        $collector = new PerExampleCollector($driver);
        $collecting = CoverageRegistry::collector();
        CoverageRegistry::activate($collector);

        $file = sys_get_temp_dir() . '/phpspec_spec_coverage_' . uniqid() . '.spec.php';
        file_put_contents($file, '<?php describe("Sample", function () { it("works", function () {}); });');

        try {
            (new Specification($file))->run();
        } finally {
            $collecting === null ? CoverageRegistry::reset() : CoverageRegistry::activate($collecting);
            unlink($file);
        }

        // Test identifiers always use forward slashes, also on Windows
        $expectedId = str_replace('\\', '/', $file) . '::Sample > works';
        expect($collector->getTests())->toHaveKey($expectedId);
    });

    it("announces its path to the active title filter so path matches keep all examples", function() {
        FilterRegistry::activate(new TitleFilter('Targeted'));

        $file = sys_get_temp_dir() . '/phpspec_Targeted_' . uniqid() . '.spec.php';
        file_put_contents($file, '<?php describe("Sample", function () { it("unrelated title", function () {}); });');

        try {
            $result = (new Specification($file))->run();
        } finally {
            FilterRegistry::reset();
            unlink($file);
        }

        expect($result->getResults()[0]->getResults())->toHaveCount(1);
    });

    // A file may subscribe anything while it runs; the boundary puts the list
    // back, so one file's leak cannot evaluate another file's matches.
    it("forgets subscribers a spec file leaked once it has run", function () {
        $dir = sys_get_temp_dir() . '/phpspec_leak_' . getmypid();
        @mkdir($dir);
        $file = $dir . '/Leaky.spec.php';
        file_put_contents($file, '<?php
describe("Leaky", function () {
    it("plants a subscriber", function () {
        \PhpSpec\EventDispatcher\DispatcherRegistry::dispatcher()->addSubscriber(new \PhpSpec\Attachments());
        expect(true)->toBeTrue();
    });
});');

        $dispatcher = PhpSpec\EventDispatcher\DispatcherRegistry::dispatcher();
        $before = $dispatcher->snapshot();

        try {
            (new Specification($file))->run();

            expect($dispatcher->snapshot())->toBe($before);
        } finally {
            @unlink($file);
            @rmdir($dir);
        }
    });
});

