<?php

use PhpSpec\Result\Counts;
use PhpSpec\Result\ContextResult;
use PhpSpec\Result\ExampleResult;
use PhpSpec\Result\FeatureResult;
use PhpSpec\Result\MatchResult;
use PhpSpec\Result\ScenarioResult;
use PhpSpec\Result\SpecificationResult;
use PhpSpec\Result\StepResult;
use PhpSpec\Result\SuiteResult;

describe(Counts::class, function() {

    it("counts a feature among the features, never among the specs", function() {
        $feature = new FeatureResult("Shop", [new ScenarioResult("Checkout", [new StepResult("Given a basket", "passed")])]);
        $spec = new SpecificationResult("MySpec", [new ExampleResult("works", [MatchResult::passed()])]);

        $counts = (new Counts(new SuiteResult([$feature, $spec])))->toArray();

        expect($counts['specs'])->toBe(1)
            ->and($counts['features'])->toBe(1);
    });

    it("counts passing examples", function() {
        $example1 = new ExampleResult("test1", [MatchResult::passed()]);
        $example2 = new ExampleResult("test2", [MatchResult::passed()]);
        $spec = new SpecificationResult("spec", [$example1, $example2]);
        $results = new SuiteResult([$spec]);

        $counts = new Counts($results);
        $c = $counts->toArray();
        expect($c['examples'])->toBe(2)
            ->and($c['passes'])->toBe(2)
            ->and($c['failures'])->toBe(0);
    });

    it("tallies an errored step apart from failed ones", function() {
        $failed = new StepResult("When it mismatches", "failure");
        $errored = new StepResult("When it explodes", "error");
        $scenario = new ScenarioResult("Mixed", [$failed, $errored]);
        $feature = new FeatureResult("Story", [$scenario]);
        $results = new SuiteResult([$feature]);

        $counts = new Counts($results);
        $c = $counts->toArray();
        expect($c['stepFailures'])->toBe(1)
            ->and($c['stepErrors'])->toBe(1);
    });

    it("counts a pending step apart from a pending example", function() {
        $feature = new FeatureResult("Story", [new ScenarioResult("Half", [
            new StepResult("Given a done step", "passed"),
            new StepResult("When a waiting step", "pending"),
        ])]);
        $spec = new SpecificationResult("spec", [
            new ExampleResult("works", [MatchResult::passed()]),
            new ExampleResult("waits", [], isPending: true),
            new ExampleResult("waits too", [], isPending: true),
        ]);

        $c = (new Counts(new SuiteResult([$feature, $spec])))->toArray();

        expect($c['pending'])->toBe(2)
            ->and($c['stepPending'])->toBe(1)
            ->and($c)->not()->toHaveKey('broken');
    });

    it("counts a risky example apart from the passes", function() {
        $risky = new ExampleResult("risky", []);
        $risky->markRisky();
        $counts = (new Counts(new SuiteResult([new SpecificationResult("Spec", [$risky, new ExampleResult("passes", [MatchResult::passed()])])])))->toArray();

        expect($counts['risky'])->toBe(1)
            ->and($counts['passes'])->toBe(1)
            ->and($counts['examples'])->toBe(2);
    });

    it("counts failures", function() {
        $passing = new ExampleResult("pass", [MatchResult::passed()]);
        $failing = new ExampleResult("fail", [MatchResult::failed("a", "b", "msg", __FILE__, __LINE__)]);
        $spec = new SpecificationResult("spec", [$passing, $failing]);
        $results = new SuiteResult([$spec]);

        $counts = new Counts($results);
        $c = $counts->toArray();
        expect($c['passes'])->toBe(1)
            ->and($c['failures'])->toBe(1);
    });

    it("counts errors", function() {
        $errored = new ExampleResult("err", [], true);
        $spec = new SpecificationResult("spec", [$errored]);
        $results = new SuiteResult([$spec]);

        $counts = new Counts($results);
        $c = $counts->toArray();
        expect($c['errors'])->toBe(1)
            ->and($c['passes'])->toBe(0);
    });

    it("counts pending examples", function() {
        $pending = new ExampleResult("pend", [], false, true);
        $passing = new ExampleResult("pass", [MatchResult::passed()]);
        $spec = new SpecificationResult("spec", [$pending, $passing]);
        $results = new SuiteResult([$spec]);

        $counts = new Counts($results);
        $c = $counts->toArray();
        expect($c['pending'])->toBe(1)
            ->and($c['passes'])->toBe(1)
            ->and($c['examples'])->toBe(2);
    });

    it("counts warnings", function() {
        $warned = new ExampleResult("warn", [MatchResult::passed()]);
        $warned->setWarnings([['severity' => E_WARNING, 'message' => 'test', 'file' => __FILE__, 'line' => __LINE__]]);
        $normal = new ExampleResult("ok", [MatchResult::passed()]);
        $spec = new SpecificationResult("spec", [$warned, $normal]);
        $results = new SuiteResult([$spec]);

        $counts = new Counts($results);
        $c = $counts->toArray();
        expect($c['warnings'])->toBe(1)
            ->and($c['passes'])->toBe(2);
    });

    it("counts nested context results", function() {
        $ex = new ExampleResult("nested", [MatchResult::passed()]);
        $ctx = new ContextResult("ctx", [$ex]);
        $spec = new SpecificationResult("spec", [$ctx]);
        $results = new SuiteResult([$spec]);

        $counts = new Counts($results);
        $c = $counts->toArray();
        expect($c['examples'])->toBe(1)
            ->and($c['passes'])->toBe(1)
            ->and($c['specs'])->toBe(1);
    });

    it("counts feature results with scenarios and steps", function () {
        $steps = [
            new StepResult("Given a step", "passed"),
            new StepResult("When action", "passed"),
            new StepResult("Then result", "failure"),
        ];
        $scenario = new ScenarioResult("Scenario 1", $steps);
        $feature = new FeatureResult("Feature 1", [$scenario]);
        $results = new SuiteResult([$feature]);

        $counts = new Counts($results);
        $c = $counts->toArray();
        expect($c['features'])->toBe(1)
            ->and($c['scenarios'])->toBe(1)
            ->and($c['steps'])->toBe(3)
            ->and($c['stepPasses'])->toBe(2)
            ->and($c['stepFailures'])->toBe(1);
    });

    it("counts skipped examples", function () {
        $skipped = new ExampleResult("skip", [], false, false, true);
        $passing = new ExampleResult("pass", [MatchResult::passed()]);
        $spec = new SpecificationResult("spec", [$skipped, $passing]);
        $results = new SuiteResult([$spec]);

        $counts = new Counts($results);
        $c = $counts->toArray();
        expect($c['exampleSkipped'])->toBe(1)
            ->and($c['passes'])->toBe(1)
            ->and($c['examples'])->toBe(2);
    });

    it("counts deprecations", function () {
        $deprecated = new ExampleResult("dep", [MatchResult::passed()]);
        $deprecated->setDeprecations([['severity' => E_DEPRECATED, 'message' => 'old', 'file' => __FILE__, 'line' => __LINE__]]);
        $spec = new SpecificationResult("spec", [$deprecated]);
        $results = new SuiteResult([$spec]);

        $counts = new Counts($results);
        $c = $counts->toArray();
        expect($c['deprecations'])->toBe(1);
    });

    it("counts notices", function () {
        $noticed = new ExampleResult("note", [MatchResult::passed()]);
        $noticed->setNotices([['severity' => E_NOTICE, 'message' => 'info', 'file' => __FILE__, 'line' => __LINE__]]);
        $spec = new SpecificationResult("spec", [$noticed]);
        $results = new SuiteResult([$spec]);

        $counts = new Counts($results);
        $c = $counts->toArray();
        expect($c['notices'])->toBe(1);
    });

    it("counts each note an example raised, not the examples that raised them", function () {
        $warned = new ExampleResult("warn", [MatchResult::passed()]);
        $warned->raised([
            ['severity' => E_WARNING, 'message' => 'first', 'file' => 'a.php', 'line' => 1],
            ['severity' => E_WARNING, 'message' => 'second', 'file' => 'a.php', 'line' => 2],
        ]);

        $c = (new Counts(new SuiteResult([new SpecificationResult("spec", [$warned])])))->toArray();

        expect($c['warnings'])->toBe(2);
    });

    it("counts the notes steps raised apart from the examples'", function () {
        $step = new StepResult("Given the old API", "passed");
        $step->raised([
            ['severity' => E_USER_WARNING, 'message' => 'cold', 'file' => 'a.php', 'line' => 1],
            ['severity' => E_USER_DEPRECATED, 'message' => 'old', 'file' => 'a.php', 'line' => 2],
            ['severity' => E_USER_NOTICE, 'message' => 'local', 'file' => 'a.php', 'line' => 3],
        ]);
        $feature = new FeatureResult("Feature", [new ScenarioResult("Scenario", [$step])]);

        $c = (new Counts(new SuiteResult([$feature])))->toArray();

        expect($c['stepWarnings'])->toBe(1)
            ->and($c['stepDeprecations'])->toBe(1)
            ->and($c['stepNotices'])->toBe(1)
            ->and($c['warnings'])->toBe(0);
    });

    it("counts pending, undefined, and skipped steps", function () {
        $steps = [
            new StepResult("Given pending", "pending"),
            new StepResult("When undefined", "undefined"),
            new StepResult("Then skipped", "skipped"),
        ];
        $scenario = new ScenarioResult("Scenario", $steps);
        $feature = new FeatureResult("Feature", [$scenario]);
        $results = new SuiteResult([$feature]);

        $counts = new Counts($results);
        $c = $counts->toArray();
        expect($c['stepPending'])->toBe(1)
            ->and($c['pending'])->toBe(0)
            ->and($c['undefined'])->toBe(1)
            ->and($c['skipped'])->toBe(1)
            ->and($c['steps'])->toBe(3);
    });

});
