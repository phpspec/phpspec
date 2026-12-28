<?php

use PhpSpec\ProjectRoot;
use PhpSpec\Result\Kind;
use PhpSpec\Result\MatchResult;
use PhpSpec\Result\Note;
use PhpSpec\Result\NoteKind;
use PhpSpec\Result\ScenarioResult;
use PhpSpec\Result\State;
use PhpSpec\Result\StepResult;
use PhpSpec\StoryBDD\StepError;

describe(ScenarioResult::class, function () {
    it('returns the scenario title', function () {
        $result = new ScenarioResult('My Scenario', []);
        expect($result->getTitle())->toBe('My Scenario');
    });

    it('returns child step results', function () {
        $step = new StepResult('Given something', 'passed');
        $result = new ScenarioResult('My Scenario', [$step]);

        expect($result->getResults())->toBe([$step]);
    });

    it('is decided by its first step that fails the run, else by its first step left out on purpose, else it passed', function () {
        $failing = new StepResult('Then it adds', 'failure');
        $failing->setError(new StepError('Expected 1 to be 2', new \RuntimeException('Expected 1 to be 2')));
        $failing->setMatch(MatchResult::failed(1, 2, 'Expected 1 to be 2', __FILE__, $line = __LINE__));
        $hookBroke = new StepResult('Then it shows', 'error');
        $hookBroke->setError(StepError::fromReport('boom (in afterScenario)', 'RuntimeException', '/project/features/steps/hooks.php', 9));
        $verdict = fn(ScenarioResult $scenario) => [$scenario->state(), $scenario->message(), $scenario->reason()];

        expect($verdict(new ScenarioResult('Empty', [])))->toBe([State::Passed, null, null])
            ->and($verdict(new ScenarioResult('Passes', [new StepResult('Given a', 'passed'), new StepResult('Then b', 'passed')])))->toBe([State::Passed, null, null])
            ->and($verdict(new ScenarioResult('Waits, then lacks a step', [new StepResult('Given a', 'pending', 'not yet'), new StepResult('Then b', 'undefined')])))->toBe([State::Undefined, 'Undefined step: Then b', null])
            ->and($verdict(new ScenarioResult('Fails, then its teardown breaks', [new StepResult('Given a', 'passed'), $failing, new StepResult('When c', 'skipped'), $hookBroke])))->toBe([State::Failed, 'Expected 1 to be 2', null])
            ->and($verdict(new ScenarioResult('Waits, then its teardown breaks', [new StepResult('Given a', 'pending', 'later'), new StepResult('When c', 'skipped'), $hookBroke])))->toBe([State::Errored, 'boom (in afterScenario)', null])
            ->and($verdict(new ScenarioResult('Skipped by a hook', [new StepResult('Given a', 'skipped', 'no db'), new StepResult('Then b', 'skipped')])))->toBe([State::Skipped, null, 'no db'])
            ->and($verdict(new ScenarioResult('Waits', [new StepResult('Given a', 'pending', 'not yet'), new StepResult('Then b', 'skipped')])))->toBe([State::Pending, null, 'not yet']);
    });

    it('tells its outcome under the name it is given, written at its line in its feature file, with the step that decided it', function () {
        $root = ProjectRoot::at('/project');
        $pending = new StepResult('When it rounds', 'pending', 'not yet');
        $outcome = (new ScenarioResult('Rounds', [new StepResult('Given a', 'passed'), $pending], 12))->outcome(['Calc', 'Rounds'], '/project/features/calc.feature', $root);

        expect([$outcome->kind, $outcome->titles, $outcome->state, $outcome->reason, $outcome->step, (string) $outcome->writtenAt])->toBe([Kind::Scenario, ['Calc', 'Rounds'], State::Pending, 'not yet', 'When it rounds', 'features/calc.feature:12'])
            ->and((new ScenarioResult('Rebuilt', [], 0))->outcome(['Rebuilt'], '/project/features/calc.feature', $root)->writtenAt)->toBeNull();
    });

    it('tells in its outcome what each of its steps raised, in step order, naming the step', function () {
        $root = ProjectRoot::at('/project');
        $quiet = new StepResult('Given a', 'passed');
        $noisy = new StepResult('When it shouts', 'passed');
        $noisy->raised([['severity' => E_USER_DEPRECATED, 'message' => 'going away', 'file' => '/project/features/steps/calc.php', 'line' => 4]]);
        $last = new StepResult('Then it warns', 'passed');
        $last->raised([['severity' => E_USER_WARNING, 'message' => 'careful', 'file' => '/project/features/steps/calc.php', 'line' => 8]]);
        $told = array_map(
            static fn(Note $note): array => [$note->kind, $note->message, (string) $note->at, $note->step],
            (new ScenarioResult('Shouts', [$quiet, $noisy, $last]))->outcome(['Calc', 'Shouts'], '', $root)->notes,
        );

        expect($told)->toBe([
            [NoteKind::Deprecation, 'going away', 'features/steps/calc.php:4', 'When it shouts'],
            [NoteKind::Warning, 'careful', 'features/steps/calc.php:8', 'Then it warns'],
        ]);
    });

    it('names in its outcome the class of what its deciding step threw, when it errored', function () {
        $root = ProjectRoot::at('/project');
        $broken = new StepResult('When it divides', 'error');
        $broken->setError(new StepError('division by zero', new \DivisionByZeroError('division by zero')));
        $failing = new StepResult('Then it adds', 'failure');
        $failing->setError(new StepError('Expected 1 to be 2', new \RuntimeException('Expected 1 to be 2')));

        expect((new ScenarioResult('Divides', [$broken]))->outcome(['Divides'], '', $root)->errorType)->toBe('DivisionByZeroError')
            ->and((new ScenarioResult('Adds', [$failing]))->outcome(['Adds'], '', $root)->errorType)->toBeNull();
    });

    it('went wrong where the step that decided it did, and took as long as its steps', function () {
        $failing = new StepResult('Then it adds', 'failure');
        $failing->setMatch(MatchResult::failed(1, 2, 'Expected 1 to be 2', __FILE__, $line = __LINE__));
        $failing->setDuration(0.25);
        $passing = new StepResult('Given a', 'passed');
        $passing->setDuration(0.5);
        $scenario = new ScenarioResult('Fails', [$passing, $failing]);

        expect($scenario->decidingStep())->toBe($failing)
            ->and((string) $scenario->failedAt())->toBe(__FILE__ . ':' . $line)
            ->and($scenario->getDuration())->toBe(0.75)
            ->and((new ScenarioResult('Passes', [$passing]))->failedAt())->toBeNull();
    });
});
