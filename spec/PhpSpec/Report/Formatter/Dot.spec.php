<?php

use PhpSpec\Report\Formatter\Dot;
use PhpSpec\Result\SuiteResult;
use PhpSpec\Result\SpecificationResult;
use PhpSpec\Result\ExampleResult;
use PhpSpec\Result\MatchResult;
use PhpSpec\Result\ContextResult;
use PhpSpec\Result\FeatureResult;
use PhpSpec\Result\ScenarioResult;
use PhpSpec\Result\StepResult;
use PhpSpec\Specification\ExampleError;
use PhpSpec\StoryBDD\StepError;
use Symfony\Component\Console\Output\BufferedOutput;

describe(Dot::class, function() {

    it("formats passing results as dots", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $match = MatchResult::passed();
        $example = new ExampleResult("passes", [$match]);
        $spec = new SpecificationResult("MySpec", [$example]);
        $suite = new SuiteResult([$spec]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain(".")
            ->and($text)->toContain("1 spec")
            ->and($text)->toContain("1 example")
            ->and($text)->toContain("1 passed");
    });

    it("formats failing results with F", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $match = MatchResult::failed("a", "b", "Expected a to be b", __FILE__, __LINE__);
        $example = new ExampleResult("fails", [$match]);
        $spec = new SpecificationResult("MySpec", [$example]);
        $suite = new SuiteResult([$spec]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("F")
            ->and($text)->toContain("1 failed")
            ->and($text)->toContain("Expected a to be b");
    });

    it("formats error results with E", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $example = new ExampleResult("errors", [], true);
        $example->setError(new ExampleError("boom", new \RuntimeException("boom")));
        $spec = new SpecificationResult("MySpec", [$example]);
        $suite = new SuiteResult([$spec]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("E")
            ->and($text)->toContain("1 errored")
            ->and($text)->toContain("boom");
    });

    it("counts outcomes in the vocabulary the pretty formatter uses, spec count included beside features", function() {
        $output = new BufferedOutput();
        $feature = new FeatureResult("Shop", [new ScenarioResult("Checkout", [new StepResult("Given a basket", "passed")])]);
        $spec = new SpecificationResult("MySpec", [
            new ExampleResult("works", [MatchResult::passed()]),
            new ExampleResult("fails", [MatchResult::failed(1, 2, "Expected 1 to be 2", __FILE__, __LINE__)]),
        ]);
        (new Dot($output))->format(new SuiteResult([$feature, $spec]));

        $text = str_replace("\r\n", "\n", $output->fetch());
        expect($text)->toContain("1 feature, 1 scenario, 1 step (1 passed)\n1 spec, 2 examples (1 passed, 1 failed)\n");
    });
    it("wraps the dots at the terminal width while results stream in, not only once the run is over", function() {
        putenv('COLUMNS=40');
        try {
            $output = new BufferedOutput();
            $formatter = new Dot($output);
            $formatter->begin();
            for ($i = 0; $i < 70; $i++) {
                $formatter->printResult(new SpecificationResult("Spec$i", [new ExampleResult("works", [MatchResult::passed()])]));
            }
            $formatter->end(new SuiteResult([]));
        } finally {
            putenv('COLUMNS');
        }

        $text = $output->fetch();
        expect($text)->toContain(str_repeat('.', 30) . ' ')
            ->and($text)->not()->toContain(str_repeat('.', 31));
    });

    it("formats pending results with P", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $example = new ExampleResult("pending", [], false, true);
        $spec = new SpecificationResult("MySpec", [$example]);
        $suite = new SuiteResult([$spec]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("P")
            ->and($text)->toContain("1 pending");
    });

    it("lists the pending and skipped examples with the reasons they gave, since a letter names none", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $pending = new ExampleResult("fetches the rates", [], isPending: true, reason: "Needs the rates API");
        $skipped = new ExampleResult("posts the order", [], isSkipped: true, reason: "No network here");
        $formatter->format(new SuiteResult([new SpecificationResult("MySpec", [$pending, $skipped])]));

        $text = str_replace("\r\n", "\n", $output->fetch());
        expect($text)->toContain("Pending:\n\n  • fetches the rates\n    Needs the rates API\n")
            ->and($text)->toContain("Skipped:\n\n  • posts the order\n    No network here\n");
    });

    it("formats results with nested contexts", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $match = MatchResult::passed();
        $example = new ExampleResult("inner", [$match]);
        $ctx = new ContextResult("ctx", [$example]);
        $spec = new SpecificationResult("MySpec", [$ctx]);
        $suite = new SuiteResult([$spec]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain(".");
    });

    it("formats results with warnings", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $match = MatchResult::passed();
        $example = new ExampleResult("warns", [$match]);
        $example->setWarnings([
            ['severity' => E_WARNING, 'message' => 'test warning', 'file' => __FILE__, 'line' => __LINE__]
        ]);
        $spec = new SpecificationResult("MySpec", [$example]);
        $suite = new SuiteResult([$spec]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("test warning")
            ->and($text)->toContain("1 warning");
    });

    it("breaks into equal-length lines with right-aligned subtotals", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        // Use enough examples to guarantee multiple full lines on any terminal
        $total = 1000;
        $examples = [];
        for ($i = 0; $i < $total; $i++) {
            $examples[] = new ExampleResult("ex$i", [MatchResult::passed()]);
        }
        $spec = new SpecificationResult("MySpec", $examples);
        $suite = new SuiteResult([$spec]);

        $formatter->format($suite);
        $text = $output->fetch();

        $lines = explode("\n", $text);
        // Match progress lines: lines ending with a right-aligned number
        $dotLines = array_values(array_filter($lines, fn($l) => preg_match('/\s+\d+\s*$/', $l)));
        // Must have multiple lines
        expect(count($dotLines))->toBeGreaterThan(2);
        // All full lines (except last) have the same number of dots
        $firstCount = substr_count($dotLines[0], '.');
        expect($firstCount)->toBeGreaterThan(10);
        for ($i = 1; $i < count($dotLines) - 1; $i++) {
            expect(substr_count($dotLines[$i], '.'))->toBe($firstCount);
        }
        // Last partial line is padded to same total length (number aligns)
        expect(strlen($dotLines[count($dotLines) - 1]))->toBe(strlen($dotLines[0]))
            // Final subtotal shows total
            ->and($text)->toContain('1000');
    });

    it("prints subtotal on last partial line", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $examples = [];
        for ($i = 0; $i < 5; $i++) {
            $examples[] = new ExampleResult("ex$i", [MatchResult::passed()]);
        }
        $spec = new SpecificationResult("MySpec", $examples);
        $suite = new SuiteResult([$spec]);

        $formatter->format($suite);
        $text = $output->fetch();

        // 5 dots won't fill a line, subtotal appears right-aligned at end
        expect($text)->toMatch('/\s+5\r?$/m');
    });

    it("formats results with deprecations", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $match = MatchResult::passed();
        $example = new ExampleResult("deprecated call", [$match]);
        $example->setDeprecations([
            ['severity' => E_USER_DEPRECATED, 'message' => 'Function foo() is deprecated', 'file' => __FILE__, 'line' => __LINE__]
        ]);
        $spec = new SpecificationResult("MySpec", [$example]);
        $suite = new SuiteResult([$spec]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("Deprecations:")
            ->and($text)->toContain("Function foo() is deprecated")
            ->and($text)->toContain("1 deprecation");
    });

    it("formats results with notices", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $match = MatchResult::passed();
        $example = new ExampleResult("notice fired", [$match]);
        $example->setNotices([
            ['severity' => E_NOTICE, 'message' => 'Undefined variable $x', 'file' => __FILE__, 'line' => __LINE__]
        ]);
        $spec = new SpecificationResult("MySpec", [$example]);
        $suite = new SuiteResult([$spec]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("Notices:")
            ->and($text)->toContain('Undefined variable $x')
            ->and($text)->toContain("1 notice");
    });

    it("formats deprecations nested in contexts", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $match = MatchResult::passed();
        $example = new ExampleResult("nested depr", [$match]);
        $example->setDeprecations([
            ['severity' => E_USER_DEPRECATED, 'message' => 'Nested deprecation', 'file' => __FILE__, 'line' => __LINE__]
        ]);
        $ctx = new ContextResult("ctx", [$example]);
        $spec = new SpecificationResult("MySpec", [$ctx]);
        $suite = new SuiteResult([$spec]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("Nested deprecation");
    });

    it("marks a risky example R and counts it apart", function() {
        $output = new BufferedOutput();
        $risky = new ExampleResult("calls the code", []);
        $risky->markRisky();
        (new Dot($output))->format(new SuiteResult([new SpecificationResult("MySpec", [$risky])]));

        $text = str_replace("\r\n", "\n", $output->fetch());
        expect($text)->toContain("R")
            ->and($text)->toContain("1 risky")
            ->and($text)->toContain("Risky:\n\n  • calls the code\n    no expectation\n");
    });

    it("formats skipped results with S", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $example = new ExampleResult("skipped", [], false, false, true);
        $spec = new SpecificationResult("MySpec", [$example]);
        $suite = new SuiteResult([$spec]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("S")
            ->and($text)->toContain("1 skipped");
    });

    it("formats step results", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $passing = new StepResult("Given something", "passed");
        $pending = new StepResult("When pending", "pending");
        $skipped = new StepResult("Then skipped", "skipped");
        $scenario = new ScenarioResult("basic", [$passing, $pending, $skipped]);
        $feature = new FeatureResult("My Feature", [$scenario]);
        $suite = new SuiteResult([$feature]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain(".PS")
            ->and($text)->not()->toContain("*")
            ->and($text)->toContain("1 feature")
            ->and($text)->toContain("1 scenario")
            ->and($text)->toContain("3 steps");
    });

    it("formats failed step result with F", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $failed = new StepResult("Then fails", "failure");
        $failed->setError(new StepError("Then fails", new \RuntimeException("step boom"), "steps.php", 10));
        $scenario = new ScenarioResult("bad", [$failed]);
        $feature = new FeatureResult("Failing", [$scenario]);
        $suite = new SuiteResult([$feature]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("F")
            ->and($text)->toContain("Then fails")
            ->and($text)->toContain("1 failed");
    });

    it("formats an errored step with E and tallies it as errored", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $errored = new StepResult("When it explodes", "error");
        $errored->setError(new StepError("Call to a member function add() on null", new \Error("Call to a member function add() on null")));
        $scenario = new ScenarioResult("bad", [$errored]);
        $feature = new FeatureResult("Erroring", [$scenario]);
        $suite = new SuiteResult([$feature]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("E")
            ->and($text)->toContain("1 errored")
            ->and($text)->not()->toContain("1 failed");
    });

    it("shows duration when available", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $match = MatchResult::passed();
        $example = new ExampleResult("timed", [$match]);
        $spec = new SpecificationResult("MySpec", [$example]);
        $suite = new SuiteResult([$spec]);
        $suite->setDuration(0.5);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("Finished in");
    });

    it("does not show duration when zero", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $spec = new SpecificationResult("MySpec", [new ExampleResult("test", [MatchResult::passed()])]);
        $suite = new SuiteResult([$spec]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->not()->toContain("Finished in");
    });

    it("shows multiple spec count", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $spec1 = new SpecificationResult("Spec1", [new ExampleResult("test1", [MatchResult::passed()])]);
        $spec2 = new SpecificationResult("Spec2", [new ExampleResult("test2", [MatchResult::passed()])]);
        $suite = new SuiteResult([$spec1, $spec2]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("2 specs")
            ->and($text)->toContain("2 examples");
    });

    it("says nothing of an empty suite when the run says why itself", function() {
        $output = new BufferedOutput();

        (new Dot($output, null))->format(new SuiteResult([]));

        expect($output->fetch())->toBe('');
    });

    it("prints nothing for a spec blocked on a class that does not exist yet, which the run offers instead", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $error = new ExampleError('Class "App\Calculator" not found', new \Error('Class "App\Calculator" not found'));
        $example = new ExampleResult("App\\Calculator", [], true);
        $example->setError($error);
        $describe = new ContextResult("App\\Calculator", [$example]);
        $describe->setError($error);

        $formatter->format(new SuiteResult([new SpecificationResult("Calculator", [$describe])]));
        expect($output->fetch())->toBe("");
    });

    it("keeps the dots and the counts for what did run alongside a blocked spec", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $error = new ExampleError('Class "App\Calculator" not found', new \Error('Class "App\Calculator" not found'));
        $blockedExample = new ExampleResult("App\\Calculator", [], true);
        $blockedExample->setError($error);
        $blocked = new ContextResult("App\\Calculator", [$blockedExample]);
        $blocked->setError($error);
        $ran = new SpecificationResult("Basket", [new ExampleResult("totals the prices", [MatchResult::passed()])]);

        $formatter->format(new SuiteResult([new SpecificationResult("Calculator", [$blocked]), $ran]));
        $text = $output->fetch();
        expect($text)->toContain('Once you spec, you never go back!' . PHP_EOL . PHP_EOL . '.')
            ->and($text)->not()->toContain("E")
            ->and($text)->toContain("2 specs");
    });

    it("does not detail a missing class, which the run offers to generate instead", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $error = new ExampleError('Class "App\Report" not found', new \Error('Class "App\Report" not found'));
        $errored = new ExampleResult("builds a report", [], true);
        $errored->setError($error);
        $suite = new SuiteResult([new SpecificationResult("Basket", [$errored])]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("E")
            ->and($text)->toContain("1 errored")
            ->and($text)->not()->toContain("Errors:")
            ->and($text)->not()->toContain("not found");
    });

    it("lists a notice once, under Notices, as it lists the other notes", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $example = new ExampleResult("notice fired", [MatchResult::passed()]);
        $example->setNotices([
            ['severity' => E_NOTICE, 'message' => 'undefined var', 'file' => __FILE__, 'line' => __LINE__],
        ]);
        $suite = new SuiteResult([new SpecificationResult("MySpec", [$example])]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("Notices:")
            ->and(substr_count($text, 'undefined var'))->toBe(1);
    });

    it("formats an undefined step with U, apart from a pending one", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $step = new StepResult("When unknown", "undefined");
        $scenario = new ScenarioResult("scenario", [$step]);
        $feature = new FeatureResult("Feature", [$scenario]);
        $suite = new SuiteResult([$feature]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("U")
            ->and($text)->not()->toContain("P")
            ->and($text)->toContain("undefined");
    });

    it("formats feature with passing and failing steps", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $passing = new StepResult("Given ok", "passed");
        $failing = new StepResult("Then fail", "failure");
        $failing->setError(new StepError("Then fail", new \RuntimeException("step fail"), "steps.php", 5));
        $scenario = new ScenarioResult("mixed", [$passing, $failing]);
        $feature = new FeatureResult("Mixed Feature", [$scenario]);
        $suite = new SuiteResult([$feature]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("1 passed")
            ->and($text)->toContain("1 failed");
    });

    it("shows no feature line when no features present", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $spec = new SpecificationResult("Spec", [new ExampleResult("test", [MatchResult::passed()])]);
        $suite = new SuiteResult([$spec]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->not()->toContain("feature");
    });

    it("formats notices nested in contexts", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $example = new ExampleResult("nested notice", [MatchResult::passed()]);
        $example->setNotices([
            ['severity' => E_NOTICE, 'message' => 'Nested notice msg', 'file' => __FILE__, 'line' => __LINE__]
        ]);
        $ctx = new ContextResult("ctx", [$example]);
        $spec = new SpecificationResult("Spec", [$ctx]);
        $suite = new SuiteResult([$spec]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("Nested notice msg");
    });

    it("formats warnings nested in contexts", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $example = new ExampleResult("nested warn", [MatchResult::passed()]);
        $example->setWarnings([
            ['severity' => E_WARNING, 'message' => 'Nested warning', 'file' => __FILE__, 'line' => __LINE__]
        ]);
        $ctx = new ContextResult("ctx", [$example]);
        $spec = new SpecificationResult("Spec", [$ctx]);
        $suite = new SuiteResult([$spec]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("Nested warning");
    });

    it("formats multiple errors", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $ex1 = new ExampleResult("err1", [], true);
        $ex1->setError(new ExampleError("error one", new \RuntimeException("error one")));
        $ex2 = new ExampleResult("err2", [], true);
        $ex2->setError(new ExampleError("error two", new \RuntimeException("error two")));
        $spec = new SpecificationResult("Spec", [$ex1, $ex2]);
        $suite = new SuiteResult([$spec]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("Errors:")
            ->and($text)->toContain("• err1")
            ->and($text)->toContain("• err2")
            ->and($text)->toContain("2 errored");
    });

    it("tells the same detailed story at the bottom as the pretty formatter", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $failing = new ExampleResult("fails", [
            MatchResult::failed("the haystack text", "the needle", "irrelevant", __FILE__, __LINE__, null, "toContain", false),
        ]);
        $skipped = new ExampleResult("skipped one", [], false, false, true);
        $spec = new SpecificationResult("MySpec", [$failing, $skipped]);
        $suite = new SuiteResult([$spec]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("Failures:")
            ->and($text)->toContain("• fails")
            ->and($text)->toContain('expected: "the needle"')
            ->and($text)->toContain('got: "the haystack text"')
            ->and($text)->toContain("Skipped:")
            ->and($text)->toContain("• skipped one");
    });

    it("formats suite with no examples", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $spec = new SpecificationResult("Empty", []);
        $suite = new SuiteResult([$spec]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("1 spec")
            ->and($text)->not()->toContain("example");
    });

    it("formats failures with error messages from nested results", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $fail = MatchResult::failed("a", "b", "Nested failure msg", __FILE__, __LINE__);
        $example = new ExampleResult("nested fail", [$fail]);
        $ctx = new ContextResult("ctx", [$example]);
        $spec = new SpecificationResult("Spec", [$ctx]);
        $suite = new SuiteResult([$spec]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("Nested failure msg");
    });

    it("formats step errors from nested contexts", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $step = new StepResult("Given step error", "failure");
        $step->setError(new StepError("Given step error", new \RuntimeException("step err"), "steps.php", 5));
        $scenario = new ScenarioResult("scen", [$step]);
        $feature = new FeatureResult("Feat", [$scenario]);
        $suite = new SuiteResult([$feature]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("step err");
    });

    it("formats multiple features and scenarios", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $step1 = new StepResult("Given a", "passed");
        $step2 = new StepResult("Given b", "passed");
        $scen1 = new ScenarioResult("Scen1", [$step1]);
        $scen2 = new ScenarioResult("Scen2", [$step2]);
        $feat = new FeatureResult("Feat", [$scen1, $scen2]);
        $suite = new SuiteResult([$feat]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("1 feature")
            ->and($text)->toContain("2 scenarios");
    });

    it("wraps step lines when many steps", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $steps = [];
        for ($i = 0; $i < 200; $i++) {
            $steps[] = new StepResult("Step $i", "passed");
        }
        $scenario = new ScenarioResult("many steps", $steps);
        $feature = new FeatureResult("Big Feature", [$scenario]);
        $suite = new SuiteResult([$feature]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("200 steps");
    });

    it("counts each deprecation it lists, not the examples that raised them", function() {
        $output = new BufferedOutput();
        $formatter = new Dot($output);

        $example = new ExampleResult("multi depr", [MatchResult::passed()]);
        $example->setDeprecations([
            ['severity' => E_DEPRECATED, 'message' => 'depr1', 'file' => __FILE__, 'line' => __LINE__],
            ['severity' => E_DEPRECATED, 'message' => 'depr2', 'file' => __FILE__, 'line' => __LINE__],
        ]);
        $spec = new SpecificationResult("Spec", [$example]);
        $suite = new SuiteResult([$spec]);

        $formatter->format($suite);
        $text = $output->fetch();
        expect($text)->toContain("2 deprecations");
    });

});
