<?php

use PhpSpec\StoryBDD\StepError;

describe(StepError::class, function () {

    it('keeps the site and the frames a report carried', function () {
        $error = StepError::fromReport('no such product', 'RuntimeException', '/project/src/App/Catalogue.php', 30, [
            ['file' => '/project/src/App/Catalogue.php', 'line' => 30],
            ['file' => '/project/features/steps/basket.steps.php', 'line' => 9],
        ]);

        expect($error->getFile())->toBe('/project/src/App/Catalogue.php')
            ->and($error->getLine())->toBe(30)
            ->and($error->getType())->toBe('RuntimeException')
            ->and($error->lineIn('/project/features/steps/basket.steps.php'))->toBe(9);
    });

    it("wraps an exception message", function () {
        $ex = new \RuntimeException("step failed");
        $error = new StepError("step failed", $ex);
        expect($error->getMessage())->toBe("step failed");
    });

    it("preserves file and line from original exception", function () {
        $ex = new \RuntimeException("err");
        $error = new StepError("err", $ex);
        expect($error->getFile())->toBe($ex->getFile())
            ->and($error->getLine())->toBe($ex->getLine());
    });

    it("returns the error type", function () {
        $ex = new \InvalidArgumentException("bad");
        $error = new StepError("bad", $ex);
        expect($error->getType())->toBe('InvalidArgumentException');
    });

    it("provides surrounding code", function () {
        $ex = new \RuntimeException("err");
        $error = new StepError("err", $ex);
        $code = $error->getSurroundingCode(2, 2);
        expect($code)->toBeOfType('array');
    });

    it("filters trace frames without file key", function () {
        try {
            array_map(function() { throw new \RuntimeException("test"); }, [1]);
        } catch (\RuntimeException $e) {
            $error = new StepError($e->getMessage(), $e);
            $trace = $error->getFilteredTrace();
            expect($trace)->toBeOfType('array');
        }
    });

    it("returns filtered trace without framework frames", function () {
        $ex = new \RuntimeException("err");
        $error = new StepError("err", $ex);
        $trace = $error->getFilteredTrace();
        expect($trace)->toBeOfType('array');
        foreach ($trace as $frame) {
            expect($frame['file'])->not()->toContain('src/PhpSpec/')
                ->and($frame['file'])->not()->toContain('vendor/');
        }
    });

    it("carries no site when rebuilt from a report that had none", function() {
        $error = StepError::fromReport("step went wrong", "LogicException");

        expect($error->getType())->toBe("LogicException")
            ->and($error->getFile())->toBe('')
            ->and($error->getLine())->toBe(0)
            ->and($error->getSurroundingCode())->toBe([]);
    });

});
