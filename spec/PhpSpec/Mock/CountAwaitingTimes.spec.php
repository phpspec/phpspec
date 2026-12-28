<?php

use PhpSpec\EventDispatcher\Dispatcher;
use PhpSpec\EventDispatcher\DispatcherRegistry;
use PhpSpec\EventDispatcher\Event\MatchCreated;
use PhpSpec\EventDispatcher\Subscriber;
use PhpSpec\Mock\CallCountExpectation;
use PhpSpec\Mock\CountAwaitingTimes;
use PhpSpec\Mock\MethodCallsStack;
use PhpSpec\Mock\MockedMethod;

describe(CountAwaitingTimes::class, function () {

    // What the example would judge when it ends: the matches a piece of spec
    // registers, each still to be asked for its result.
    $matchesOf = function (Closure $written): array {
        $original = DispatcherRegistry::dispatcher();
        $matches = [];
        $collector = new class($matches) implements Subscriber {
            public function __construct(private array &$matches) {}
            public function getSubscribedEvents(): array
            {
                return [MatchCreated::NAME => 'onMatchCreated'];
            }
            public function onMatchCreated(MatchCreated $event): void
            {
                $this->matches[] = $event->getMatch();
            }
        };

        try {
            $isolated = new Dispatcher();
            $isolated->addSubscriber($collector);
            DispatcherRegistry::set($isolated);

            $written();
        } finally {
            DispatcherRegistry::set($original);
        }

        return $matches;
    };

    it('fails the example where the count was written, when times() never follows', function () use ($matchesOf) {
        $matches = $matchesOf(fn() => new CountAwaitingTimes('exactly(5)', 'toBeCalled', '/project/spec/Logger.spec.php', 7));

        $result = $matches[0]();

        expect($matches)->toHaveCount(1)
            ->and($result->isFailure())->toBeTrue()
            ->and($result->getMessage())->toBe('exactly(5) was left without times().')
            ->and($result->getFile())->toBe('/project/spec/Logger.spec.php')
            ->and($result->getLine())->toBe(7)
            ->and($result->getMatcher())->toBe('toBeCalled');
    });

    it('passes once times() has followed', function () use ($matchesOf) {
        $matches = $matchesOf(function () {
            (new CountAwaitingTimes('atLeast(2)', 'toHaveBeenCalled', '/project/spec/Logger.spec.php', 7))->followed();
        });

        expect($matches[0]()->isFailure())->toBeFalse();
    });

    it('is what a count of calls to come waits with, until times() follows it', function () use ($matchesOf) {
        $calls = new MethodCallsStack();
        $calls->push(new MockedMethod(new stdClass(), 'log', []));
        $line = __LINE__ + 3;
        $left = $matchesOf(function () use ($calls) {
            (new CallCountExpectation('log', $calls, 'stdClass', __FILE__, __LINE__, false, null))
                ->atMost(3);
        });
        $followed = $matchesOf(function () use ($calls) {
            (new CallCountExpectation('log', $calls, 'stdClass', __FILE__, __LINE__, false, null))->atMost(3)->times();
        });

        $results = array_map(static fn(Closure $match) => $match(), $left);
        $failures = array_values(array_filter($results, static fn($result): bool => $result->isFailure()));

        expect($failures)->toHaveCount(1)
            ->and($failures[0]->getMessage())->toBe('atMost(3) was left without times().')
            ->and($failures[0]->getFile())->toBe(__FILE__)
            ->and($failures[0]->getLine())->toBe($line)
            ->and(array_filter($followed, static fn(Closure $match): bool => $match()->isFailure()))->toBe([]);
    });
});
