<?php

use PhpSpec\Result\ContextResult;
use PhpSpec\Result\ExampleResult;
use PhpSpec\Result\SpecificationResult;
use PhpSpec\Result\SuiteResult;
use PhpSpec\Result\StepResult;
use PhpSpec\Result\ScenarioResult;
use PhpSpec\Result\FeatureResult;

describe(SuiteResult::class, function() {

    it("is empty with no results", function() {
        $result = new SuiteResult([]);
        expect($result->isEmpty())->toBe(true)
            ->and($result->getResults())->toHaveCount(0);
    });

    it("is not empty with results", function() {
        $spec = new SpecificationResult("spec", []);
        $result = new SuiteResult([$spec]);
        expect($result->isEmpty())->toBe(false)
            ->and($result->getResults())->toHaveCount(1);
    });

    it("counts the examples a focus left out, anywhere in the tree", function() {
        $leftOut = new ExampleResult("left out", [], isPending: true);
        $leftOut->markLeftOutByFocus();
        $deferred = new ExampleResult("deferred", [], isPending: true);
        $nested = new ContextResult("inner", [$leftOut]);
        $suite = new SuiteResult([new SpecificationResult("spec", [$leftOut, $deferred, $nested])]);

        expect($suite->leftOutByFocus())->toBe(2)
            ->and((new SuiteResult([new SpecificationResult("spec", [$deferred])]))->leftOutByFocus())->toBe(0);
    });

    it("returns 0 when all examples pass", function() {
        $example = new ExampleResult("test", []);
        $spec = new SpecificationResult("spec", [$example]);
        $result = new SuiteResult([$spec]);
        expect($result->status())->toBe(0);
    });

    it("returns 1 when there are failures", function() {
        $failedMatch = \PhpSpec\Result\MatchResult::failed("a", "b", "fail", __FILE__, __LINE__);
        $example = new ExampleResult("test", [$failedMatch]);
        $spec = new SpecificationResult("spec", [$example]);
        $result = new SuiteResult([$spec]);
        expect($result->status())->toBe(1);
    });

    it("returns 1 when there are errors", function() {
        $example = new ExampleResult("test", [], true);
        $spec = new SpecificationResult("spec", [$example]);
        $result = new SuiteResult([$spec]);
        expect($result->status())->toBe(1);
    });

    it("returns 1 when a step is undefined: that scenario was never checked", function() {
        $scenario = new \PhpSpec\Result\ScenarioResult("No definitions", [new \PhpSpec\Result\StepResult("a step with no definition", "undefined")]);
        $result = new SuiteResult([new \PhpSpec\Result\FeatureResult("Missing steps", [$scenario], "features/missing.feature")]);

        expect($result->status())->toBe(1);
    });

    it("returns 0 when a step is pending: work deferred on purpose", function() {
        $scenario = new \PhpSpec\Result\ScenarioResult("Work in progress", [new \PhpSpec\Result\StepResult("a pending step", "pending")]);
        $result = new SuiteResult([new \PhpSpec\Result\FeatureResult("Pending", [$scenario], "features/pending.feature")]);

        expect($result->status())->toBe(0);
    });

    it("tracks duration", function() {
        $result = new SuiteResult([]);
        expect($result->getDuration())->toBe(0.0);
        $result->setDuration(1.5);
        expect($result->getDuration())->toBe(1.5);
    });

    it("collects slowest examples", function() {
        $ex1 = new ExampleResult("fast", []);
        $ex1->setDuration(0.1);
        $ex2 = new ExampleResult("slow", []);
        $ex2->setDuration(0.5);
        $ex3 = new ExampleResult("medium", []);
        $ex3->setDuration(0.3);

        $spec = new SpecificationResult("spec", [$ex1, $ex2, $ex3]);
        $result = new SuiteResult([$spec]);

        $slowest = $result->getSlowestExamples(2);
        expect($slowest)->toHaveCount(2)
            ->and($slowest[0]->path)->toBe("slow")
            ->and($slowest[0]->duration)->toBe(0.5)
            ->and($slowest[1]->path)->toBe("medium");
    });

    it("collects slowest examples from nested contexts", function() {
        $ex1 = new ExampleResult("top", []);
        $ex1->setDuration(0.1);
        $ex2 = new ExampleResult("nested", []);
        $ex2->setDuration(0.5);

        $ctx = new ContextResult("ctx", [$ex2]);
        $spec = new SpecificationResult("spec", [$ex1, $ctx]);
        $result = new SuiteResult([$spec]);

        $slowest = $result->getSlowestExamples(10);
        expect($slowest)->toHaveCount(2)
            ->and($slowest[0]->path)->toBe("ctx > nested")
            ->and($slowest[1]->path)->toBe("top");
    });

    it("collects the slowest scenarios too, each named by its feature, its steps' time its own", function() {
        $step = new StepResult("Given a slow step", "passed");
        $step->setDuration(0.75);
        $example = new ExampleResult("quick", []);
        $example->setDuration(0.25);
        $result = new SuiteResult([
            new SpecificationResult("spec", [$example]),
            new FeatureResult("Slow", [new ScenarioResult("Waits", [$step], 2)], "features/slow.feature"),
        ]);

        $slowest = $result->getSlowestExamples(10);

        expect(array_map(fn($timing) => [$timing->path, $timing->duration], $slowest))->toBe([["Slow > Waits", 0.75], ["quick", 0.25]]);
    });

    it("skips pending examples in slowest", function() {
        $ex1 = new ExampleResult("passing", []);
        $ex1->setDuration(0.1);
        $ex2 = new ExampleResult("pending", [], false, true);
        $ex2->setDuration(0.5);

        $spec = new SpecificationResult("spec", [$ex1, $ex2]);
        $result = new SuiteResult([$spec]);

        $slowest = $result->getSlowestExamples(10);
        expect($slowest)->toHaveCount(1)
            ->and($slowest[0]->path)->toBe("passing");
    });

    it("getAllExamples collects from nested contexts", function() {
        $ex1 = new ExampleResult("top", []);
        $ex2 = new ExampleResult("nested", []);
        $ctx = new ContextResult("ctx", [$ex2]);
        $spec = new SpecificationResult("spec", [$ex1, $ctx]);
        $result = new SuiteResult([$spec]);

        $all = $result->getAllExamples();
        expect($all)->toHaveCount(2);
    });

    it("getAllExamples returns empty for empty suite", function() {
        $result = new SuiteResult([]);
        expect($result->getAllExamples())->toBe([]);
    });

    it("returns 0 status for empty suite", function() {
        $result = new SuiteResult([]);
        expect($result->status())->toBe(0);
    });

});
