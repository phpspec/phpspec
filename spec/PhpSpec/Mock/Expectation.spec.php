<?php

use PhpSpec\Mock\Expectation;

interface ExpectationSpecService {
    public function processWith(string $tag = ""): void;
    public function process(): string;
    public function save();
    public function store(string $key, int $value);
    public function count(): int;
    public function price(string $item): int;
}

class ExpectationSpecConsumer {
    public function __construct(private ExpectationSpecService $service) {}

    public function handle() {
        $this->service->process();
        $this->service->save();
    }
}

describe(Expectation::class, function() {

    it("inherits standard matchers from base Expectation", function(ExpectationSpecService $service) {
        expect($service)->toBeAnInstanceOf(ExpectationSpecService::class);
    });

    it("verifies a method was called with toBeCalled", function(ExpectationSpecService $service) {
        $consumer = new ExpectationSpecConsumer($service);
        expect($service->save())->toBeCalled();
        $consumer->handle();
    });

    it("verifies a typed method was called with toBeCalled", function(ExpectationSpecService $service) {
        $consumer = new ExpectationSpecConsumer($service);
        expect($service->process())->toBeCalled();
        $consumer->handle();
    });

    it("verifies after the act, with toHaveBeenCalled, that the call was made", function(ExpectationSpecService $service) {
        $consumer = new ExpectationSpecConsumer($service);
        $consumer->handle();

        expect($service->save())->toHaveBeenCalled();
    });

    it("counts the calls made so far: once, twice, exactly, at least and at most N times", function(ExpectationSpecService $service) {
        $service->store('a', 1);
        $service->store('a', 1);
        $service->save();

        expect($service->save())->toHaveBeenCalled()->once()
            ->and($service->store('a', 1))->toHaveBeenCalled()->twice()
            ->and($service->store('a', 1))->toHaveBeenCalled()->exactly(2)->times()
            ->and($service->store(cetera()))->toHaveBeenCalled()->atLeast(1)->times()
            ->and($service->store(cetera()))->toHaveBeenCalled()->atMost(2)->times();
    });

    it("joins another expectation after a call check and after each of its counts", function(ExpectationSpecService $service) {
        $service->save();
        $service->store('a', 1);
        $service->store('a', 1);

        expect($service->save())->toHaveBeenCalled()
            ->and($service->save())->toHaveBeenCalled()->once()
            ->and($service->store('a', 1))->toHaveBeenCalled()->twice()
            ->and($service->store('a', 1))->toHaveBeenCalled()->exactly(2)->times()
            ->and($service->store('b', 2))->not()->toHaveBeenCalled()
            ->and('value')->toBe('value');
    });

    it("holds toHaveBeenCalled to the arguments it was written with, cetera() standing for any", function(ExpectationSpecService $service) {
        $service->store('a', 1);

        expect($service->store('a', 1))->toHaveBeenCalled()
            ->and($service->store('b', 2))->not()->toHaveBeenCalled()
            ->and($service->store(cetera()))->toHaveBeenCalled()
            ->and($service->save())->not()->toHaveBeenCalled();
    });

    it("verifies a call written with an any() matcher", function(ExpectationSpecService $service) {
        expect($service->store(any(), 42))->toBeCalled();
        $service->store('bar', 42);
    });

    it("verifies a call written with type() matchers", function(ExpectationSpecService $service) {
        expect($service->store(type('string'), type('int')))->toBeCalled();
        $service->store('hello', 99);
    });

    it("verifies a call written with a callback() matcher", function(ExpectationSpecService $service) {
        expect($service->store(callback(fn($v) => strlen($v) > 2), any()))->toBeCalled();
        $service->store('hello', 1);
    });

    it("has no second way to say what the call and toBeCalled() already say", function(ExpectationSpecService $service) {
        expect(fn() => expect($service->store('a', 1))->toBeCalledWith('a', 1))->toThrow(\BadMethodCallException::class)
            ->and(method_exists(Expectation::class, 'toBeCalledTimes'))->toBeFalse()
            ->and(method_exists(\PhpSpec\Mock\CallCountExpectation::class, 'never'))->toBeFalse()
            ->and(function_exists('noArgs'))->toBeFalse();
    });

    it("stubs return value with allow", function(ExpectationSpecService $service) {
        allow($service->process())->toReturn("hello");
        expect($service->process())->toBe("hello");
    });

    it("takes andReturn wherever it takes toReturn", function(ExpectationSpecService $service) {
        allow($service->process())->andReturn('hello');
        expect($service->price('tea'))->andReturn(9);
        $service->store('a', 1)->andReturn('stored');

        expect($service->process())->toBe('hello')
            ->and($service->price('tea'))->toBe(9)
            ->and($service->store('a', 1))->toBe('stored');
    });

    it("holds a value set through expect() to the arguments it was written with", function(ExpectationSpecService $service) {
        expect($service->price('tea'))->toReturn(9)
            ->and($service->store('a', 1))->toReturn('stored');

        expect($service->price('tea'))->toBe(9)
            ->and($service->price('coffee'))->toBe(0)
            ->and($service->store('a', 1))->toBe('stored')
            ->and($service->store('b', 2))->not()->toBe('stored');
    });

    it("holds a throw set through expect() to the arguments it was written with", function(ExpectationSpecService $service) {
        expect($service->price('gold'))->toThrow(new \RuntimeException('Not for sale'))
            ->and($service->store('locked', 0))->toThrow(new \RuntimeException('Locked'));

        expect(fn() => $service->price('gold'))->toThrow(\RuntimeException::class, 'Not for sale')
            ->and($service->price('tea'))->toBe(0)
            ->and(fn() => $service->store('locked', 0))->toThrow(\RuntimeException::class, 'Locked')
            ->and(fn() => $service->store('open', 0))->not()->toThrow();
    });

    it("holds a stub set on the call itself to the arguments it was written with", function(ExpectationSpecService $service) {
        $service->store('a', 1)->toReturn('stored');
        $service->store('twice', 5)->toReturnUsing(fn(string $key, int $value) => $value * 2);
        $service->store('locked', 0)->toThrow(\RuntimeException::class, 'Locked');

        expect($service->store('a', 1))->toBe('stored')
            ->and($service->store('b', 2))->not()->toBe('stored')
            ->and($service->store('twice', 5))->toBe(10)
            ->and($service->store('once', 5))->not()->toBe(10)
            ->and(fn() => $service->store('locked', 0))->toThrow(\RuntimeException::class, 'Locked')
            ->and(fn() => $service->store('open', 0))->not()->toThrow();
    });
    it("stubs exception with allow", function(ExpectationSpecService $service) {
        allow($service->save())->toThrow(\RuntimeException::class, "boom");
        expect(fn() => $service->save())->toThrow(\RuntimeException::class, "boom");
    });

    // Arguments written in the expect call are a promise, not decoration:
    // save(101) must not be satisfied by a save(100).
    it("holds toBeCalled to the arguments it was written with", function(ExpectationSpecService $service) {
        expect($service->processWith("expected"))->not()->toBeCalled();

        $service->processWith("something else");
    });

    it("counts only the calls that match the arguments it was written with", function(ExpectationSpecService $service) {
        expect($service->processWith("expected"))->toBeCalled()->once();

        $service->processWith("expected");
        $service->processWith("something else");
    });

    it("holds a call written without arguments to the call made with none, its defaults filled in", function(ExpectationSpecService $service) {
        expect($service->processWith())->not()->toBeCalled()
            ->and($service->processWith(""))->not()->toBeCalled()
            ->and($service->processWith(cetera()))->toBeCalled();

        $service->processWith("anything");
    });

    it("supports not()->toBeCalled()", function(ExpectationSpecService $service) {
        expect($service->save())->not()->toBeCalled();
        // Don't call save
    });

    it("stubs return value via allow()->toReturn()", function(ExpectationSpecService $service) {
        allow($service->count())->toReturn(42);
        expect($service->count())->toBe(42);
    });

    it("stubs return value via allow()->toReturnUsing()", function(ExpectationSpecService $service) {
        allow($service->count())->toReturnUsing(fn() => 99);
        expect($service->count())->toBe(99);
    });

    it("throws when allow() is called without a preceding mock call", function() {
        \PhpSpec\Mock\Expectation::$lastCallForAllow = null;
        expect(fn() => allow(null))->toThrow(\LogicException::class);
    });

    it("stubs via toReturn on LastCallDouble for void method", function(ExpectationSpecService $service) {
        $service->save()->toReturn('stubbed');
        $result = $service->save();
        expect($result)->toBe('stubbed');
    });

    it("stubs via toThrow on LastCallDouble for void method", function(ExpectationSpecService $service) {
        $service->save()->toThrow(\LogicException::class, 'nope');
        expect(fn() => $service->save())->toThrow(\LogicException::class, 'nope');
    });

    it("stubs exception with allow via scalar-return method", function(ExpectationSpecService $service) {
        allow($service->process())->toThrow(\RuntimeException::class, "scalar-throw");
        expect(fn() => $service->process())->toThrow(\RuntimeException::class, "scalar-throw");
    });

    it("exposes the method name via LastCallDouble", function(ExpectationSpecService $service) {
        $lcd = new \PhpSpec\Mock\LastCallDouble($service, 'process');
        expect($lcd->______PhpSpecGetMethod())->toBe('process');
    });

    it("refuses toBeCalled written after the call it declares was made", function(ExpectationSpecService $service) {
        $service->store('foo', 42);

        expect(fn() => expect($service->store('foo', 42))->toBeCalled())
            ->toThrow(\LogicException::class, 'ExpectationSpecService::store() was already called before toBeCalled().');
    });

    it("checks a call made before with toHaveBeenCalled", function(ExpectationSpecService $service) {
        $service->store('foo', 42);
        expect($service->store('foo', 42))->toHaveBeenCalled();
    });

    it("negated toBeCalled passes when the earlier call had other arguments", function(ExpectationSpecService $service) {
        $service->store('other', 50);
        expect($service->store('foo', 42))->not()->toBeCalled();
    });

    it("verifies a call that was stubbed first", function(ExpectationSpecService $service) {
        allow($service->process())->toReturn('winter');
        expect($service->process())->toBeCalled();

        $service->process();
    });

    it("verifies a call stubbed with a callback first", function(ExpectationSpecService $service) {
        allow($service->process())->toReturnUsing(fn() => 'summer');
        expect($service->process())->toBeCalled()->once();

        $service->process();
    });

    it("still compares a stubbed return value with an ordinary matcher", function(ExpectationSpecService $service) {
        allow($service->process())->toReturn('winter');

        expect($service->process())->toBe('winter');
    });

    it("negated toBeCalled with different values", function(ExpectationSpecService $service) {
        expect($service->store('wrong', 99))->not()->toBeCalled();
        $service->store('other', 50);
    });

    it("negated toBeCalled with a type matcher the call fails", function(ExpectationSpecService $service) {
        expect($service->store(type('int'), any()))->not()->toBeCalled();
        $service->store('hello', 1);
    });

    it("formats message with object value via formatMessage", function(ExpectationSpecService $service) {
        $md = $service->save();
        $exp = new \PhpSpec\Mock\Expectation($md, __FILE__, __LINE__);
        $method = new \ReflectionMethod($exp, 'formatMessage');
        $obj = new \stdClass();
        $result = $method->invoke(null, "Expected %s", $obj);
        expect($result)->toContain("stdClass");
    });

    it("formats message with string value via formatMessage", function(ExpectationSpecService $service) {
        $md = $service->save();
        $exp = new \PhpSpec\Mock\Expectation($md, __FILE__, __LINE__);
        $method = new \ReflectionMethod($exp, 'formatMessage');
        $result = $method->invoke(null, "Expected %s", "hello");
        expect($result)->toContain('"hello"');
    });

    it("formats message with boolean value via formatMessage", function(ExpectationSpecService $service) {
        $md = $service->save();
        $exp = new \PhpSpec\Mock\Expectation($md, __FILE__, __LINE__);
        $method = new \ReflectionMethod($exp, 'formatMessage');
        $result = $method->invoke(null, "Expected %s", false);
        expect($result)->toContain("false");
    });

    it("formats message with array value via formatMessage", function(ExpectationSpecService $service) {
        $md = $service->save();
        $exp = new \PhpSpec\Mock\Expectation($md, __FILE__, __LINE__);
        $method = new \ReflectionMethod($exp, 'formatMessage');
        $result = $method->invoke(null, "Expected %s", [1, 2]);
        expect($result)->toContain("[1, 2]");
    });

    it("formats message with null value via formatMessage", function(ExpectationSpecService $service) {
        $md = $service->save();
        $exp = new \PhpSpec\Mock\Expectation($md, __FILE__, __LINE__);
        $method = new \ReflectionMethod($exp, 'formatMessage');
        $result = $method->invoke(null, "Expected %s", null);
        expect($result)->toContain("null");
    });

    it("stubs return value via expect()->toReturn()", function(ExpectationSpecService $service) {
        expect($service->process())->toReturn("stubbed-via-expect")
            ->and($service->process())->toBe("stubbed-via-expect");
    });

    it("stubs exception via expect()->toThrow()", function(ExpectationSpecService $service) {
        expect($service->save())->toThrow(\RuntimeException::class, "expect-throw")
            ->and(fn() => $service->save())->toThrow(\RuntimeException::class, "expect-throw");
    });

    it("toBeCalled()->once() passes with one call", function(ExpectationSpecService $service) {
        expect($service->save())->toBeCalled()->once();
        $service->save();
    });

    it("toBeCalled()->twice() passes with two calls", function(ExpectationSpecService $service) {
        expect($service->save())->toBeCalled()->twice();
        $service->save();
        $service->save();
    });

    it("toBeCalled()->exactly(3)->times() passes with three calls", function(ExpectationSpecService $service) {
        expect($service->save())->toBeCalled()->exactly(3)->times();
        $service->save();
        $service->save();
        $service->save();
    });

    it("toBeCalled()->atLeast(2)->times() passes with three calls", function(ExpectationSpecService $service) {
        expect($service->save())->toBeCalled()->atLeast(2)->times();
        $service->save();
        $service->save();
        $service->save();
    });

    it("toBeCalled()->atMost(2)->times() passes with one call", function(ExpectationSpecService $service) {
        expect($service->save())->toBeCalled()->atMost(2)->times();
        $service->save();
    });

    it("bare toBeCalled() still works (at least once)", function(ExpectationSpecService $service) {
        expect($service->save())->toBeCalled();
        $service->save();
    });


    it("stubs different return values for different args", function(ExpectationSpecService $service) {
        allow($service->store('a', 1))->toReturn(null);
        allow($service->store('b', 2))->toReturn(null);
        allow($service->count())->toReturn(10);
        // count() should still return 10
        expect($service->count())->toBe(10);
    });

    it("stubs with any() matcher in allow call", function(ExpectationSpecService $service) {
        allow($service->store(any(), any()))->toReturn(null);
        allow($service->store('special', 42))->toReturn(null);
        expect($service->store('special', 42))->toBeNull();
    });

    it("formats message with integer value via formatMessage", function(ExpectationSpecService $service) {
        $md = $service->save();
        $exp = new \PhpSpec\Mock\Expectation($md, __FILE__, __LINE__);
        $method = new \ReflectionMethod($exp, 'formatMessage');
        $result = $method->invoke(null, "Expected %s", 42);
        expect($result)->toContain("42");
    });

});
