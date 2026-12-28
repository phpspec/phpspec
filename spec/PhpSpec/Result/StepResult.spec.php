<?php

use PhpSpec\Result\MatchResult;
use PhpSpec\Result\State;
use PhpSpec\Result\StepResult;
use PhpSpec\StoryBDD\StepError;

describe(StepResult::class, function () {

    it("tracks its title", function () {
        $result = new StepResult("Given a step", "passed");
        expect($result->getTitle())->toBe("Given a step");
    });

    it("returns empty results array", function () {
        $result = new StepResult("Given a step", "passed");
        expect($result->getResults())->toBe([]);
    });

    it("detects passed state", function () {
        $result = new StepResult("Given a step", "passed");
        expect($result->isPassed())->toBeTrue()
            ->and($result->isFailure())->toBeFalse();
    });

    it("detects failed state", function () {
        $result = new StepResult("Given a step", "failure");
        expect($result->isFailure())->toBeTrue()
            ->and($result->isPassed())->toBeFalse();
    });

    it("detects pending state", function () {
        $result = new StepResult("Given a step", "pending");
        expect($result->isPending())->toBeTrue();
    });

    it("detects undefined state", function () {
        $result = new StepResult("Given a step", "undefined");
        expect($result->isUndefined())->toBeTrue();
    });

    it("detects skipped state", function () {
        $result = new StepResult("Given a step", "skipped");
        expect($result->isSkipped())->toBeTrue();
    });

    it("carries the reason it was left pending or skipped for, and none unless given one", function () {
        expect((new StepResult("When I pay", "pending", "Needs the payment gateway"))->getReason())->toBe("Needs the payment gateway")
            ->and((new StepResult("When I pay", "skipped", "No printer here"))->getReason())->toBe("No printer here")
            ->and((new StepResult("When I pay", "skipped"))->getReason())->toBeNull();
    });

    it("tells a step that skipped itself from one skipped behind another", function () {
        expect((new StepResult("Given a printer", "skipped", "No printer here"))->isSkippedForAReason())->toBeTrue()
            ->and((new StepResult("Then it prints", "skipped"))->isSkippedForAReason())->toBeFalse()
            ->and((new StepResult("Given a printer", "pending", "later"))->isSkippedForAReason())->toBeFalse();
    });

    it("is in the state its run left it in", function () {
        $states = array_map(fn(string $state) => (new StepResult("Given a step", $state))->state(), ['passed', 'failure', 'error', 'pending', 'undefined', 'skipped']);

        expect($states)->toBe([State::Passed, State::Failed, State::Errored, State::Pending, State::Undefined, State::Skipped]);
    });

    it("says what went wrong: its expectation or its error, and an undefined step as one", function () {
        $failing = new StepResult("Then it adds", "failure");
        $failing->setError(new StepError("Expected 1 to be 2", new \RuntimeException("Expected 1 to be 2")));
        $broken = new StepResult("When it divides", "error");
        $broken->setError(new StepError("division by zero", new \RuntimeException("division by zero")));

        expect($failing->message())->toBe("Expected 1 to be 2")
            ->and($broken->message())->toBe("division by zero")
            ->and((new StepResult("Given a missing step", "undefined"))->message())->toBe("Undefined step: Given a missing step")
            ->and((new StepResult("Given a step", "pending", "not yet"))->message())->toBeNull()
            ->and((new StepResult("Given a step", "passed"))->message())->toBeNull();
    });

    it("failed at its expectation, not where the runner wrapped it, and broke where its error says to look", function () {
        $failing = new StepResult("Then it adds", "failure");
        $failing->setError(new StepError("Expected 1 to be 2", new \RuntimeException("Expected 1 to be 2")));
        $failing->setMatch(MatchResult::failed(1, 2, "Expected 1 to be 2", __FILE__, $line = __LINE__));
        $broken = new StepResult("When it divides", "error");
        $broken->setError(StepError::fromReport("division by zero", "DivisionByZeroError", "/project/features/steps/calc.php", 4));

        expect((string) $failing->failedAt())->toBe(__FILE__ . ':' . $line)
            ->and((string) $broken->failedAt())->toBe('/project/features/steps/calc.php:4')
            ->and((new StepResult("Given a missing step", "undefined"))->failedAt())->toBeNull();
    });

    it("returns the state string", function () {
        $result = new StepResult("step", "pending");
        expect($result->getState())->toBe("pending");
    });

    it("stores and retrieves an error", function () {
        $result = new StepResult("step", "failure");
        $error = new StepError("boom", new \RuntimeException("boom"));
        $result->setError($error);
        expect($result->getError()->getMessage())->toBe("boom")
            ->and($result->getError()->getType())->toBe('RuntimeException');
    });

    it("returns null error by default", function () {
        $result = new StepResult("step", "passed");
        expect($result->getError())->toBeNull();
    });

    it("files the notes raised while it ran under their kinds, each once however often it was raised", function () {
        $result = new StepResult("Given a step", "passed");
        $deprecated = ['severity' => E_USER_DEPRECATED, 'message' => 'old', 'file' => 'a.php', 'line' => 3];

        $result->raised([
            ['severity' => E_USER_WARNING, 'message' => 'oops', 'file' => 'a.php', 'line' => 1],
            $deprecated,
            $deprecated,
            ['severity' => E_NOTICE, 'message' => 'info', 'file' => 'a.php', 'line' => 5],
        ]);

        expect(array_column($result->getWarnings(), 'message'))->toBe(['oops'])
            ->and($result->getDeprecations())->toBe([$deprecated])
            ->and(array_column($result->getNotices(), 'message'))->toBe(['info'])
            ->and($result->hasNotices())->toBeTrue();
    });

    it("records how long it ran", function () {
        $result = new StepResult("step", "passed");
        expect($result->getDuration())->toBe(0.0);

        $result->setDuration(0.25);
        expect($result->getDuration())->toBe(0.25);
    });

});
