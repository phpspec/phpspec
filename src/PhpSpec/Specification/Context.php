<?php

/*
 * This file is part of PhpSpec, A php toolset to drive emergent
 * design by specification.
 *
 * (c) Marcello Duarte <marcello.duarte@gmail.com>
 * (c) Konstantin Kudryashov <ever.zet@gmail.com>
 * (c) Ciaran McNulty <ciaran@ciaranmcnulty.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PhpSpec\Specification;

use Closure;
use PhpSpec\ArgumentlessFunction;
use PhpSpec\Attachments;
use PhpSpec\CapturedNotes;
use PhpSpec\CapturedOutput;
use PhpSpec\Coverage\CoverageRegistry;
use PhpSpec\EventDispatcher\DispatcherRegistry;
use PhpSpec\Extensions\ExampleHooks;
use PhpSpec\Extensions\ExtensionPoints;
use PhpSpec\FilterRegistry;
use PhpSpec\LineTargetRegistry;
use PhpSpec\Mock\HeldCalls;
use PhpSpec\OwnCode;
use PhpSpec\Report\DoubleLabels;
use PhpSpec\Result\ContextResult;
use PhpSpec\Result\ExampleResult;
use PhpSpec\Result\GroupNotes;
use PhpSpec\Results;
use PhpSpec\StopRegistry;
use ReflectionException;
use ReflectionFunction;
use Throwable;

/**
 * @internal
 * Represents a describe()/context() block containing examples, nested contexts,
 * lifecycle hooks, and shared world state.
 */
class Context implements ExampleRegistry, Rebindable, Titled
{
    /** @var array<SpecBlock> child examples and nested contexts */
    private array $specBlocks = [];

    /** @var int its place among the siblings that share its title, 1 for the first */
    private int $ordinal = 1;

    /** @var bool whether a line target already asks for this context whole, so no other line narrows it */
    private bool $keptWhole = false;

    /** @var list<string> the titles above this context, the spec file's first */
    private array $titles = [];

    private ?DeclaredLines $declaredLines = null;

    private ?Namesakes $namesakes = null;

    /** @var array<Closure> hooks executed once before all examples */
    private array $beforeAllHooks = [];

    /** @var array<Closure> hooks executed once after all examples */
    private array $afterAllHooks = [];

    /** @var array<Closure> hooks executed before each example */
    private array $beforeEachHooks = [];

    /** @var array<Closure> hooks executed after each example */
    private array $afterEachHooks = [];

    /** @var array<array{0: string, 1: ?string, 2: Closure}> stored this() bindings for per-example reset */
    private array $bindings = [];

    /** @var Subject shared state object accessible via $this in closures */
    private Subject $world;

    /** @var bool whether all examples in this context are skipped */
    private bool $pending = false;

    /** The skip() or pending() a beforeAll above this context raised, leaving all of it out. */
    private PendingException|SkippedException|null $leftOutBy = null;

    /** What the contexts around this one handed over, none for a spec file's own. */
    private ?Attachments $inherited = null;

    /** @var bool whether this context is focused (exclusive execution) */
    private bool $focused = false;

    /** @var ExampleError error captured during context execution */
    private ExampleError $error;

    /**
     * @param mixed $context description string or class name
     * @param Closure $specBlock closure containing nested DSL calls
     */
    public function __construct(private readonly mixed $context, private readonly Closure $specBlock) {}

    /**
     * Returns a fresh, unrun copy of this context with its block closure bound
     * to the given world. The nested it()/this()/hook closures the block defines
     * inherit that binding when the copy runs, so every run gets its own world
     * without re-parsing the spec file.
     *
     * @param Subject $world the world to bind the copy's closure to
     * @return SpecBlock the fresh context copy
     */
    public function withWorld(Subject $world): SpecBlock
    {
        $copy = new self($this->context, Closure::bind($this->specBlock, $world, $world));
        $copy->pending = $this->pending;
        $copy->focused = $this->focused;
        $copy->ordinal = $this->ordinal;

        return $copy;
    }

    /**
     * Marks this context and all its children as pending (skipped).
     *
     * @param bool $pending whether to mark as pending
     * @return void
     */
    public function setPending(bool $pending): void
    {
        $this->pending = $pending;
    }

    /**
     * Leaves every example of this context, nested ones too, out with the
     * signal a beforeAll above it raised; none of its own hooks run.
     */
    public function leaveOutBy(PendingException|SkippedException $signal): void
    {
        $this->leftOutBy = $signal;
    }

    /**
     * Marks this context as focused for exclusive execution.
     *
     * @param bool $focused whether to mark as focused
     * @return void
     */
    public function setFocused(bool $focused): void
    {
        $this->focused = $focused;
    }

    /**
     * Returns whether this context is focused.
     *
     * @return bool
     */
    public function isFocused(): bool
    {
        return $this->focused;
    }

    /**
     * Executes the context: evaluates the spec block closure, resolves focus,
     * runs lifecycle hooks, and collects results from child blocks.
     *
     * @return Results ContextResult containing all child results
     */
    public function run(): Results
    {
        $filter = FilterRegistry::current();
        $filter?->enterContext((string) $this->context);

        try {
            return $this->runBlocks();
        } finally {
            $filter?->leaveContext();
        }
    }

    private function runBlocks(): Results
    {
        $results = [];
        $filter = FilterRegistry::current();
        // What this context's body and its group hooks hand over, on top of
        // what the contexts around it did.
        $attachments = $this->inherited ?? new Attachments();
        // What the body and the group hooks raise, outside every example.
        $setup = new CapturedNotes(OwnCode::here());
        $teardown = new CapturedNotes(OwnCode::here());
        CoverageRegistry::collector()?->pushContext($this->context);

        try {
            $setup->during(fn() => $this->collecting($attachments, function (): void {
                DispatcherRegistry::dispatcher()->pushScope($this);
                (new ArgumentlessFunction($this->specBlock))();
                DispatcherRegistry::dispatcher()->popScope();
            }));

            $this->placeChildren();
            $this->resolveFocus();
            $this->applyTitleFilter();
            $this->applyLineFilter();

            $signal = $this->leftOutBy;
            $ownHooksRan = !$this->pending && $signal === null;
            if ($ownHooksRan) {
                try {
                    $setup->during(fn() => $this->collecting($attachments, function (): void {
                        foreach ($this->beforeAllHooks as $hook) {
                            (new ArgumentlessFunction($hook))();
                        }
                    }));
                } catch (PendingException|SkippedException $raised) {
                    $signal = $raised;
                }
            }

            foreach ($this->specBlocks as $block) {
                if ($this->pending && ($block instanceof Context || $block instanceof Example)) {
                    $block->setPending(true);
                }

                if ($block instanceof Context) {
                    $block->setWorld($this->world);
                    $block->inheritHooks($this->beforeEachHooks, $this->afterEachHooks, $this->bindings);
                    $block->inheritAttachments($signal === null ? $attachments->handedDown() : $attachments);
                    if ($signal !== null) {
                        $block->leaveOutBy($signal);
                    }
                }

                $result = match (true) {
                    $signal !== null && $block instanceof Example => $block->leftOutBy($signal, $attachments),
                    $block instanceof Example && !$block->isPending() => $this->runExampleWithHooks($block, $attachments->handedDown()),
                    default => $block->run(),
                };
                if ($block instanceof Context && $result->getResults() === [] && $filter !== null) {
                    continue;
                }
                $results[] = $result;

                if (StopRegistry::reached($result)) {
                    break;
                }
            }

            if ($ownHooksRan) {
                $teardown->during(fn() => $this->collecting($attachments, function (): void {
                    foreach ($this->afterAllHooks as $hook) {
                        try {
                            (new ArgumentlessFunction($hook))();
                        } catch (PendingException|SkippedException $late) {
                            throw new ExampleError((new LateSignal($late, 'afterAll', 'the examples', 'beforeAll or in an example'))->sentence(), $late);
                        }
                    }
                }));
            }
        } catch (Throwable $e) {
            $result = new ExampleResult($this->numberedTitle(), [], true);
            $error = $e instanceof ExampleError ? $e : new ExampleError($e->getMessage(), $e);
            $result->setError($error);
            if (!$attachments->isEmpty()) {
                $result->setAttachments($attachments->read());
            }
            $contextResult = new ContextResult($this->numberedTitle(), [...$results, $result]);
            $contextResult->setError($error);
            (new GroupNotes($setup->notes(), $teardown->notes()))->settleOn($contextResult->getResults());

            return $contextResult;
        } finally {
            CoverageRegistry::collector()?->popContext();
        }

        (new GroupNotes($setup->notes(), $teardown->notes()))->settleOn($results);

        return new ContextResult($this->numberedTitle(), $results);
    }

    /**
     * Runs a single example surrounded by its beforeEach/afterEach hooks and
     * this() bindings. When per-example coverage is active, the whole sequence
     * (setup, example, teardown) is collected and attributed to the example,
     * so that code exercised only during setup still counts as covered by it.
     *
     * @param Example $example the example to run
     * @param Attachments $attachments what the example and its hooks hand over, on top of what its contexts did
     * @return Results the example result
     * @throws ReflectionException
     */
    private function runExampleWithHooks(Example $example, Attachments $attachments): Results
    {
        // What its hooks raise is the example's, as their coverage is; its
        // body takes its own.
        $hooks = new CapturedNotes(OwnCode::here());
        $result = $hooks->during(fn(): Results => $this->runHookedExample($example, $attachments));

        if ($result instanceof ExampleResult) {
            $result->raised($hooks->notes());
        }

        return $result;
    }

    /**
     * @throws ReflectionException
     */
    private function runHookedExample(Example $example, Attachments $attachments): Results
    {
        $coverage = CoverageRegistry::collector();
        $coverage?->beginExample();

        // What the hooks print belongs to the example they wrap, next to what
        // its body printed, not to the terminal between two results.
        $setup = new CapturedOutput();
        $teardown = new CapturedOutput();

        // An example names its own doubles and holds its own calls; a run it
        // sits inside gets back its own however the example ends.
        $outerLabels = DoubleLabels::save();
        $outerHeld = HeldCalls::save();
        DoubleLabels::start();
        HeldCalls::forget();
        $arguments = new ExampleArguments($this->world, $this->boundNames());
        // The extensions' example hooks: each one whose beforeExample() ran is
        // told afterExample() however the example ends.
        $hooks = ExtensionPoints::hooks();
        $opened = [];

        DispatcherRegistry::dispatcher()->addSubscriber($attachments);

        try {
            try {
                $setup->around(function () use ($arguments, $example, $hooks, &$opened): void {
                    if ($hooks !== []) {
                        $running = $example->running();
                        foreach ($hooks as $hook) {
                            $hook->beforeExample($running);
                            $opened[] = $hook;
                        }
                    }
                    $this->reapplyBindings($arguments);
                    foreach ($this->beforeEachHooks as $hook) {
                        $hook(...$arguments->for($hook));
                    }
                });

                $result = $example->run($attachments);
            } catch (PendingException|SkippedException $signal) {
                $result = $example->leftOutBy($signal, $attachments);
            }
            $body = $result->getOutput();
            $attachedBefore = $result->getAttachments();

            try {
                $teardown->around(function () use ($arguments): void {
                    foreach ($this->afterEachHooks as $hook) {
                        $hook(...$arguments->for($hook));
                    }
                });
            } catch (PendingException|SkippedException $late) {
                $result = $example->failedInHook(new ExampleError((new LateSignal($late, 'afterEach', 'the example', 'beforeEach or in the example'))->sentence(), $late));
            } catch (Throwable $e) {
                $result = $example->failedInHook(new ExampleError($e->getMessage(), $e));
            }

            $closing = self::close($opened, $example);
            if ($closing !== null && !$result->isError()) {
                $result = $example->failedInHook(new ExampleError($closing->getMessage(), $closing));
            }

            // A call the afterEach hooks made that nothing declared.
            $refused = HeldCalls::take();

            if ($refused !== null && !$result->isError()) {
                $result = $example->failedInHook(new ExampleError($refused->getMessage(), $refused));
            }

            self::attach($result, $attachedBefore, $attachments);
        } catch (Throwable $e) {
            // Already failing: what closing the hooks raises would only hide why.
            self::close($opened, $example);
            $coverage?->endExample($example->getTitle());
            $failed = $example->failedInHook(new ExampleError($e->getMessage(), $e));
            self::attach($failed, [], $attachments);

            return $this->printed($failed, $setup->text(), '');
        } finally {
            DispatcherRegistry::dispatcher()->removeSubscriber($attachments);
            $this->forget($arguments);
            DoubleLabels::restore($outerLabels);
            HeldCalls::restore($outerHeld);
        }

        $coverage?->endExample($result->getTitle());

        return $this->printed($result, $setup->text() . $body, $teardown->text());
    }

    /**
     * Tells each example hook that was opened, the last first, that the
     * example is over, every one of them even when one throws.
     *
     * @param list<ExampleHooks> $opened emptied, so no hook is told twice
     * @return Throwable|null the first a hook threw
     */
    private static function close(array &$opened, Example $example): ?Throwable
    {
        if ($opened === []) {
            return null;
        }

        $running = $example->running();
        $first = null;

        foreach (array_reverse($opened) as $hook) {
            try {
                $hook->afterExample($running);
            } catch (Throwable $e) {
                $first ??= $e;
            }
        }
        $opened = [];

        return $first;
    }

    /**
     * Puts what was handed over about an example that needs attention onto its
     * result: what it carried before its afterEach hooks, and the rest, read now
     * they are done, which is what they handed over and anything a result that
     * passed until then did not read.
     *
     * @param array<string, string|array{error: string}> $before
     */
    private static function attach(ExampleResult $result, array $before, Attachments $attachments): void
    {
        if (!$result->isFailure() && !$result->isError() && !$result->isPending() && !$result->isSkipped()) {
            return;
        }

        $attached = [...$before, ...$attachments->read()];

        if ($attached !== []) {
            $result->setAttachments($attached);
        }
    }

    private function collecting(Attachments $attachments, Closure $run): void
    {
        DispatcherRegistry::dispatcher()->addSubscriber($attachments);

        try {
            $run();
        } finally {
            DispatcherRegistry::dispatcher()->removeSubscriber($attachments);
        }
    }

    /**
     * Takes what this example was handed off the world, so no example after
     * it, in this context or a nested one sharing the world, inherits a double
     * that carries this example's stubs.
     */
    private function forget(ExampleArguments $arguments): void
    {
        $arguments->forget();
        $this->world->__phpspec_arguments = null;
        $this->world->__phpspec_pending_bindings = [];
    }

    private function printed(ExampleResult $result, string $before, string $after): ExampleResult
    {
        $result->setOutput($before . $after);

        return $result;
    }

    /**
     * Registers a child spec block (example or nested context).
     *
     * @param SpecBlock $example child block to add
     * @return void
     */
    public function addSpecBlock(SpecBlock $example): void
    {
        ($this->namesakes ??= new Namesakes())->number($example);
        $this->specBlocks[] = $example;
    }

    public function writtenTitle(): string
    {
        return (string) $this->context;
    }

    public function numberAmongNamesakes(int $ordinal): void
    {
        $this->ordinal = $ordinal;
    }

    /**
     * Sets the shared world (Subject) for this() bindings and closure $this.
     *
     * @param Subject $world shared state container
     * @return void
     */
    public function setWorld(Subject $world): void
    {
        $this->world = $world;
    }

    /**
     * Records an error that occurred during context execution.
     *
     * @param ExampleError $error the captured error
     * @return void
     */
    public function setError(ExampleError $error): void
    {
        $this->error = $error;
    }

    /**
     * Returns whether an error was recorded during execution.
     *
     * @return bool
     */
    public function isError(): bool
    {
        return isset($this->error);
    }

    /**
     * Registers a beforeAll hook to run once before all examples.
     *
     * @param Closure $hook setup callback
     * @return void
     */
    public function addBeforeAll(Closure $hook): void
    {
        $this->beforeAllHooks[] = $hook;
    }

    /**
     * Registers an afterAll hook to run once after all examples.
     *
     * @param Closure $hook teardown callback
     * @return void
     */
    public function addAfterAll(Closure $hook): void
    {
        $this->afterAllHooks[] = $hook;
    }

    /**
     * Registers a beforeEach hook to run before each example.
     *
     * @param Closure $hook per-example setup callback
     * @return void
     */
    public function addBeforeEach(Closure $hook): void
    {
        $this->beforeEachHooks[] = $hook;
    }

    /**
     * Registers an afterEach hook to run after each example.
     *
     * @param Closure $hook per-example teardown callback
     * @return void
     */
    public function addAfterEach(Closure $hook): void
    {
        $this->afterEachHooks[] = $hook;
    }

    /**
     * Inherits beforeEach/afterEach hooks and this() bindings from a parent context.
     * Parent before hooks are prepended; parent after hooks are appended.
     *
     * @param array<Closure> $before parent's beforeEach hooks
     * @param array<Closure> $after parent's afterEach hooks
     * @param array<array{0: string, 1: ?string, 2: Closure}> $bindings parent's this() bindings
     * @return void
     */
    public function inheritHooks(array $before, array $after, array $bindings = []): void
    {
        $this->beforeEachHooks = array_merge($before, $this->beforeEachHooks);
        $this->afterEachHooks = array_merge($this->afterEachHooks, $after);
        $this->bindings = array_merge($bindings, $this->bindings);
    }

    /**
     * Takes what the contexts around this one handed over: a copy, read by
     * each example under it that fails, or, when a beforeAll above left it out,
     * theirs, read once by the first example it leaves out.
     */
    public function inheritAttachments(Attachments $attachments): void
    {
        $this->inherited = $attachments;
    }

    /**
     * Resolves focus within this context: if any child is focused,
     * non-focused siblings are marked as pending.
     */
    private function resolveFocus(): void
    {
        if ($this->focused) {
            return;
        }

        $hasFocusedChild = false;
        foreach ($this->specBlocks as $block) {
            if (($block instanceof Example || $block instanceof Context) && $block->isFocused()) {
                $hasFocusedChild = true;
                break;
            }
        }

        if ($hasFocusedChild) {
            foreach ($this->specBlocks as $block) {
                if ($block instanceof Example && !$block->isFocused()) {
                    $block->leaveOutByFocus();
                }
            }
        }
    }

    /**
     * Removes examples whose title does not match the active title filter.
     * Unlike focus, filtered examples are removed rather than marked pending,
     * so they do not appear in the output at all. Nested contexts are kept;
     * they prune their own examples when they run.
     */
    private function applyTitleFilter(): void
    {
        $filter = FilterRegistry::current();

        if ($filter === null) {
            return;
        }

        $this->specBlocks = array_values(array_filter(
            $this->specBlocks,
            fn(SpecBlock $block) => !($block instanceof Example) || $filter->matches($block->getTitle()),
        ));
    }

    /**
     * Reduces this context to the blocks the running spec file's targets
     * ask for, when it has some. A line in this context but in none of its
     * children asks for the context whole: every child runs, and every nested
     * context runs whole too, whatever else is asked for. Otherwise the
     * children spanning a line are kept, and the examples an id names; a
     * nested context is kept to look for an id in.
     */
    private function applyLineFilter(): void
    {
        $lines = LineTargetRegistry::currentTargets();
        $ids = LineTargetRegistry::currentIds();

        if ($lines === [] && $ids === []) {
            return;
        }

        if ($this->keptWhole || $this->askedWholeBy($lines)) {
            foreach ($this->specBlocks as $block) {
                if ($block instanceof Context) {
                    $block->keepWhole();
                }
            }

            return;
        }

        $this->specBlocks = array_values(array_filter(
            $this->specBlocks,
            fn(SpecBlock $block) => ($block instanceof Example || $block instanceof Context)
                && (array_filter($lines, $block->containsLine(...)) !== []
                    || ($block instanceof Context && $ids !== [])
                    || ($block instanceof Example && in_array($block->id(), $ids, true))),
        ));
    }

    /**
     * Tells the context the titles above it, and the count of the lines its
     * spec file declares examples on.
     *
     * @param list<string> $titles the spec file's title first, then every enclosing describe and context
     */
    public function under(array $titles, DeclaredLines $declaredLines): void
    {
        $this->titles = $titles;
        $this->declaredLines = $declaredLines;
    }

    /**
     * Tells every block this context collected the titles above it, and
     * counts the lines its examples are declared on, before anything prunes
     * them.
     */
    private function placeChildren(): void
    {
        $titles = [...$this->titles, $this->numberedTitle()];
        $declaredLines = $this->declaredLines ?? new DeclaredLines();

        foreach ($this->specBlocks as $block) {
            if ($block instanceof self) {
                $block->under($titles, $declaredLines);
            } elseif ($block instanceof Example) {
                $block->under($titles);
                $declaration = $block->declaration();

                if ($declaration !== null) {
                    $declaredLines->note(...$declaration);
                }
            }
        }
    }

    /**
     * Runs this context whole whatever lines are targeted: an enclosing
     * context was asked for whole.
     */
    public function keepWhole(): void
    {
        $this->keptWhole = true;
    }

    /**
     * Whether a targeted line falls in this context but in none of its
     * children.
     *
     * @param list<int> $lines
     */
    private function askedWholeBy(array $lines): bool
    {
        foreach ($lines as $line) {
            if (!$this->containsLine($line)) {
                continue;
            }

            foreach ($this->specBlocks as $block) {
                if (($block instanceof Example || $block instanceof Context) && $block->containsLine($line)) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }

    /**
     * Checks whether a line number falls within this context's closure,
     * used to resolve "file.spec.php:LINE" run targets.
     *
     * @param int $line the targeted line number
     * @return bool true when the line is within the closure's span
     */
    public function containsLine(int $line): bool
    {
        $reflection = new ReflectionFunction($this->specBlock);

        return $line >= $reflection->getStartLine() && $line <= $reflection->getEndLine();
    }

    /**
     * Sets a named property on the world by invoking the setter closure.
     * Closure parameters with type hints are auto-resolved as mock doubles.
     *
     * @param string $property property name on the world
     * @param Closure $setter factory closure returning the value
     * @return void
     */
    public function modify(string $property, Closure $setter): void
    {
        $this->bindings[] = ['named', $property, $setter];
    }

    /**
     * Invokes a closure with auto-resolved mock doubles for its type-hinted parameters.
     * Used by this() when called with a single closure argument.
     *
     * @param Closure $setter injection closure
     * @return void
     */
    public function modifyWithInjection(Closure $setter): void
    {
        $this->bindings[] = ['injection', null, $setter];
    }


    /**
     * Evaluates an injection-style this() binding, resolving type-hinted mock parameters.
     */
    private function evaluateInjection(Closure $setter, ExampleArguments $arguments): void
    {
        $args = $arguments->forThis($setter);
        if (!empty($args)) {
            $setter(...$args);
        }
    }

    /**
     * Forgets the previous example's this() values and arranges this example's.
     * A named this() is built when the example first reads it, after the hooks;
     * the doubles it asks for are made now, so the hooks and the example find
     * them on $this before the value exists. An injection this() runs now, since
     * its doubles are all it is for.
     */
    private function reapplyBindings(ExampleArguments $arguments): void
    {
        foreach ($this->boundNames() as $property) {
            unset($this->world->$property);
        }
        $this->world->__phpspec_arguments = $arguments;
        $this->world->__phpspec_pending_bindings = [];

        foreach ($this->bindings as [$kind, $property, $setter]) {
            if ($kind === 'named' && $property !== null) {
                $args = $arguments->forThis($setter);
                $this->world->__phpspec_pending_bindings[$property] = static fn(): mixed => $setter(...$args);
            } else {
                $this->evaluateInjection($setter, $arguments);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function boundNames(): array
    {
        return array_values(array_filter(array_column($this->bindings, 1), static fn(?string $property): bool => $property !== null));
    }

    private function numberedTitle(): string
    {
        return $this->ordinal === 1 ? $this->writtenTitle() : $this->writtenTitle() . ' #' . $this->ordinal;
    }
}
