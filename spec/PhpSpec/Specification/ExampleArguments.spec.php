<?php

use PhpSpec\Report\DoubleLabels;
use PhpSpec\Specification\ExampleArguments;
use PhpSpec\Specification\Subject;

interface ExampleArgumentsSpecClock
{
    public function now(): int;
}

final class ExampleArgumentsSpecFixedClock implements ExampleArgumentsSpecClock
{
    public function now(): int
    {
        return 1;
    }
}

#[Attribute(Attribute::TARGET_PARAMETER)]
final class ExampleArgumentsSpecReal {}

final class ExampleArgumentsSpecResolver implements PhpSpec\Extensions\ParameterResolver
{
    public int $asked = 0;

    public function resolve(ReflectionParameter $parameter): ?object
    {
        $this->asked++;

        return $parameter->getAttributes(ExampleArgumentsSpecReal::class) === [] ? null : new ExampleArgumentsSpecFixedClock();
    }
}

describe(ExampleArguments::class, function () {
    it('hands a closure a double of each parameter typed with a class or interface', function () {
        $arguments = new ExampleArguments();

        [$clock] = $arguments->for(fn (ExampleArgumentsSpecClock $clock, int $times) => null);

        expect($clock)->toBeAnInstanceOf(ExampleArgumentsSpecClock::class)
            ->and($clock)->not()->toBeAnInstanceOf(ExampleArgumentsSpecFixedClock::class);
    });

    it('hands every closure naming a parameter alike the same double', function () {
        $arguments = new ExampleArguments();

        [$first] = $arguments->for(fn (ExampleArgumentsSpecClock $clock) => null);
        [$second] = $arguments->for(fn (ExampleArgumentsSpecClock $clock) => null);

        expect($second)->toBe($first);
    });

    it('numbers the doubles in the order it makes them, each named by its parameter', function () {
        $saved = DoubleLabels::save();
        DoubleLabels::start();

        try {
            $arguments = new ExampleArguments();
            [$clock, $timer] = $arguments->for(fn (ExampleArgumentsSpecClock $clock, ExampleArgumentsSpecClock $timer) => null);
            $arguments->for(fn (ExampleArgumentsSpecClock $timer) => null);

            expect(DoubleLabels::of($timer))->toBe('ExampleArgumentsSpecClock double #2 ($timer)')
                ->and(DoubleLabels::of($clock))->toBe('ExampleArgumentsSpecClock double #1 ($clock)');
        } finally {
            DoubleLabels::restore($saved);
        }
    });

    it('hands a double, whatever $this holds under the name', function () {
        $world = new Subject();
        $world->clock = new ExampleArgumentsSpecFixedClock();
        $arguments = new ExampleArguments($world);

        [$clock] = $arguments->for(fn (ExampleArgumentsSpecClock $clock) => null);

        expect($clock)->not()->toBe($world->clock);
    });

    it('puts nothing on $this for a hook or an example', function () {
        $world = new Subject();

        (new ExampleArguments($world))->for(fn (ExampleArgumentsSpecClock $clock) => null);

        expect(isset($world->clock))->toBeFalse();
    });

    it('puts a double a this() takes on $this under its name, the one every closure naming it is handed', function () {
        $world = new Subject();
        $arguments = new ExampleArguments($world);

        [$clock] = $arguments->forThis(fn (ExampleArgumentsSpecClock $clock) => null);

        expect($world->clock)->toBe($clock)
            ->and($arguments->for(fn (ExampleArgumentsSpecClock $clock) => null))->toBe([$clock]);
    });

    it('leaves $this to the this() that has the name', function () {
        $world = new Subject();
        $arguments = new ExampleArguments($world, ['clock']);

        $arguments->forThis(fn (ExampleArgumentsSpecClock $clock) => null);

        expect(isset($world->clock))->toBeFalse();
    });

    it('takes off $this what it put there, and nothing else', function () {
        $world = new Subject();
        $arguments = new ExampleArguments($world);
        $arguments->forThis(fn (ExampleArgumentsSpecClock $spare) => null);
        $arguments->for(fn (ExampleArgumentsSpecClock $timer) => null);
        $world->timer = new ExampleArgumentsSpecFixedClock();

        $arguments->forget();

        expect(isset($world->spare))->toBeFalse()
            ->and($world->timer)->toBeAnInstanceOf(ExampleArgumentsSpecFixedClock::class);
    });

    context('with parameter resolvers', function () {
        beforeEach(function () {
            $this->saved = PhpSpec\Extensions\ExtensionPoints::save();
            $this->resolver = new ExampleArgumentsSpecResolver();
            PhpSpec\Extensions\ExtensionPoints::use([$this->resolver], []);
        });
        afterEach(fn () => PhpSpec\Extensions\ExtensionPoints::restore($this->saved));

        it('hands a parameter what a resolver answers, before doubling it', function () {
            [$clock] = (new ExampleArguments())->for(fn (#[ExampleArgumentsSpecReal] ExampleArgumentsSpecClock $clock) => null);

            expect($clock)->toBeAnInstanceOf(ExampleArgumentsSpecFixedClock::class);
        });

        it('doubles a parameter every resolver leaves', function () {
            [$clock] = (new ExampleArguments())->for(fn (ExampleArgumentsSpecClock $clock) => null);

            expect($clock)->not()->toBeAnInstanceOf(ExampleArgumentsSpecFixedClock::class);
        });

        it('asks about a parameter with no type too', function () {
            expect((new ExampleArguments())->for(fn (#[ExampleArgumentsSpecReal] $clock) => null)[0])
                ->toBeAnInstanceOf(ExampleArgumentsSpecFixedClock::class);
        });

        it('asks once per name in an example, handing every closure the same value', function () {
            $arguments = new ExampleArguments();

            [$first] = $arguments->for(fn (#[ExampleArgumentsSpecReal] ExampleArgumentsSpecClock $clock) => null);
            [$second] = $arguments->for(fn (#[ExampleArgumentsSpecReal] ExampleArgumentsSpecClock $clock) => null);

            expect($second)->toBe($first)
                ->and($this->resolver->asked)->toBe(1);
        });

        it('asks again in the next example', function () {
            [$first] = (new ExampleArguments())->for(fn (#[ExampleArgumentsSpecReal] ExampleArgumentsSpecClock $clock) => null);
            [$second] = (new ExampleArguments())->for(fn (#[ExampleArgumentsSpecReal] ExampleArgumentsSpecClock $clock) => null);

            expect($second)->not()->toBe($first);
        });

        it('takes the first resolver that answers', function () {
            $last = new ExampleArgumentsSpecResolver();
            PhpSpec\Extensions\ExtensionPoints::use([$this->resolver, $last], []);

            (new ExampleArguments())->for(fn (#[ExampleArgumentsSpecReal] ExampleArgumentsSpecClock $clock) => null);

            expect($last->asked)->toBe(0);
        });

        it('puts what a this() is handed on $this under its name', function () {
            $world = new Subject();

            [$clock] = (new ExampleArguments($world))->forThis(fn (#[ExampleArgumentsSpecReal] ExampleArgumentsSpecClock $clock) => null);

            expect($world->clock)->toBe($clock);
        });
    });
});
