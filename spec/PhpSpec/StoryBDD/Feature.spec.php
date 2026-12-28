<?php

use PhpSpec\Coverage\CoverageDriver;
use PhpSpec\Coverage\CoverageRegistry;
use PhpSpec\Coverage\PerExampleCollector;
use PhpSpec\StoryBDD\Feature;
use PhpSpec\StoryBDD\FeatureNode;
use PhpSpec\StoryBDD\TagExpression;
use PhpSpec\TitleFilter;
use PhpSpec\StoryBDD\ScenarioNode;
use PhpSpec\StoryBDD\ScenarioOutlineNode;
use PhpSpec\StoryBDD\StepNode;
use PhpSpec\StoryBDD\BackgroundNode;
use PhpSpec\StoryBDD\StepRegistry;
use PhpSpec\StoryBDD\HookRegistry;
use PhpSpec\StoryBDD\DataTable;
use PhpSpec\StoryBDD\DocStringType;
use PhpSpec\StoryBDD\ParameterType;
use PhpSpec\StoryBDD\StepTypes;
use PhpSpec\Result\FeatureResult;
use PhpSpec\Result\ScenarioResult;
use PhpSpec\Result\StepResult;
use PhpSpec\StopConditions;
use PhpSpec\StopRegistry;
use PhpSpec\Report\DoubleLabels;

final class FeatureSpecMoney
{
    public function __construct(public int $pence) {}
}

interface FeatureSpecClock {}

describe(Feature::class, function () {

    it("runs a passing scenario", function () {
        $registry = new StepRegistry();
        $registry->addStep("a precondition", function () {
            $this->value = 42;
        });
        $registry->addStep("I check the value", function () {});
        $registry->addStep("it should be {int}", function ($n) {
            expect((int) $n)->toBe($this->value);
        });

        $feature = new Feature('test.feature', new FeatureNode(
            'Test',
            '',
            null,
            [new ScenarioNode('Passing', [
                new StepNode('Given', 'a precondition'),
                new StepNode('When', 'I check the value'),
                new StepNode('Then', 'it should be 42'),
            ])]
        ), $registry, new HookRegistry());

        $result = $feature->run();
        expect($result)->toBeAnInstanceOf(FeatureResult::class)
            ->and($result->getTitle())->toBe('Test');

        $scenarios = $result->getResults();
        expect($scenarios)->toHaveCount(1)
            ->and($scenarios[0])->toBeAnInstanceOf(ScenarioResult::class);

        $steps = $scenarios[0]->getResults();
        expect($steps)->toHaveCount(3)
            ->and($steps[0]->isPassed())->toBeTrue()
            ->and($steps[1]->isPassed())->toBeTrue()
            ->and($steps[2]->isPassed())->toBeTrue();
    });

    it("numbers the doubles of each scenario from one, and leaves the example it runs inside its doubles' names", function () {
        $outer = mock(FeatureSpecClock::class);
        $named = DoubleLabels::of($outer);
        $shown = [];
        $registry = new StepRegistry();
        $registry->addStep("a clock", function () use (&$shown) {
            $shown[] = DoubleLabels::of(mock(FeatureSpecClock::class));
        });
        $scenario = fn (string $title) => new ScenarioNode($title, [new StepNode('Given', 'a clock')]);

        (new Feature('test.feature', new FeatureNode('Clocks', '', null, [$scenario('One'), $scenario('Two')]), $registry, new HookRegistry()))->run();

        expect($shown)->toBe(['FeatureSpecClock double #1', 'FeatureSpecClock double #1'])
            ->and(DoubleLabels::of($outer))->toBe($named);
    });

    it("records how long each step ran, and nothing for a step it never ran", function () {
        $registry = new StepRegistry();
        $registry->addStep("a slow step", function () {
            usleep(2000);
        });

        $feature = new Feature('test.feature', new FeatureNode(
            'Test',
            '',
            null,
            [new ScenarioNode('Timing', [
                new StepNode('Given', 'a slow step'),
                new StepNode('When', 'nobody defined this'),
            ])]
        ), $registry, new HookRegistry());

        $steps = $feature->run()->getResults()[0]->getResults();
        expect($steps[0]->getDuration())->toBeGreaterThan(0)
            ->and($steps[1]->getDuration())->toBe(0.0);
    });

    it("runs no more scenarios once a stop condition is met", function () {
        $registry = new StepRegistry();
        $registry->addStep("a breaking step", function () {
            throw new \RuntimeException("boom");
        });
        $ran = false;
        $registry->addStep("a later step", function () use (&$ran) {
            $ran = true;
        });

        $feature = new Feature('test.feature', new FeatureNode(
            'Halting',
            '',
            null,
            [
                new ScenarioNode('Breaks', [new StepNode('Given', 'a breaking step')]),
                new ScenarioNode('Should not run', [new StepNode('Given', 'a later step')]),
            ]
        ), $registry, new HookRegistry());

        StopRegistry::activate(new StopConditions(onFailure: true));

        try {
            $scenarios = $feature->run()->getResults();
        } finally {
            StopRegistry::reset();
        }

        expect($scenarios)->toHaveCount(1)
            ->and($ran)->toBeFalse();
    });

    it("marks undefined steps", function () {
        $feature = new Feature('test.feature', new FeatureNode(
            'Undefined',
            '',
            null,
            [new ScenarioNode('Missing', [
                new StepNode('Given', 'no such step'),
            ])]
        ), new StepRegistry(), new HookRegistry());

        $result = $feature->run();
        $steps = $result->getResults()[0]->getResults();
        expect($steps[0]->isUndefined())->toBeTrue();
    });

    it("marks pending steps, keeping the reason they gave", function () {
        $registry = new StepRegistry();
        $registry->addStep("a pending step", function () {
            pending('Needs the payment gateway');
        });

        $feature = new Feature('test.feature', new FeatureNode(
            'Pending',
            '',
            null,
            [new ScenarioNode('Pending', [
                new StepNode('Given', 'a pending step'),
            ])]
        ), $registry, new HookRegistry());

        $result = $feature->run();
        $steps = $result->getResults()[0]->getResults();
        expect($steps[0]->isPending())->toBeTrue()
            ->and($steps[0]->getReason())->toBe('Needs the payment gateway');
    });

    it("marks a throwing step as an error, not a failure, and skips remaining", function () {
        $registry = new StepRegistry();
        $registry->addStep("a failing step", function () {
            throw new \RuntimeException("boom");
        });
        $registry->addStep("a following step", function () {});

        $feature = new Feature('test.feature', new FeatureNode(
            'Failing',
            '',
            null,
            [new ScenarioNode('Fails', [
                new StepNode('Given', 'a failing step'),
                new StepNode('Then', 'a following step'),
            ])]
        ), $registry, new HookRegistry());

        $result = $feature->run();
        $steps = $result->getResults()[0]->getResults();
        expect($steps[0]->isError())->toBeTrue()
            ->and($steps[0]->isFailure())->toBeFalse()
            ->and($steps[0]->getError()->getMessage())->toBe("boom")
            ->and($steps[1]->isSkipped())->toBeTrue();
    });

    // The expectation a step fails on is kept on its result: specified end to
    // end in features/scenarios/cli/agent-format.feature, because an expectation
    // that fails inside a nested feature run is also collected by the example
    // running it, which would fail this spec for the wrong reason.
    it("leaves a thrown step without an expectation, since none was made", function () {
        $registry = new StepRegistry();
        $registry->addStep("a throwing step", function () {
            throw new \RuntimeException("boom");
        });

        $feature = new Feature('test.feature', new FeatureNode(
            'Throwing',
            '',
            null,
            [new ScenarioNode('Throws', [
                new StepNode('Given', 'a throwing step'),
            ])]
        ), $registry, new HookRegistry());

        $result = $feature->run();

        expect($result->getResults()[0]->getResults()[0]->getMatch())->toBeNull();
    });

    it("captures the PHP notes raised inside a step under their kinds, instead of leaking them", function () {
        $registry = new StepRegistry();
        $registry->addStep("a noisy step", function () {
            trigger_error("watch out", E_USER_WARNING);
            trigger_error("going away", E_USER_DEPRECATED);
            trigger_error("for the record", E_USER_NOTICE);
        });

        $feature = new Feature('test.feature', new FeatureNode(
            'Noisy',
            '',
            null,
            [new ScenarioNode('Warns', [
                new StepNode('Given', 'a noisy step'),
            ])]
        ), $registry, new HookRegistry());

        $result = $feature->run();
        $step = $result->getResults()[0]->getResults()[0];
        expect($step->isPassed())->toBeTrue()
            ->and($step->getWarnings())->toHaveLength(1)
            ->and($step->getWarnings()[0]['message'])->toBe("watch out")
            ->and($step->getDeprecations()[0]['message'])->toBe("going away")
            ->and($step->getNotices()[0]['message'])->toBe("for the record");
    });

    it("skips remaining steps after a skipped step", function () {
        $registry = new StepRegistry();
        $registry->addStep("a skipped step", function () {
            skip("environment not available");
        });
        $ran = false;
        $registry->addStep("a following step", function () use (&$ran) {
            $ran = true;
        });

        $feature = new Feature('test.feature', new FeatureNode(
            'Skipping',
            '',
            null,
            [new ScenarioNode('Skips', [
                new StepNode('When', 'a skipped step'),
                new StepNode('Then', 'a following step'),
            ])]
        ), $registry, new HookRegistry());

        $result = $feature->run();
        $steps = $result->getResults()[0]->getResults();
        expect($steps[0]->isSkipped())->toBeTrue()
            ->and($steps[0]->getReason())->toBe('environment not available')
            ->and($steps[1]->isSkipped())->toBeTrue()
            ->and($steps[1]->getReason())->toBeNull()
            ->and($ran)->toBeFalse();
    });

    it("reduces to the scenarios matching a title filter", function () {
        $registry = new StepRegistry();
        $registry->addStep("a step", function () {});

        $feature = new Feature('test.feature', new FeatureNode(
            'Paths',
            '',
            null,
            [
                new ScenarioNode('Wanted path', [new StepNode('Given', 'a step')]),
                new ScenarioNode('Other path', [new StepNode('Given', 'a step')]),
            ]
        ), $registry, new HookRegistry());

        $reduced = $feature->withScenariosMatching(new TitleFilter('Wanted'));

        $scenarios = $reduced->run()->getResults();
        expect($scenarios)->toHaveCount(1)
            ->and($scenarios[0]->getTitle())->toBe('Wanted path');
    });

    it("reduces to the scenarios whose tags match, a scenario carrying its feature's tags too", function () {
        $registry = new StepRegistry();
        $registry->addStep('a step', function () {});
        $feature = new Feature('test.feature', new FeatureNode(
            'Tagged',
            '',
            null,
            [
                new ScenarioNode('Quick', [new StepNode('Given', 'a step')], ['smoke']),
                new ScenarioNode('Unfinished', [new StepNode('Given', 'a step')], ['smoke', 'wip']),
                new ScenarioNode('Plain', [new StepNode('Given', 'a step')]),
            ],
            ['checkout'],
        ), $registry, new HookRegistry());

        $smoke = $feature->withScenariosTagged(new TagExpression('@smoke and not @wip'));
        expect(array_map(static fn($s) => $s->getTitle(), $smoke->run()->getResults()))->toBe(['Quick']);

        $whole = $feature->withScenariosTagged(new TagExpression('@checkout'));
        expect($whole->run()->getResults())->toHaveCount(3);

        expect($feature->withScenariosTagged(new TagExpression('@nightly')))->toBeNull();
    });

    it("reduces to null when no scenario title matches the filter", function () {
        $feature = new Feature('test.feature', new FeatureNode(
            'Paths',
            '',
            null,
            [new ScenarioNode('Only path', [new StepNode('Given', 'a step')])]
        ), new StepRegistry(), new HookRegistry());

        expect($feature->withScenariosMatching(new TitleFilter('nothing here')))->toBeNull();
    });

    it("shares world across steps in a scenario", function () {
        $registry = new StepRegistry();
        $registry->addStep("I set name to {string}", function ($name) {
            $this->name = $name;
        });
        $registry->addStep("name should be {string}", function ($expected) {
            expect($this->name)->toBe($expected);
        });

        $feature = new Feature('test.feature', new FeatureNode(
            'World',
            '',
            null,
            [new ScenarioNode('Shared state', [
                new StepNode('Given', 'I set name to "Alice"'),
                new StepNode('Then', 'name should be "Alice"'),
            ])]
        ), $registry, new HookRegistry());

        $result = $feature->run();
        $steps = $result->getResults()[0]->getResults();
        expect($steps[0]->isPassed())->toBeTrue()
            ->and($steps[1]->isPassed())->toBeTrue();
    });

    it("runs background steps before each scenario", function () {
        $registry = new StepRegistry();
        $registry->addStep("a common setup", function () {
            $this->setup = true;
        });
        $registry->addStep("setup is done", function () {
            expect($this->setup)->toBeTrue();
        });

        $background = new BackgroundNode([
            new StepNode('Given', 'a common setup'),
        ]);

        $feature = new Feature('test.feature', new FeatureNode(
            'Background',
            '',
            $background,
            [new ScenarioNode('Uses background', [
                new StepNode('Then', 'setup is done'),
            ])]
        ), $registry, new HookRegistry());

        $result = $feature->run();
        $steps = $result->getResults()[0]->getResults();
        expect($steps[0]->isPassed())->toBeTrue()
            ->and($steps[1]->isPassed())->toBeTrue();
    });

    context('notes raised outside the steps', function () {
        this('shop', fn() => function (HookRegistry $hooks, array $loading = []): FeatureResult {
            $registry = new StepRegistry();
            $registry->addStep('a customer', fn() => null);
            $registry->addStep('a basket', fn() => null);

            return (new Feature('shop.feature', new FeatureNode('Shop', '', null, [
                new ScenarioNode('First', [new StepNode('Given', 'a customer'), new StepNode('And', 'a basket')]),
                new ScenarioNode('Second', [new StepNode('Given', 'a customer'), new StepNode('And', 'a basket')]),
            ]), $registry, $hooks, loading: $loading))->run();
        });

        this('messages', fn() => fn(StepResult $step): array => array_column([...$step->getWarnings(), ...$step->getNotices(), ...$step->getDeprecations()], 'message'));

        it('reports what its steps files and its beforeFeature raised on its first step, and its afterFeature on its last', function () {
            $hooks = new HookRegistry();
            $hooks->addBeforeFeature(fn() => trigger_error('the feature sets up', E_USER_WARNING));
            $hooks->addAfterFeature(fn() => trigger_error('the feature tears down', E_USER_NOTICE));

            [$first, $second] = ($this->shop)($hooks, [['severity' => E_USER_DEPRECATED, 'message' => 'the steps load', 'file' => 'features/steps/shop.steps.php', 'line' => 2]])->getResults();

            expect(($this->messages)($first->getResults()[0]))->toBe(['the feature sets up', 'the steps load'])
                ->and(($this->messages)($second->getResults()[1]))->toBe(['the feature tears down'])
                ->and([...($this->messages)($first->getResults()[1]), ...($this->messages)($second->getResults()[0])])->toBe([]);
        });

        it('reports what a scenario\'s hooks raise on its first step and on its last', function () {
            $hooks = new HookRegistry();
            $hooks->addBeforeScenario(fn() => trigger_error('the scenario sets up', E_USER_WARNING));
            $hooks->addAfterScenario(fn() => trigger_error('the scenario tears down', E_USER_NOTICE));

            foreach (($this->shop)($hooks)->getResults() as $scenario) {
                expect(($this->messages)($scenario->getResults()[0]))->toBe(['the scenario sets up'])
                    ->and(($this->messages)($scenario->getResults()[1]))->toBe(['the scenario tears down']);
            }
        });

        it('reports what a step\'s beforeStep and afterStep raise on that step', function () {
            $hooks = new HookRegistry();
            $hooks->addBeforeStep(fn() => trigger_error('the step sets up', E_USER_WARNING));
            $hooks->addAfterStep(fn() => trigger_error('the step tears down', E_USER_NOTICE));

            foreach (($this->shop)($hooks)->getResults() as $scenario) {
                foreach ($scenario->getResults() as $step) {
                    expect(($this->messages)($step))->toBe(['the step sets up', 'the step tears down']);
                }
            }
        });
    });

    it("runs beforeScenario hooks", function () {
        $registry = new StepRegistry();
        $registry->addStep("the hook ran", function () {
            expect($this->hookRan)->toBeTrue();
        });

        $hooks = new HookRegistry();
        $hooks->addBeforeScenario(function () {
            $this->hookRan = true;
        });

        $feature = new Feature('test.feature', new FeatureNode(
            'Hooks',
            '',
            null,
            [new ScenarioNode('With hook', [
                new StepNode('Then', 'the hook ran'),
            ])]
        ), $registry, $hooks);

        $result = $feature->run();
        $steps = $result->getResults()[0]->getResults();
        expect($steps[0]->isPassed())->toBeTrue();
    });

    it("keeps what a scenario's hooks hand over about it, its teardown's read once that is done", function () {
        $registry = new StepRegistry();
        $registry->addStep("a step that fails", function () {
            \PhpSpec\attach('ran', 'from the step');
            throw new \RuntimeException('boom');
        });
        $hooks = new HookRegistry();
        $hooks->addBeforeScenario(function () {
            \PhpSpec\attach('set up', 'from beforeScenario');
        });
        $hooks->addAfterScenario(function () {
            \PhpSpec\attach('torn down', 'from afterScenario');
        });

        $feature = new Feature('test.feature', new FeatureNode(
            'Attached',
            '',
            null,
            [new ScenarioNode('Fails', [new StepNode('Given', 'a step that fails')])]
        ), $registry, $hooks);

        expect($feature->run()->getResults()[0]->getAttachments())->toBe(['set up' => 'from beforeScenario', 'ran' => 'from the step', 'torn down' => 'from afterScenario']);
    });

    it("hands what a beforeFeature handed over to each scenario that fails, the scenario's own winning", function () {
        $registry = new StepRegistry();
        $registry->addStep("a failing step", fn() => throw new \RuntimeException('boom'));
        $registry->addStep("a passing step", function () {});
        $registry->addStep("a failing step on its own port", function () {
            \PhpSpec\attach('port', '7070');
            throw new \RuntimeException('boom');
        });
        $hooks = new HookRegistry();
        $hooks->addBeforeFeature(function () {
            \PhpSpec\attach('log', 'booted');
            \PhpSpec\attach('port', '8080');
        });

        $feature = new Feature('test.feature', new FeatureNode('Server', '', null, [
            new ScenarioNode('Answers', [new StepNode('Given', 'a failing step')]),
            new ScenarioNode('Passes', [new StepNode('Given', 'a passing step')]),
            new ScenarioNode('Queues', [new StepNode('Given', 'a failing step on its own port')]),
        ]), $registry, $hooks);

        expect(array_map(fn($scenario) => $scenario->getAttachments(), $feature->run()->getResults()))->toBe([
            ['log' => 'booted', 'port' => '8080'],
            [],
            ['log' => 'booted', 'port' => '7070'],
        ]);
    });

    it("puts what a beforeFeature that did not pass handed over on the first scenario, once", function () {
        $registry = new StepRegistry();
        $registry->addStep("a step", function () {});
        $skipping = new HookRegistry();
        $skipping->addBeforeFeature(function () {
            \PhpSpec\attach('network', 'no route to host');
            skip('no network');
        });
        $throwing = new HookRegistry();
        $throwing->addBeforeFeature(function () {
            \PhpSpec\attach('log', 'port taken');
            throw new \RuntimeException('would not start');
        });
        $node = new FeatureNode('Remote', '', null, [
            new ScenarioNode('Fetches', [new StepNode('Given', 'a step')]),
            new ScenarioNode('Posts', [new StepNode('Given', 'a step')]),
        ]);

        expect(array_map(fn($scenario) => $scenario->getAttachments(), (new Feature('test.feature', $node, $registry, $skipping))->run()->getResults()))->toBe([['network' => 'no route to host'], []])
            ->and(array_map(fn($scenario) => $scenario->getAttachments(), (new Feature('test.feature', $node, $registry, $throwing))->run()->getResults()))->toBe([['log' => 'port taken'], []]);
    });

    it("puts what the setup, the last scenario and a broken afterFeature handed over on that scenario, the later winning", function () {
        $registry = new StepRegistry();
        $registry->addStep("a failing step on its own port", function () {
            \PhpSpec\attach('port', '7070');
            throw new \RuntimeException('boom');
        });
        $hooks = new HookRegistry();
        $hooks->addBeforeFeature(function () {
            \PhpSpec\attach('log', 'booted');
            \PhpSpec\attach('port', '8080');
            \PhpSpec\attach('state', 'up');
        });
        $hooks->addAfterFeature(function () {
            \PhpSpec\attach('state', 'stuck');
            throw new \RuntimeException('would not stop');
        });

        $feature = new Feature('test.feature', new FeatureNode('Server', '', null, [
            new ScenarioNode('Queues', [new StepNode('Given', 'a failing step on its own port')]),
        ]), $registry, $hooks);

        expect($feature->run()->getResults()[0]->getAttachments())->toBe(['log' => 'booted', 'port' => '7070', 'state' => 'stuck']);
    });

    it("runs multiple scenarios independently", function () {
        $registry = new StepRegistry();
        $registry->addStep("I set value to {int}", function ($n) {
            $this->value = (int) $n;
        });
        $registry->addStep("value is {int}", function ($n) {
            expect($this->value)->toBe((int) $n);
        });

        $feature = new Feature('test.feature', new FeatureNode(
            'Multi',
            '',
            null,
            [
                new ScenarioNode('First', [
                    new StepNode('Given', 'I set value to 1'),
                    new StepNode('Then', 'value is 1'),
                ]),
                new ScenarioNode('Second', [
                    new StepNode('Given', 'I set value to 2'),
                    new StepNode('Then', 'value is 2'),
                ]),
            ]
        ), $registry, new HookRegistry());

        $result = $feature->run();
        expect($result->getResults())->toHaveCount(2)
            ->and($result->getResults()[0]->getTitle())->toBe('First')
            ->and($result->getResults()[1]->getTitle())->toBe('Second');
    });

    it("expands scenario outlines into concrete scenarios", function () {
        $registry = new StepRegistry();
        $registry->addStep("there are {int} cucumbers", function ($n) {
            $this->count = (int) $n;
        });
        $registry->addStep("I eat {int} cucumbers", function ($n) {
            $this->count -= (int) $n;
        });
        $registry->addStep("I should have {int} cucumbers", function ($n) {
            expect($this->count)->toBe((int) $n);
        });

        $outline = new ScenarioOutlineNode('Eating', [
            new StepNode('Given', 'there are <start> cucumbers'),
            new StepNode('When', 'I eat <eat> cucumbers'),
            new StepNode('Then', 'I should have <left> cucumbers'),
        ], [], new DataTable([
            ['start', 'eat', 'left'],
            ['12', '5', '7'],
            ['20', '5', '15'],
        ]));

        $feature = new Feature('test.feature', new FeatureNode(
            'Outlines',
            '',
            null,
            [$outline]
        ), $registry, new HookRegistry());

        $result = $feature->run();
        $scenarios = $result->getResults();
        expect($scenarios)->toHaveCount(2)
            ->and($scenarios[0]->getTitle())->toContain('12')
            ->and($scenarios[1]->getTitle())->toContain('20');

        foreach ($scenarios as $scenario) {
            foreach ($scenario->getResults() as $step) {
                expect($step->isPassed())->toBeTrue();
            }
        }
    });

    it("runs beforeStep hooks", function () {
        $registry = new StepRegistry();
        $registry->addStep("a step", function () {
            expect($this->stepPrepped)->toBeTrue();
        });

        $hooks = new HookRegistry();
        $hooks->addBeforeStep(function () {
            $this->stepPrepped = true;
        });

        $feature = new Feature('test.feature', new FeatureNode(
            'StepHooks',
            '',
            null,
            [new ScenarioNode('With step hook', [
                new StepNode('Given', 'a step'),
            ])]
        ), $registry, $hooks);

        $result = $feature->run();
        $steps = $result->getResults()[0]->getResults();
        expect($steps[0]->isPassed())->toBeTrue();
    });

    it("runs afterScenario hooks after the steps, even when a step fails", function () {
        $log = [];
        $registry = new StepRegistry();
        $registry->addStep("a passing step", function () use (&$log) {
            $log[] = 'step';
        });
        $registry->addStep("a failing step", function () {
            throw new \RuntimeException("boom");
        });

        $hooks = new HookRegistry();
        $hooks->addAfterScenario(function () use (&$log) {
            $log[] = 'afterScenario';
        });

        $feature = new Feature('test.feature', new FeatureNode(
            'ScenarioTeardown',
            '',
            null,
            [
                new ScenarioNode('Passes', [new StepNode('Given', 'a passing step')]),
                new ScenarioNode('Fails', [new StepNode('Given', 'a failing step')]),
            ]
        ), $registry, $hooks);

        $feature->run();
        expect($log)->toBe(['step', 'afterScenario', 'afterScenario']);
    });

    it("runs no step after a pending or undefined one, and keeps each later one no definition matches undefined", function () {
        $registry = new StepRegistry();
        $ran = [];
        $registry->addStep("a pending step", function () {
            pending('Wait');
        });
        $registry->addStep("a following step", function () use (&$ran) {
            $ran[] = 'following';
        });

        $feature = new Feature('test.feature', new FeatureNode(
            'Stopping',
            '',
            null,
            [
                new ScenarioNode('Waits', [
                    new StepNode('Given', 'a pending step'),
                    new StepNode('Then', 'a following step'),
                    new StepNode('And', 'a step nobody wrote'),
                ]),
                new ScenarioNode('Lacks a step', [
                    new StepNode('Given', 'a step nobody wrote'),
                    new StepNode('Then', 'a following step'),
                ]),
            ]
        ), $registry, new HookRegistry());

        [$waits, $lacks] = $feature->run()->getResults();

        expect($ran)->toBe([])
            ->and(array_map(fn($step) => [$step->isPending(), $step->isSkipped(), $step->isUndefined()], $waits->getResults()))->toBe([[true, false, false], [false, true, false], [false, false, true]])
            ->and(array_map(fn($step) => [$step->isSkipped(), $step->isUndefined()], $lacks->getResults()))->toBe([[false, true], [true, false]]);
    });

    it("keeps a step no definition matches undefined behind a beforeScenario hook that broke", function () {
        $registry = new StepRegistry();
        $registry->addStep("a defined step", function () {});
        $hooks = new HookRegistry();
        $hooks->addBeforeScenario(function () {
            throw new \RuntimeException('database down');
        });

        $feature = new Feature('test.feature', new FeatureNode(
            'Held',
            '',
            null,
            [new ScenarioNode('Held', [
                new StepNode('Given', 'a defined step'),
                new StepNode('Then', 'a defined step'),
                new StepNode('And', 'a step nobody wrote'),
            ])]
        ), $registry, $hooks);

        $steps = $feature->run()->getResults()[0]->getResults();

        expect($steps[0]->isError())->toBeTrue()
            ->and($steps[1]->isSkipped())->toBeTrue()
            ->and($steps[2]->isUndefined())->toBeTrue();
    });

    it("runs no step hook around a step no definition matches, so one that throws leaves it undefined", function () {
        $ran = [];
        $hooks = new HookRegistry();
        $hooks->addBeforeStep(function () use (&$ran) {
            $ran[] = 'before';
        });
        $hooks->addAfterStep(function () use (&$ran) {
            $ran[] = 'after';
            throw new \RuntimeException('log full');
        });

        $feature = new Feature('test.feature', new FeatureNode(
            'Gap',
            '',
            null,
            [new ScenarioNode('Unwritten', [new StepNode('Given', 'a step nobody wrote')])]
        ), new StepRegistry(), $hooks);

        $steps = $feature->run()->getResults()[0]->getResults();

        expect($ran)->toBe([])
            ->and($steps[0]->isUndefined())->toBeTrue();
    });

    it("runs afterStep hooks after each executed step but not for cascade-skipped ones", function () {
        $log = [];
        $registry = new StepRegistry();
        $registry->addStep("a failing step", function () use (&$log) {
            $log[] = 'failing step';
            throw new \RuntimeException("boom");
        });
        $registry->addStep("a following step", function () use (&$log) {
            $log[] = 'following step';
        });

        $hooks = new HookRegistry();
        $hooks->addAfterStep(function () use (&$log) {
            $log[] = 'afterStep';
        });

        $feature = new Feature('test.feature', new FeatureNode(
            'StepTeardown',
            '',
            null,
            [new ScenarioNode('Fails midway', [
                new StepNode('Given', 'a failing step'),
                new StepNode('Then', 'a following step'),
            ])]
        ), $registry, $hooks);

        $feature->run();
        expect($log)->toBe(['failing step', 'afterStep']);
    });

    it("runs afterFeature hooks once after all scenarios", function () {
        $log = [];
        $registry = new StepRegistry();
        $registry->addStep("a step", function () use (&$log) {
            $log[] = 'step';
        });

        $hooks = new HookRegistry();
        $hooks->addAfterFeature(function () use (&$log) {
            $log[] = 'afterFeature';
        });

        $feature = new Feature('test.feature', new FeatureNode(
            'FeatureTeardown',
            '',
            null,
            [
                new ScenarioNode('First', [new StepNode('Given', 'a step')]),
                new ScenarioNode('Second', [new StepNode('Given', 'a step')]),
            ]
        ), $registry, $hooks);

        $feature->run();
        expect($log)->toBe(['step', 'step', 'afterFeature']);
    });

    it("skips remaining background steps after failure", function () {
        $registry = new StepRegistry();
        $registry->addStep("a failing background step", function () {
            throw new \RuntimeException("bg fail");
        });
        $registry->addStep("a second background step", function () {});
        $registry->addStep("a scenario step", function () {});

        $background = new BackgroundNode([
            new StepNode('Given', 'a failing background step'),
            new StepNode('And', 'a second background step'),
        ]);

        $feature = new Feature('test.feature', new FeatureNode(
            'BgFail',
            '',
            $background,
            [new ScenarioNode('After bg fail', [
                new StepNode('Then', 'a scenario step'),
            ])]
        ), $registry, new HookRegistry());

        $result = $feature->run();
        $steps = $result->getResults()[0]->getResults();
        expect($steps[0]->isError())->toBeTrue()
            ->and($steps[1]->isSkipped())->toBeTrue()
            ->and($steps[2]->isSkipped())->toBeTrue();
    });

    it("exposes the feature path", function () {
        $feature = new Feature('/path/to/test.feature', new FeatureNode(
            'Path',
            '',
            null,
            []
        ), new StepRegistry(), new HookRegistry());

        expect($feature->getPath())->toBe('/path/to/test.feature');
    });

    it("passes data table to step callback", function () {
        $registry = new StepRegistry();
        $receivedTable = null;
        $registry->addStep("the following users:", function (DataTable $table) use (&$receivedTable) {
            $receivedTable = $table;
        });

        $table = new DataTable([
            ['name', 'age'],
            ['Alice', '30'],
            ['Bob', '25'],
        ]);

        $feature = new Feature('test.feature', new FeatureNode(
            'Tables',
            '',
            null,
            [new ScenarioNode('With table', [
                new StepNode('Given', 'the following users:', $table),
            ])]
        ), $registry, new HookRegistry());

        $result = $feature->run();
        $steps = $result->getResults()[0]->getResults();
        expect($steps[0]->isPassed())->toBeTrue()
            ->and($receivedTable)->toBeAnInstanceOf(DataTable::class)
            ->and($receivedTable)->toHaveCount(2)
            ->and($receivedTable[0]['name'])->toBe('Alice');
    });

    it("passes doc string to step callback", function () {
        $registry = new StepRegistry();
        $receivedDoc = null;
        $registry->addStep("the following payload:", function (string $doc) use (&$receivedDoc) {
            $receivedDoc = $doc;
        });

        $feature = new Feature('test.feature', new FeatureNode(
            'DocStrings',
            '',
            null,
            [new ScenarioNode('With doc', [
                new StepNode('Given', 'the following payload:', null, '{"name": "Alice"}'),
            ])]
        ), $registry, new HookRegistry());

        $result = $feature->run();
        $steps = $result->getResults()[0]->getResults();
        expect($steps[0]->isPassed())->toBeTrue()
            ->and($receivedDoc)->toBe('{"name": "Alice"}');
    });

    it("makes a step's typed parameters through the types it was given", function () {
        $registry = new StepRegistry();
        $received = [];
        $registry->addStep('a stamp worth {int} pence', function (FeatureSpecMoney $value) use (&$received) {
            $received[] = $value;
        });
        $registry->addStep('the settings:', function (array $json) use (&$received) {
            $received[] = $json;
        });
        $types = StepTypes::of(
            new ReflectionFunction(#[ParameterType] fn(string $pence): FeatureSpecMoney => new FeatureSpecMoney((int) $pence)),
            new ReflectionFunction(#[DocStringType('json')] fn(string $text): array => json_decode($text, true)),
        );

        $feature = new Feature('test.feature', new FeatureNode('Types', '', null, [
            new ScenarioNode('Typed', [
                new StepNode('Given', 'a stamp worth 85 pence'),
                new StepNode('And', 'the settings:', null, '{"debug": true}'),
            ]),
        ]), $registry, new HookRegistry(), $types);

        expect($feature->run()->getResults()[0]->getResults()[1]->isPassed())->toBeTrue()
            ->and($received)->toBeLike([new FeatureSpecMoney(85), ['debug' => true]]);
    });

    it("passes both doc string and data table to step callback", function () {
        $registry = new StepRegistry();
        $receivedDoc = null;
        $receivedTable = null;
        $registry->addStep("a step with both:", function (string $doc, DataTable $table) use (&$receivedDoc, &$receivedTable) {
            $receivedDoc = $doc;
            $receivedTable = $table;
        });

        $table = new DataTable([
            ['key'],
            ['val'],
        ]);

        $feature = new Feature('test.feature', new FeatureNode(
            'Both',
            '',
            null,
            [new ScenarioNode('Both', [
                new StepNode('Given', 'a step with both:', $table, 'some text'),
            ])]
        ), $registry, new HookRegistry());

        $result = $feature->run();
        $steps = $result->getResults()[0]->getResults();
        expect($steps[0]->isPassed())->toBeTrue()
            ->and($receivedDoc)->toBe('some text')
            ->and($receivedTable)->toBeAnInstanceOf(DataTable::class);
    });

    context('under coverage', function () {

        // The run's own collector, when coverage of this suite is being
        // taken, is put back for the examples after these.
        beforeEach(function () {
            $this->collecting = CoverageRegistry::collector();
        });

        afterEach(function () {
            $this->collecting === null ? CoverageRegistry::reset() : CoverageRegistry::activate($this->collecting);
        });

        it('collects around each scenario and its own hooks, crediting it by feature and scenario title', function (CoverageDriver $driver) {
            $log = [];
            allow($driver->start())->toReturnUsing(function () use (&$log) {
                $log[] = 'coverage start';
            });
            allow($driver->stop())->toReturnUsing(function () use (&$log) {
                $log[] = 'coverage stop';

                return ['/project/src/App/Basket.php' => [9 => 1]];
            });
            $hooks = new HookRegistry();
            $hooks->addBeforeFeature(function () use (&$log) {
                $log[] = 'beforeFeature';
            });
            $hooks->addBeforeScenario(function () use (&$log) {
                $log[] = 'beforeScenario';
            });
            $hooks->addAfterScenario(function () use (&$log) {
                $log[] = 'afterScenario';
            });
            $hooks->addAfterFeature(function () use (&$log) {
                $log[] = 'afterFeature';
            });
            $registry = new StepRegistry();
            $registry->addStep('a basket', function () use (&$log) {
                $log[] = 'step';
            });
            $collector = new PerExampleCollector($driver);
            CoverageRegistry::activate($collector);

            (new Feature('features/shopping.feature', new FeatureNode('Shopping', '', null, [
                new ScenarioNode('a basket', [new StepNode('Given', 'a basket')]),
            ]), $registry, $hooks))->run();

            expect($log)->toBe(['beforeFeature', 'coverage start', 'beforeScenario', 'step', 'afterScenario', 'coverage stop', 'afterFeature'])
                ->and($collector->linesOf('/project/src/App/Basket.php')[9])->toBe(['features/shopping.feature::Shopping > a basket']);
        });

        it('credits each row of an outline as a scenario of its own', function (CoverageDriver $driver) {
            allow($driver->start());
            allow($driver->stop())->toReturn([]);
            $registry = new StepRegistry();
            $registry->addStep('{int} items', function () {});
            $collector = new PerExampleCollector($driver);
            CoverageRegistry::activate($collector);

            (new Feature('features/shopping.feature', new FeatureNode('Shopping', '', null, [
                new ScenarioOutlineNode('counting', [new StepNode('Given', '<n> items')], [], new DataTable([['n'], ['1'], ['2']])),
            ]), $registry, new HookRegistry()))->run();

            expect(array_keys($collector->getTests()))->toBe([
                'features/shopping.feature::Shopping > counting (1)',
                'features/shopping.feature::Shopping > counting (2)',
            ]);
        });
    });

});
