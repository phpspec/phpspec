<?php

use PhpSpec\Extensions\ExampleHooks;
use PhpSpec\Extensions\ExtensionPoints;
use PhpSpec\Extensions\RunningExample;
use PhpSpec\Specification\Context;
use PhpSpec\Specification\Subject;

final class ExampleHooksSpecRecorder extends ExampleHooks
{
    /** @var list<string> */
    public static array $log = [];

    /** @var list<RunningExample> */
    public static array $told = [];

    public function __construct(private string $name = 'hook', private ?string $throwsIn = null) {}

    public function beforeExample(RunningExample $example): void
    {
        self::$log[] = "$this->name before";
        self::$told[] = $example;
        if ($this->throwsIn === 'before') {
            throw new RuntimeException("$this->name could not open");
        }
    }

    public function afterExample(RunningExample $example): void
    {
        self::$log[] = "$this->name after";
        if ($this->throwsIn === 'after') {
            throw new RuntimeException("$this->name could not close");
        }
    }
}

describe(ExampleHooks::class, function () {
    beforeEach(function () {
        $this->saved = ExtensionPoints::save();
        ExampleHooksSpecRecorder::$log = [];
        ExampleHooksSpecRecorder::$told = [];
    });
    afterEach(fn () => ExtensionPoints::restore($this->saved));

    $run = function (Closure $body): array {
        $context = new Context('Outer', $body);
        $context->setWorld(new Subject());

        return $context->run()->getResults();
    };

    it('runs before the beforeEach hooks and after the afterEach hooks, the last opened closed first', function () use ($run) {
        ExtensionPoints::use([], [new ExampleHooksSpecRecorder('one'), new ExampleHooksSpecRecorder('two')]);

        $run(function () {
            beforeEach(fn () => ExampleHooksSpecRecorder::$log[] = 'beforeEach');
            afterEach(fn () => ExampleHooksSpecRecorder::$log[] = 'afterEach');
            it('runs', fn () => ExampleHooksSpecRecorder::$log[] = 'example');
        });

        expect(ExampleHooksSpecRecorder::$log)->toBe(['one before', 'two before', 'beforeEach', 'example', 'afterEach', 'two after', 'one after']);
    });

    it('tells the hooks the spec file and the titles that lead to the example', function () use ($run) {
        ExtensionPoints::use([], [new ExampleHooksSpecRecorder()]);

        $run(function () {
            it('runs', fn () => null);
        });

        expect(ExampleHooksSpecRecorder::$told[0]->file)->toBe(__FILE__)
            ->and(ExampleHooksSpecRecorder::$told[0]->titles)->toBe(['Outer', 'runs']);
    });

    it('closes the hooks when a beforeEach threw', function () use ($run) {
        ExtensionPoints::use([], [new ExampleHooksSpecRecorder()]);

        [$result] = $run(function () {
            beforeEach(fn () => throw new RuntimeException('no setup'));
            it('runs', fn () => null);
        });

        expect($result->isError())->toBeTrue()
            ->and(ExampleHooksSpecRecorder::$log)->toBe(['hook before', 'hook after']);
    });

    it('closes the hooks when an afterEach threw', function () use ($run) {
        ExtensionPoints::use([], [new ExampleHooksSpecRecorder()]);

        [$result] = $run(function () {
            afterEach(fn () => throw new RuntimeException('no teardown'));
            it('runs', fn () => null);
        });

        expect($result->isError())->toBeTrue()
            ->and(ExampleHooksSpecRecorder::$log)->toBe(['hook before', 'hook after']);
    });

    it('errors the example a hook could not open, closing only those it opened', function () use ($run) {
        ExtensionPoints::use([], [new ExampleHooksSpecRecorder('one'), new ExampleHooksSpecRecorder('two', 'before')]);

        [$result] = $run(function () {
            it('runs', fn () => ExampleHooksSpecRecorder::$log[] = 'example');
        });

        expect($result->getError()?->getMessage())->toBe('two could not open')
            ->and(ExampleHooksSpecRecorder::$log)->toBe(['one before', 'two before', 'one after']);
    });

    it('errors a passing example a hook could not close, still closing the others', function () use ($run) {
        ExtensionPoints::use([], [new ExampleHooksSpecRecorder('one'), new ExampleHooksSpecRecorder('two', 'after')]);

        [$first, $second] = $run(function () {
            it('runs', fn () => expect(1)->toBe(1));
            it('runs again', fn () => expect(1)->toBe(1));
        });

        expect($first->getError()?->getMessage())->toBe('two could not close')
            ->and($second->isError())->toBeTrue()
            ->and(ExampleHooksSpecRecorder::$log)->toBe(['one before', 'two before', 'two after', 'one after', 'one before', 'two before', 'two after', 'one after']);
    });

    it('does nothing when no hook is registered', function () use ($run) {
        ExtensionPoints::use([], []);

        [$result] = $run(function () {
            it('runs', fn () => expect(1)->toBe(1));
        });

        expect($result->isError())->toBeFalse()
            ->and(ExampleHooksSpecRecorder::$log)->toBe([]);
    });
});
