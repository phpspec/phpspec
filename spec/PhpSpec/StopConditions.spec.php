<?php

use PhpSpec\Result\ContextResult;
use PhpSpec\Result\ExampleResult;
use PhpSpec\Result\FeatureResult;
use PhpSpec\Result\MatchResult;
use PhpSpec\Result\ScenarioResult;
use PhpSpec\Result\SpecificationResult;
use PhpSpec\Result\StepResult;
use PhpSpec\StopConditions;

describe(StopConditions::class, function () {

    it("is met by an errored example when stopping on errors or on failures", function () {
        $errored = new ExampleResult('breaks', [], true);

        expect((new StopConditions(onError: true))->metBy($errored))->toBeTrue()
            ->and((new StopConditions(onFailure: true))->metBy($errored))->toBeTrue()
            ->and((new StopConditions(onWarning: true))->metBy($errored))->toBeFalse();
    });

    it("names the option a result reached, the first of them, and none when it reached none", function () {
        $pending = new ExampleResult('later', [], isPending: true);

        expect((new StopConditions(onFailure: true, onPending: true))->reachedBy(new SpecificationResult('S', [$pending])))->toBe('--stop-on-pending')
            ->and((new StopConditions(onFailure: true))->reachedBy(new SpecificationResult('S', [$pending])))->toBeNull()
            ->and((new StopConditions())->reachedBy(new SpecificationResult('S', [$pending])))->toBeNull();
    });

    it("is not met by a passing example, whatever it stops on", function () {
        expect(StopConditions::fromProblems()->metBy(new ExampleResult('passes', [MatchResult::passed()])))->toBeFalse();
    });

    it("looks for a matching example anywhere under a spec result", function () {
        $failed = new ExampleResult('fails', [MatchResult::failed('a', 'b', 'Expected a to be b', __FILE__, __LINE__)]);
        $spec = new SpecificationResult('Spec', [new ContextResult('nested', [$failed])]);

        expect((new StopConditions(onFailure: true))->metBy($spec))->toBeTrue()
            ->and((new StopConditions(onError: true))->metBy($spec))->toBeFalse();
    });

    it("is met by a pending example only when stopping on pending", function () {
        $pending = new ExampleResult('pending', [], isPending: true);

        expect((new StopConditions(onPending: true))->metBy($pending))->toBeTrue()
            ->and((new StopConditions(onFailure: true, onSkipped: true))->metBy($pending))->toBeFalse();
    });

    it("is met by a skipped example only when stopping on skipped", function () {
        $skipped = new ExampleResult('skips', [], false, false, true);

        expect((new StopConditions(onSkipped: true))->metBy($skipped))->toBeTrue()
            ->and((new StopConditions(onFailure: true))->metBy($skipped))->toBeFalse();
    });

    it("is met by a failed step under a feature when stopping on failures, never by a passing one", function () {
        $feature = fn(string $state) => new FeatureResult('Feature', [
            new ScenarioResult('Scenario', [new StepResult('Then it runs', $state)]),
        ]);
        $stop = new StopConditions(onFailure: true);

        expect($stop->metBy($feature('failure')))->toBeTrue()
            ->and($stop->metBy($feature('passed')))->toBeFalse();
    });

    it("is met by a step that threw when stopping on failures or on errors", function () {
        $threw = new StepResult('Given a step', 'error');

        expect((new StopConditions(onFailure: true))->metBy($threw))->toBeTrue()
            ->and((new StopConditions(onError: true))->metBy($threw))->toBeTrue()
            ->and((new StopConditions(onSkipped: true))->metBy($threw))->toBeFalse();
    });

    it("is met by a pending or undefined step when stopping on pending, and by a step that skipped itself when stopping on skipped", function () {
        expect((new StopConditions(onPending: true))->metBy(new StepResult('Given a step', 'pending', 'later')))->toBeTrue()
            ->and((new StopConditions(onPending: true))->metBy(new StepResult('Given a step', 'undefined')))->toBeTrue()
            ->and((new StopConditions(onSkipped: true))->metBy(new StepResult('Given a printer', 'skipped', 'No printer here')))->toBeTrue()
            ->and((new StopConditions(onFailure: true))->metBy(new StepResult('Given a step', 'pending', 'later')))->toBeFalse();
    });

    it("is not met by a step skipped behind another, which stopped on its own account", function () {
        expect((new StopConditions(onSkipped: true))->metBy(new StepResult('Then it prints', 'skipped')))->toBeFalse();
    });

    it("is met by a step that raised a note of the kind it stops on", function () {
        $raising = function (int $severity): StepResult {
            $step = new StepResult('Given the old API', 'passed');
            $step->raised([['severity' => $severity, 'message' => 'noted', 'file' => 'a.php', 'line' => 1]]);

            return $step;
        };

        expect((new StopConditions(onWarning: true))->metBy($raising(E_USER_WARNING)))->toBeTrue()
            ->and((new StopConditions(onDeprecation: true))->metBy($raising(E_USER_DEPRECATED)))->toBeTrue()
            ->and((new StopConditions(onNotice: true))->metBy($raising(E_USER_NOTICE)))->toBeTrue()
            ->and((new StopConditions(onWarning: true, onNotice: true))->metBy($raising(E_USER_DEPRECATED)))->toBeFalse();
    });

    it("defaults to all false", function () {
        $stop = new StopConditions();
        expect($stop->onFailure)->toBeFalse()
            ->and($stop->onError)->toBeFalse()
            ->and($stop->onWarning)->toBeFalse()
            ->and($stop->onDeprecation)->toBeFalse()
            ->and($stop->onNotice)->toBeFalse()
            ->and($stop->onSkipped)->toBeFalse()
            ->and($stop->onPending)->toBeFalse()
            ->and($stop->any())->toBeFalse();
    });

    it("reports any() true when onFailure is set", function () {
        $stop = new StopConditions(onFailure: true);
        expect($stop->any())->toBeTrue();
    });

    it("reports any() true when onWarning is set", function () {
        $stop = new StopConditions(onWarning: true);
        expect($stop->any())->toBeTrue();
    });

    it("spells itself as the run options that would set it again", function () {
        expect((new StopConditions(onError: true, onPending: true, onSkipped: true))->options())->toBe(['--stop-on-error', '--stop-on-pending', '--stop-on-skipped'])
            ->and((new StopConditions())->options())->toBe([]);
    });

    it("creates fromProblems with all flags set", function () {
        $stop = StopConditions::fromProblems();
        expect($stop->onFailure)->toBeTrue()
            ->and($stop->onError)->toBeTrue()
            ->and($stop->onWarning)->toBeTrue()
            ->and($stop->onDeprecation)->toBeTrue()
            ->and($stop->onNotice)->toBeTrue()
            ->and($stop->onSkipped)->toBeTrue()
            ->and($stop->onPending)->toBeTrue()
            ->and($stop->any())->toBeTrue();
    });

});
