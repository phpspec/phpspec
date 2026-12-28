<?php

use PhpSpec\Specification\ExampleError;

require_once __DIR__ . '/../BlameOutsider.php';
describe(ExampleError::class, function() {

    it("wraps an exception", function() {
        $original = new \RuntimeException("something broke");
        $error = new ExampleError("something broke", $original);
        expect($error)->toBeAnInstanceOf(ExampleError::class)
            ->and($error->getMessage())->toBe("something broke");
    });

    it("knows the error type", function() {
        $original = new \InvalidArgumentException("bad arg");
        $error = new ExampleError("bad arg", $original);
        expect($error->getType())->toBe("InvalidArgumentException");
    });

    it("provides surrounding code", function() {
        $original = new \RuntimeException("fail");
        $error = new ExampleError("fail", $original);
        $code = $error->getSurroundingCode();
        expect(count($code) > 0)->toBe(true);
    });

    it("preserves file and line from original exception", function() {
        $original = new \RuntimeException("fail");
        $error = new ExampleError("fail", $original);
        expect($error->getFile())->toBe(__FILE__)
            ->and($error->getLine())->toBeOfType('int');
    });

    it("filters trace frames without file key", function() {
        try {
            array_map(function() { throw new \RuntimeException("no file"); }, [1]);
        } catch (\RuntimeException $e) {
            $error = new ExampleError($e->getMessage(), $e);
            $trace = $error->getFilteredTrace();
            expect($trace)->toBeOfType('array');
        }
    });

    it("filters trace to remove framework and vendor frames", function() {
        $original = new \RuntimeException("fail");
        $error = new ExampleError("fail", $original);
        $trace = $error->getFilteredTrace();
        expect($trace)->toBeOfType('array');

        // No frames should contain src/PhpSpec/ or vendor/
        foreach ($trace as $frame) {
            if (isset($frame['file'])) {
                expect(str_contains($frame['file'], 'src/PhpSpec/'))->toBe(false)
                    ->and(str_contains($frame['file'], 'vendor/'))->toBe(false);
            }
        }
    });

    it("names the class a class-not-found error is about", function() {
        $message = 'Class "App\Calculator" not found';
        $error = new ExampleError($message, new \Error($message));
        expect($error->missingClass())->toBe('App\Calculator');
    });

    it("names no class for any other error", function() {
        $error = new ExampleError("something broke", new \RuntimeException("something broke"));
        expect($error->missingClass())->toBeNull();
    });

    it("keeps the site and the frames a report carried, so blame and the spec line answer as they did where it was thrown", function() {
        $error = ExampleError::fromReport("boom", "LogicException", "/project/src/App/Basket.php", 12, [
            ['file' => '/project/src/App/Basket.php', 'line' => 12, 'function' => 'total'],
            ['file' => '/project/spec/App/Basket.spec.php', 'line' => 7, 'function' => '{closure}'],
        ]);

        expect($error->getFile())->toBe('/project/src/App/Basket.php')
            ->and($error->getLine())->toBe(12)
            ->and($error->blame())->toBe(['file' => '/project/src/App/Basket.php', 'line' => 12])
            ->and($error->lineIn('/project/spec/App/Basket.spec.php'))->toBe(7)
            ->and($error->getFilteredTrace())->toHaveCount(2);
    });

    it("broke where a reader should look: its site in the project's code, else the line of the declaring file it came through, else, with no declaring file, the project's nearest frame", function() {
        $spec = '/project/spec/App/Basket.spec.php';
        $inTheProject = ExampleError::fromReport("boom", "LogicException", "/project/src/App/Basket.php", 12, [['file' => $spec, 'line' => 7]]);
        $throughTheSpec = ExampleError::fromReport("boom", "LogicException", "/project/vendor/acme/Client.php", 5, [['file' => '/project/src/App/Gateway.php', 'line' => 8], ['file' => $spec, 'line' => 7]]);
        $besideTheSpec = ExampleError::fromReport("boom", "LogicException", "/project/vendor/acme/Client.php", 5, [['file' => '/project/src/App/Gateway.php', 'line' => 8]]);
        $nowhere = ExampleError::fromReport("boom", "LogicException", "/project/vendor/acme/Client.php", 5);

        expect((string) $inTheProject->brokeAt($spec))->toBe('/project/src/App/Basket.php:12')
            ->and((string) $throughTheSpec->brokeAt($spec))->toBe($spec . ':7')
            ->and((string) $throughTheSpec->brokeAt())->toBe('/project/src/App/Gateway.php:8')
            ->and((string) $besideTheSpec->brokeAt())->toBe('/project/src/App/Gateway.php:8')
            ->and($nowhere->brokeAt())->toBeNull();
    });

    it("broke nowhere it can name when it did not come through the file that declares what ran, as when PhpSpec broke resolving its arguments", function() {
        $called = ExampleError::fromReport("Cannot create mock", "LogicException", "/project/vendor/phpspec/phpspec/src/PhpSpec/Mock/Double.php", 40, [['file' => '/project/features/steps/runner.steps.php', 'line' => 13]]);

        expect($called->brokeAt('/project/spec/App/Service.spec.php'))->toBeNull();
    });

    it("carries no site when rebuilt from a report that had none", function() {
        $error = ExampleError::fromReport("Something went wrong", "LogicException");

        expect($error->getMessage())->toBe("Something went wrong")
            ->and($error->getType())->toBe("LogicException")
            ->and($error->getFile())->toBe('')
            ->and($error->getLine())->toBe(0)
            ->and($error->getSurroundingCode())->toBe([]);
    });

    it("blames the site when the error was thrown in the spec", function() {
        $line = __LINE__ + 1;
        $error = new ExampleError("boom", new \RuntimeException("boom"));

        expect($error->blame())->toBe(['file' => __FILE__, 'line' => $line]);
    });

    it("names the line in a given file the error came through: the site when it is there, else the innermost frame in it", function() {
        try {
            $line = __LINE__ + 1;
            blame_spec_outsider_reaches_in();
        } catch (\LogicException $e) {
            $error = new ExampleError($e->getMessage(), $e);
        }

        expect($error->blame())->toBe(['file' => realpath(BLAME_SPEC_OUTSIDER), 'line' => 2])
            ->and($error->lineIn(__FILE__))->toBe($line)
            ->and($error->lineIn(realpath(BLAME_SPEC_OUTSIDER)))->toBe(2)
            ->and($error->lineIn('/nowhere/Else.spec.php'))->toBeNull();
    });

    it("blames the first frame in the spec when the error was thrown inside PhpSpec itself", function() {
        try {
            $line = __LINE__ + 1;
            \PhpSpec\Mock\Double::getInstance('Nope\Missing');
        } catch (\LogicException $e) {
            $error = new ExampleError($e->getMessage(), $e);
        }

        expect($error->blame())->toBe(['file' => __FILE__, 'line' => $line])
            ->and(implode("\n", $error->getSurroundingCode()))->toContain("Double::getInstance('Nope\\Missing')");
    });

});
