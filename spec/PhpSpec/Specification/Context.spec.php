<?php

use PhpSpec\Coverage\CoverageDriver;
use PhpSpec\Coverage\CoverageRegistry;
use PhpSpec\Coverage\PerExampleCollector;
use PhpSpec\FilterRegistry;
use PhpSpec\LineTargetRegistry;
use PhpSpec\Mock\HeldCalls;
use PhpSpec\Mock\UnexpectedCallException;
use PhpSpec\Report\DoubleLabels;
use PhpSpec\Specification\Context;
use PhpSpec\Specification\Subject;
use PhpSpec\Result\ContextResult;
use PhpSpec\StopConditions;
use PhpSpec\StopRegistry;
use PhpSpec\TitleFilter;

interface ContextSpecMailer
{
    public function send(string $message): void;
}

describe(Context::class, function() {

    it("instantiates", function() {
        $ctx = new Context("test context", function() {});
        expect($ctx)->toBeAnInstanceOf(Context::class);
    });

    it("runs its closure and returns a ContextResult", function() {
        $ctx = new Context("test context", function() {});
        $ctx->setWorld(new Subject());
        $result = $ctx->run();
        expect($result)->toBeAnInstanceOf(ContextResult::class)
            ->and($result->getTitle())->toBe("test context");
    });

    it("leaves the example it runs inside its doubles' names and the calls it holds", function () {
        $outer = mock(ContextSpecMailer::class);
        $named = DoubleLabels::of($outer);
        HeldCalls::hold($outer, 'send', ['hi'], new UnexpectedCallException('send("hi") was called'));
        $ctx = new Context("nested", function () {
            it("makes and calls its own doubles", function (ContextSpecMailer $mailer) {
                mock(ContextSpecMailer::class);
                expect(1)->toBe(2);
            });
        });
        $ctx->setWorld(new Subject());

        $ctx->run();

        expect(DoubleLabels::of($outer))->toBe($named)
            ->and(HeldCalls::take()?->getMessage())->toBe('send("hi") was called');
    });

    it("collects nested examples", function() {
        $ran = false;
        $ctx = new Context("test context", function() use (&$ran) {
            it("runs", function() use (&$ran) {
                $ran = true;
            });
        });
        $ctx->setWorld(new Subject());
        $result = $ctx->run();
        expect($ran)->toBe(true)
            ->and($result->getResults())->toHaveCount(1);
    });

    it("catches errors in closure", function() {
        $ctx = new Context("broken", function() {
            throw new \RuntimeException("boom");
        });
        $ctx->setWorld(new Subject());
        $result = $ctx->run();
        expect($result->isError())->toBe(true);
    });

    it("fails each example that reads a this() whose binding throws, and leaves one that never reads it alone", function() {
        $ctx = new Context("broken this()", function() {
            this('money', fn() => throw new \RuntimeException('not yet'));
            it("one", function() { expect($this->money)->toBeNull(); });
            it("two", function() { expect($this->money)->toBeNull(); });
            it("three", function() { expect(true)->toBeTrue(); });
        });
        $world = new Subject();
        $ctx = $ctx->withWorld($world);
        $ctx->setWorld($world);

        $original = \PhpSpec\EventDispatcher\DispatcherRegistry::dispatcher();
        \PhpSpec\EventDispatcher\DispatcherRegistry::set(new \PhpSpec\EventDispatcher\Dispatcher());
        try {
            $results = $ctx->run()->getResults();
        } finally {
            \PhpSpec\EventDispatcher\DispatcherRegistry::set($original);
        }

        expect($results)->toHaveCount(3)
            ->and($results[0]->isError())->toBeTrue()
            ->and($results[0]->getMessage())->toBe('not yet')
            ->and($results[0]->getTitle())->toBe('one')
            ->and($results[1]->isError())->toBeTrue()
            ->and($results[2]->isError())->toBeFalse();
    });

    it("fails the example whose beforeEach threw, and goes on to the next", function() {
        $ctx = new Context("broken hook", function() {
            beforeEach(function() { throw new \RuntimeException('no setup'); });
            it("one", function() { expect(true)->toBeTrue(); });
            it("two", function() { expect(true)->toBeTrue(); });
        });
        $ctx->setWorld(new Subject());

        $results = $ctx->run()->getResults();

        expect($results)->toHaveCount(2)
            ->and($results[1]->isError())->toBeTrue()
            ->and($results[1]->getMessage())->toBe('no setup');
    });

    it("reports what its body and beforeAll raise on its first example, and what its afterAll raises on its last", function() {
        $ctx = new Context("noted", function() {
            trigger_error('described', E_USER_WARNING);
            beforeAll(fn() => trigger_error('set up', E_USER_NOTICE));
            afterAll(fn() => trigger_error('torn down', E_USER_DEPRECATED));
            it("one", fn() => expect(true)->toBeTrue());
            it("two", fn() => expect(true)->toBeTrue());
        });
        $ctx->setWorld(new Subject());

        [$one, $two] = $ctx->run()->getResults();

        expect(array_column($one->getWarnings(), 'message'))->toBe(['described'])
            ->and(array_column($one->getNotices(), 'message'))->toBe(['set up'])
            ->and(array_column($two->getDeprecations(), 'message'))->toBe(['torn down'])
            ->and([...$two->getWarnings(), ...$two->getNotices(), ...$one->getDeprecations()])->toBe([]);
    });

    it("reports what an example's beforeEach and afterEach raise on that example", function() {
        $ctx = new Context("hooked", function() {
            beforeEach(fn() => trigger_error('set up', E_USER_WARNING));
            afterEach(fn() => trigger_error('torn down', E_USER_NOTICE));
            it("one", fn() => expect(true)->toBeTrue());
            it("two", fn() => expect(true)->toBeTrue());
        });
        $ctx->setWorld(new Subject());

        foreach ($ctx->run()->getResults() as $example) {
            expect(array_column($example->getWarnings(), 'message'))->toBe(['set up'])
                ->and(array_column($example->getNotices(), 'message'))->toBe(['torn down']);
        }
    });

    it("reports what its body raised on the error it broke with", function() {
        $ctx = new Context("broken", function() {
            trigger_error('described', E_USER_WARNING);
            beforeAll(function () { throw new \RuntimeException('no setup'); });
            it("never runs", fn() => expect(true)->toBeTrue());
        });
        $ctx->setWorld(new Subject());

        $results = $ctx->run()->getResults();

        expect(end($results)->isError())->toBeTrue()
            ->and(array_column($results[0]->getWarnings(), 'message'))->toBe(['described']);
    });

    it("keeps what an example's hooks hand over about it, its teardown's read once that is done", function() {
        $ctx = new Context("attached", function() {
            beforeEach(function() { \PhpSpec\attach('set up', 'from beforeEach'); });
            afterEach(function() { \PhpSpec\attach('torn down', 'from afterEach'); });
            it("fails", function() {
                \PhpSpec\attach('ran', 'from the example');
                expect(1)->toBe(2);
            });
        });
        $ctx->setWorld(new Subject());

        expect($ctx->run()->getResults()[0]->getAttachments())->toBe(['set up' => 'from beforeEach', 'ran' => 'from the example', 'torn down' => 'from afterEach']);
    });

    it("keeps what was handed over on an example its hook broke, before or after it", function() {
        $ctx = new Context("broken while attaching", function() {
            beforeEach(function() {
                \PhpSpec\attach('set up', 'half done');
                throw new \RuntimeException('no setup');
            });
            it("one", function() { expect(true)->toBeTrue(); });
        });
        $ctx->setWorld(new Subject());
        $teardown = new Context("broken teardown while attaching", function() {
            afterEach(function() {
                \PhpSpec\attach('torn down', 'half undone');
                throw new \RuntimeException('no teardown');
            });
            it("one", function() {
                \PhpSpec\attach('ran', 'green');
                expect(true)->toBeTrue();
            });
        });
        $teardown->setWorld(new Subject());

        expect($ctx->run()->getResults()[0]->getAttachments())->toBe(['set up' => 'half done'])
            ->and($teardown->run()->getResults()[0]->getAttachments())->toBe(['ran' => 'green', 'torn down' => 'half undone']);
    });

    it("hands what its body and a beforeAll handed over to each example under it that fails, nested ones too, theirs winning", function() {
        $ctx = new Context("Server", function() {
            \PhpSpec\attach('fixture', 'from the body');
            beforeAll(function() {
                \PhpSpec\attach('log', 'booted');
                \PhpSpec\attach('port', '8080');
            });
            it("answers", function() {
                \PhpSpec\attach('port', '7070');
                expect(1)->toBe(2);
            });
            it("passes", function() {});
            context("when busy", function() {
                beforeAll(function() { \PhpSpec\attach('port', '9090'); });
                it("queues", function() { expect(1)->toBe(2); });
            });
        });
        $ctx->setWorld(new Subject());
        [$answers, $passes, $busy] = $ctx->run()->getResults();

        expect($answers->getAttachments())->toBe(['fixture' => 'from the body', 'log' => 'booted', 'port' => '7070'])
            ->and($passes->getAttachments())->toBe([])
            ->and($busy->getResults()[0]->getAttachments())->toBe(['fixture' => 'from the body', 'log' => 'booted', 'port' => '9090']);
    });

    it("puts what a beforeAll that left the examples out handed over on the first one it leaves out, once", function() {
        $ctx = new Context("Remote", function() {
            beforeAll(function() {
                \PhpSpec\attach('network', 'no route to host');
                skip('no network');
            });
            context("when online", function() {
                it("fetches", function() {});
            });
            it("posts", function() {});
        });
        $ctx->setWorld(new Subject());
        [$online, $posts] = $ctx->run()->getResults();

        expect($online->getResults()[0]->getAttachments())->toBe(['network' => 'no route to host'])
            ->and($posts->getAttachments())->toBe([]);
    });

    it("puts what the setup and a broken afterAll handed over on the context's error, the afterAll's winning", function() {
        $ctx = new Context("Server", function() {
            beforeAll(function() {
                \PhpSpec\attach('log', 'booted');
                \PhpSpec\attach('state', 'up');
            });
            afterAll(function() {
                \PhpSpec\attach('state', 'stuck');
                throw new RuntimeException('would not stop');
            });
            it("answers", function() {});
        });
        $ctx->setWorld(new Subject());

        expect(array_map(fn($child) => $child->getAttachments(), $ctx->run()->getResults()))->toBe([[], ['log' => 'booted', 'state' => 'stuck']]);
    });

    it("puts what a beforeAll that threw handed over on the context's error", function() {
        $ctx = new Context("Server", function() {
            beforeAll(function() {
                \PhpSpec\attach('log', 'port taken');
                throw new RuntimeException('would not start');
            });
            it("answers", function() {});
        });
        $ctx->setWorld(new Subject());

        expect(array_map(fn($child) => $child->getAttachments(), $ctx->run()->getResults()))->toBe([['log' => 'port taken']]);
    });

    it("fails the example whose afterEach threw, and goes on to the next", function() {
        $ctx = new Context("broken teardown", function() {
            afterEach(function() { throw new \RuntimeException('no teardown'); });
            it("one", function() { expect(true)->toBeTrue(); });
            it("two", function() { expect(true)->toBeTrue(); });
        });
        $ctx->setWorld(new Subject());

        $results = $ctx->run()->getResults();

        expect($results)->toHaveCount(2)
            ->and($results[0]->isError())->toBeTrue()
            ->and($results[0]->getMessage())->toBe('no teardown')
            ->and($results[0]->getTitle())->toBe('one');
    });

    it("keeps what the hooks printed with the example's output, around what the body printed", function() {
        $ctx = new Context("printing hooks", function() {
            beforeEach(function() { echo "setup "; });
            afterEach(function() { echo " teardown"; });
            it("prints", function() { echo "body"; });
        });
        $ctx->setWorld(new Subject());

        $results = $ctx->run()->getResults();

        expect($results[0]->getOutput())->toBe("setup body teardown");
    });

    it("exposes a mock injected into a this() on the world, under the parameter's name, for the example's duration", function() {
        $world = new Subject();
        $seen = null;
        $ctx = new Context("injected this()", function() use ($world, &$seen) {
            this('notifier', fn (ContextSpecMailer $mailer) => new \stdClass());
            it("reads the mailer", function() use ($world, &$seen) { $seen = $world->mailer; });
        });
        $ctx->setWorld($world);

        $ctx->run();

        expect($seen)->toBeAnInstanceOf(ContextSpecMailer::class)
            ->and(isset($world->mailer))->toBeFalse();
    });

    it("hands each example a mock of its own, never the previous example's", function() {
        $seen = [];
        $ctx = new Context("fresh mocks", function() use (&$seen) {
            this('notifier', fn (ContextSpecMailer $mailer) => new \stdClass());
            beforeEach(function (ContextSpecMailer $mailer) use (&$seen) { $seen[] = $mailer; });
            it("one", function() {});
            it("two", function() {});
        });
        $ctx->setWorld(new Subject());

        $ctx->run();

        expect($seen)->toHaveCount(2)
            ->and($seen[0])->not()->toBe($seen[1]);
    });

    it("runs beforeEach hooks before each example", function() {
        $log = [];
        $ctx = new Context("hooks test", function() use (&$log) {
            beforeEach(function() use (&$log) {
                $log[] = 'before';
            });
            it("first", function() use (&$log) {
                $log[] = 'ex1';
            });
            it("second", function() use (&$log) {
                $log[] = 'ex2';
            });
        });
        $ctx->setWorld(new Subject());
        $ctx->run();
        expect($log)->toBe(['before', 'ex1', 'before', 'ex2']);
    });

    it("runs afterEach hooks after each example", function() {
        $log = [];
        $ctx = new Context("hooks test", function() use (&$log) {
            afterEach(function() use (&$log) {
                $log[] = 'after';
            });
            it("first", function() use (&$log) {
                $log[] = 'ex1';
            });
        });
        $ctx->setWorld(new Subject());
        $ctx->run();
        expect($log)->toBe(['ex1', 'after']);
    });

    it("marks all child examples as pending when context is pending", function() {
        $ran = false;
        $ctx = new Context("pending context", function() use (&$ran) {
            it("should not run", function() use (&$ran) {
                $ran = true;
            });
        });
        $ctx->setPending(true);
        $ctx->setWorld(new Subject());
        $result = $ctx->run();
        expect($ran)->toBe(false)
            ->and($result->getResults())->toHaveCount(1)
            ->and($result->getResults()[0]->isPending())->toBe(true);
    });

    it("skips hooks for pending examples", function() {
        $log = [];
        $ctx = new Context("pending hooks test", function() use (&$log) {
            beforeEach(function() use (&$log) {
                $log[] = 'before';
            });
            afterEach(function() use (&$log) {
                $log[] = 'after';
            });
            it("should not run hooks", function() use (&$log) {
                $log[] = 'ex1';
            });
        });
        $ctx->setPending(true);
        $ctx->setWorld(new Subject());
        $ctx->run();
        expect($log)->toBe([]);
    });

    it("collects xit as pending example", function() {
        $ran = false;
        $ctx = new Context("xit test", function() use (&$ran) {
            xit("pending example", function() use (&$ran) {
                $ran = true;
            });
        });
        $ctx->setWorld(new Subject());
        $result = $ctx->run();
        expect($ran)->toBe(false)
            ->and($result->getResults())->toHaveCount(1)
            ->and($result->getResults()[0]->isPending())->toBe(true);
    });

    it("collects xdescribe as pending context", function() {
        $ran = false;
        $ctx = new Context("xdescribe test", function() use (&$ran) {
            xdescribe("pending context", function() use (&$ran) {
                it("inner example", function() use (&$ran) {
                    $ran = true;
                });
            });
        });
        $ctx->setWorld(new Subject());
        $result = $ctx->run();
        expect($ran)->toBe(false);
    });

    it("runs only focused examples when fit is used", function() {
        $log = [];
        $ctx = new Context("focus test", function() use (&$log) {
            it("unfocused", function() use (&$log) {
                $log[] = 'unfocused';
            });
            fit("focused", function() use (&$log) {
                $log[] = 'focused';
            });
        });
        $ctx->setWorld(new Subject());
        $result = $ctx->run();
        expect($log)->toBe(['focused'])
            ->and($result->getResults())->toHaveCount(2)
            ->and($result->getResults()[0]->isPending())->toBe(true)
            // Left out by the focus, and said so: the run can then warn, and a
            // reader does not take the sibling for work deferred on purpose.
            ->and($result->getResults()[0]->isLeftOutByFocus())->toBe(true)
                ->and($result->getResults()[0]->getReason())->toBe('left out by focus')
                ->and($result->getResults()[1]->isLeftOutByFocus())->toBe(false);
    });

    it("runs beforeAll once before all examples", function() {
        $log = [];
        $ctx = new Context("beforeAll test", function() use (&$log) {
            beforeAll(function() use (&$log) {
                $log[] = 'beforeAll';
            });
            it("first", function() use (&$log) {
                $log[] = 'ex1';
            });
            it("second", function() use (&$log) {
                $log[] = 'ex2';
            });
        });
        $ctx->setWorld(new Subject());
        $ctx->run();
        expect($log)->toBe(['beforeAll', 'ex1', 'ex2']);
    });

    it("runs afterAll once after all examples", function() {
        $log = [];
        $ctx = new Context("afterAll test", function() use (&$log) {
            afterAll(function() use (&$log) {
                $log[] = 'afterAll';
            });
            it("first", function() use (&$log) {
                $log[] = 'ex1';
            });
            it("second", function() use (&$log) {
                $log[] = 'ex2';
            });
        });
        $ctx->setWorld(new Subject());
        $ctx->run();
        expect($log)->toBe(['ex1', 'ex2', 'afterAll']);
    });

    it("keeps the examples that ran when afterAll throws, and the error after them", function() {
        $ctx = new Context("Server", function() {
            afterAll(function() {
                throw new RuntimeException('would not stop');
            });
            it("answers", function() {});
            it("pages", function() {});
        });
        $ctx->setWorld(new Subject());
        $result = $ctx->run();

        expect(array_map(fn($child) => [$child->getTitle(), $child->isError()], $result->getResults()))->toBe([['answers', false], ['pages', false], ['Server', true]])
            ->and($result->isError())->toBe(true);
    });

    it("runs all children inside fdescribe", function() {
        $log = [];
        $ctx = new Context("fdescribe test", function() use (&$log) {
            it("unfocused sibling", function() use (&$log) {
                $log[] = 'sibling';
            });
            fdescribe("focused context", function() use (&$log) {
                it("child 1", function() use (&$log) {
                    $log[] = 'child1';
                });
                it("child 2", function() use (&$log) {
                    $log[] = 'child2';
                });
            });
        });
        $ctx->setWorld(new Subject());
        $result = $ctx->run();
        expect($log)->toContain('child1')
            ->and($log)->toContain('child2');
    });

    it("inherits parent hooks in nested contexts", function() {
        $log = [];
        $ctx = new Context("parent", function() use (&$log) {
            beforeEach(function() use (&$log) {
                $log[] = 'parent-before';
            });
            afterEach(function() use (&$log) {
                $log[] = 'parent-after';
            });
            context("child", function() use (&$log) {
                it("nested example", function() use (&$log) {
                    $log[] = 'nested';
                });
            });
        });
        $ctx->setWorld(new Subject());
        $ctx->run();
        expect($log)->toContain('parent-before')
            ->and($log)->toContain('nested')
            ->and($log)->toContain('parent-after');
    });

    it("uses this() to modify world properties", function() {
        $ctx = new Context("this() test", function() {
            this("calculator", fn() => new \stdClass());
            it("has the this() value", function() {
                expect($this->calculator)->toBeAnInstanceOf(\stdClass::class);
            });
        });
        $world = new Subject();
        $ctx = $ctx->withWorld($world);
        $ctx->setWorld($world);
        $result = $ctx->run();
        expect($result->isError())->toBe(false)
            ->and($result->getResults()[0]->isFailure())->toBe(false);
    });

    it("uses its function as alias for it", function() {
        $ran = false;
        $ctx = new Context("its test", function() use (&$ran) {
            its("works via its", function() use (&$ran) {
                $ran = true;
            });
        });
        $ctx->setWorld(new Subject());
        $ctx->run();
        expect($ran)->toBe(true);
    });

    it("uses xcontext as alias for xdescribe", function() {
        $ran = false;
        $ctx = new Context("xcontext test", function() use (&$ran) {
            xcontext("skipped", function() use (&$ran) {
                it("should not run", function() use (&$ran) {
                    $ran = true;
                });
            });
        });
        $ctx->setWorld(new Subject());
        $ctx->run();
        expect($ran)->toBe(false);
    });

    it("uses fcontext as alias for fdescribe", function() {
        $log = [];
        $ctx = new Context("fcontext test", function() use (&$log) {
            it("unfocused", function() use (&$log) {
                $log[] = 'unfocused';
            });
            fcontext("focused context", function() use (&$log) {
                it("focused child", function() use (&$log) {
                    $log[] = 'focused';
                });
            });
        });
        $ctx->setWorld(new Subject());
        $ctx->run();
        expect($log)->toContain('focused');
    });

    it("tracks error state", function() {
        $ctx = new Context("error test", function() {});
        expect($ctx->isError())->toBe(false);
        $ctx->setError(new \PhpSpec\Specification\ExampleError("err", new \RuntimeException("err")));
        expect($ctx->isError())->toBe(true);
    });

    it("tracks focused state", function() {
        $ctx = new Context("focus test", function() {});
        expect($ctx->isFocused())->toBe(false);
        $ctx->setFocused(true);
        expect($ctx->isFocused())->toBe(true);
    });

    it("pending function throws PendingException", function() {
        $ctx = new Context("pending test", function() {
            it("is pending", function() {
                pending("Not yet implemented");
            });
        });
        $ctx->setWorld(new Subject());
        $result = $ctx->run();
        expect($result->getResults())->toHaveCount(1)
            ->and($result->getResults()[0]->isPending())->toBe(true);
    });

    it("skip function throws SkippedException", function() {
        $ctx = new Context("skip test", function() {
            it("is skipped", function() {
                skip("Skipped");
            });
        });
        $ctx->setWorld(new Subject());
        $result = $ctx->run();
        expect($result->getResults())->toHaveCount(1)
            ->and($result->getResults()[0]->isSkipped())->toBe(true);
    });

    it("nested contexts inherit this() bindings", function() {
        $ctx = new Context("this() inheritance", function() {
            this("value", fn() => 42);
            context("nested", function() {
                it("has the this() value", function() {
                    expect($this->value)->toBe(42);
                });
            });
        });
        $world = new Subject();
        $ctx = $ctx->withWorld($world);
        $ctx->setWorld($world);
        $result = $ctx->run();
        // The nested context should have 1 child result
        $nestedCtx = $result->getResults()[0];
        expect($nestedCtx->getResults())->toHaveCount(1);
    });

    it("builds a this() when an example first reads it, once for that example, and afresh for the next", function() {
        $built = 0;
        $seen = [];
        $ctx = new Context("lazy this()", function() use (&$built, &$seen) {
            this("val", function() use (&$built) {
                return ++$built;
            });
            it("reads twice", function() use (&$seen) {
                $seen[] = $this->val;
                $seen[] = $this->val;
            });
            it("reads once more", function() use (&$seen) {
                $seen[] = $this->val;
            });
        });
        $world = new Subject();
        $ctx = $ctx->withWorld($world);
        $ctx->setWorld($world);

        $ctx->run();

        expect($seen)->toBe([1, 1, 2])
            ->and($built)->toBe(2);
    });

    it("judges each expectation on the object as it stands on that line, and reports them in the order written", function() {
        $ctx = new Context("timing", function() {
            it("counts before and after adding", function() {
                $items = new ArrayObject();
                expect($items)->toHaveCount(0);
                $items->append('one');
                expect($items)->toHaveCount(1)
                    ->and($items)->toHaveCount(5);
            });
        });
        $world = new Subject();
        $ctx = $ctx->withWorld($world);
        $ctx->setWorld($world);

        $matches = $ctx->run()->getResults()[0]->getResults();

        expect(array_map(fn($match) => $match->isFailure(), $matches))->toBe([false, false, true]);
    });

    it("leaves a this() nobody reads unbuilt", function() {
        $built = 0;
        $ctx = new Context("unread this()", function() use (&$built) {
            this("val", function() use (&$built) {
                return ++$built;
            });
            it("looks elsewhere", function() {
                expect(true)->toBeTrue();
            });
        });
        $world = new Subject();
        $ctx = $ctx->withWorld($world);
        $ctx->setWorld($world);

        $ctx->run();

        expect($built)->toBe(0);
    });

    it("lets a hook arrange what a this() consumes, the this() being built after the hooks ran", function() {
        $ctx = new Context("hook before this()", function() {
            this("answer", fn() => $this->base + 2);
            beforeEach(function() {
                $this->base = 40;
            });
            it("adds up", function() {
                expect($this->answer)->toBe(42);
            });
        });
        $world = new Subject();
        $ctx = $ctx->withWorld($world);
        $ctx->setWorld($world);

        $results = $ctx->run()->getResults();

        expect($results[0]->isError())->toBeFalse()
            ->and($results[0]->isFailure())->toBeFalse();
    });

    it("re-evaluates this() bindings for each example", function() {
        $counter = 0;
        $ctx = new Context("this() re-eval", function() use (&$counter) {
            this("val", function() use (&$counter) {
                $counter++;
                return $counter;
            });
            it("first", function() {
                expect($this->val)->toBeOfType('int');
            });
            it("second", function() {
                expect($this->val)->toBeOfType('int');
            });
        });
        $world = new Subject();
        $ctx = $ctx->withWorld($world);
        $ctx->setWorld($world);
        $ctx->run();
        expect($counter)->toBe(2);
    });

    it("addMatcher registers custom matchers", function() {
        $ctx = new Context("custom matcher", function() {
            it("uses custom matcher", function() {
                addMatcher('toBeEven', fn($v) => $v % 2 === 0, 'Expected %s to be even');
                expect(4)->toBeEven();
            });
        });
        $ctx->setWorld(new Subject());
        $result = $ctx->run();
        expect($result->isError())->toBe(false);
    });

    it("custom matcher with closure message", function() {
        $ctx = new Context("custom matcher closure msg", function() {
            it("works", function() {
                \PhpSpec\Specification\Expectation::addMatcher('toBeMultipleOf', fn($v, $d) => $v % $d === 0, fn($v, $d) => "Expected $v to be multiple of $d");
                expect(10)->toBeMultipleOf(5);
            });
        });
        $ctx->setWorld(new Subject());
        $result = $ctx->run();
        expect($result->isError())->toBe(false);
    });

    it("resolves this() mocks in beforeEach hooks", function() {
        $resolved = null;
        $ctx = new Context("this() mock resolve", function() use (&$resolved) {
            this(fn(\JsonSerializable $serializer) => null);
            beforeEach(function(\JsonSerializable $serializer) use (&$resolved) {
                $resolved = $serializer;
            });
            it("checks", function() {
                expect(true)->toBeTrue();
            });
        });
        $ctx->setWorld(new Subject());
        $ctx->run();
        expect($resolved)->toBeAnInstanceOf(\JsonSerializable::class);
    });

    it("skips beforeAll and afterAll when pending", function() {
        $log = [];
        $ctx = new Context("pending all hooks", function() use (&$log) {
            beforeAll(function() use (&$log) {
                $log[] = 'beforeAll';
            });
            afterAll(function() use (&$log) {
                $log[] = 'afterAll';
            });
            it("pending", function() use (&$log) {
                $log[] = 'ran';
            });
        });
        $ctx->setPending(true);
        $ctx->setWorld(new Subject());
        $ctx->run();
        expect($log)->toBe([]);
    });

    it("cycles the active coverage collector around each example including hooks", function (CoverageDriver $driver) {
        $log = [];
        allow($driver->start())->toReturnUsing(function() use (&$log) {
            $log[] = 'coverage start';
        });
        allow($driver->stop())->toReturnUsing(function() use (&$log) {
            $log[] = 'coverage stop';
            return ['/project/src/App/Calculator.php' => [12 => 1]];
        });
        $collector = new PerExampleCollector($driver);
        $collector->beginSpec('spec/App/Calculator.spec.php');
        $collecting = CoverageRegistry::collector();
        CoverageRegistry::activate($collector);

        try {
            $ctx = new Context("Calculator", function() use (&$log) {
                beforeEach(function() use (&$log) {
                    $log[] = 'beforeEach';
                });
                afterEach(function() use (&$log) {
                    $log[] = 'afterEach';
                });
                it("adds two numbers", function() use (&$log) {
                    $log[] = 'example';
                });
            });
            $ctx->setWorld(new Subject());
            $ctx->run();
        } finally {
            $collecting === null ? CoverageRegistry::reset() : CoverageRegistry::activate($collecting);
        }

        expect($log)->toBe(['coverage start', 'beforeEach', 'example', 'afterEach', 'coverage stop'])
            ->and($collector->linesOf('/project/src/App/Calculator.php')[12])->toBe([
                'spec/App/Calculator.spec.php::Calculator > adds two numbers',
            ]);
    });

    it("runs only the examples matching the active title filter", function () {
        FilterRegistry::activate(new TitleFilter('wanted'));
        $ran = [];

        try {
            $ctx = new Context("Filtered", function () use (&$ran) {
                it("does the wanted thing", function () use (&$ran) {
                    $ran[] = 'wanted';
                });
                it("does another thing", function () use (&$ran) {
                    $ran[] = 'other';
                });
            });
            $ctx->setWorld(new Subject());
            $result = $ctx->run();
        } finally {
            FilterRegistry::reset();
        }

        expect($ran)->toBe(['wanted'])
            ->and($result->getResults())->toHaveCount(1);
    });

    it("runs only the example at the targeted line", function () {
        $ran = [];
        // The closures below must stay on single lines: the target is
        // the line of the second it() call, three lines down from here.
        $secondLine = __LINE__ + 3;
        $block = function () use (&$ran) {
            it("first", function () use (&$ran) { $ran[] = 'first'; });
            it("second", function () use (&$ran) { $ran[] = 'second'; });
        };
        LineTargetRegistry::add('ctx.spec.php', $secondLine);
        LineTargetRegistry::beginSpec('ctx.spec.php');

        try {
            $ctx = new Context("LineTargeted", $block);
            $ctx->setWorld(new Subject());
            $result = $ctx->run();
        } finally {
            LineTargetRegistry::reset();
        }

        expect($ran)->toBe(['second'])
            ->and($result->getResults())->toHaveCount(1);
    });

    it("runs the example at each of several targeted lines", function () {
        $ran = [];
        $firstLine = __LINE__ + 2;
        $block = function () use (&$ran) {
            it("first", function () use (&$ran) { $ran[] = 'first'; });
            it("second", function () use (&$ran) { $ran[] = 'second'; });
            it("third", function () use (&$ran) { $ran[] = 'third'; });
        };
        LineTargetRegistry::add('ctx.spec.php', $firstLine, $firstLine + 2);
        LineTargetRegistry::beginSpec('ctx.spec.php');

        try {
            $ctx = new Context("LineTargeted", $block);
            $ctx->setWorld(new Subject());
            $ctx->run();
        } finally {
            LineTargetRegistry::reset();
        }

        expect($ran)->toBe(['first', 'third']);
    });

    it("runs no more examples once a stop condition is met", function () {
        $ran = [];
        $block = function () use (&$ran) {
            it("first", function () use (&$ran) { $ran[] = 'first'; throw new \RuntimeException('boom'); });
            it("second", function () use (&$ran) { $ran[] = 'second'; });
        };
        $saved = \PhpSpec\EventDispatcher\DispatcherRegistry::dispatcher();
        \PhpSpec\EventDispatcher\DispatcherRegistry::reset();
        StopRegistry::activate(new StopConditions(onError: true));

        try {
            $ctx = new Context("Halting", $block);
            $ctx->setWorld(new Subject());
            $result = $ctx->run();
        } finally {
            StopRegistry::reset();
            \PhpSpec\EventDispatcher\DispatcherRegistry::set($saved);
        }

        expect($ran)->toBe(['first'])
            ->and($result->getResults())->toHaveCount(1);
    });

    it("runs the whole context when the targeted line is inside it but on no example", function () {
        $ran = [];
        $blockLine = __LINE__ + 1;
        $block = function () use (&$ran) {
            it("first", function () use (&$ran) { $ran[] = 'first'; });
            it("second", function () use (&$ran) { $ran[] = 'second'; });
        };
        LineTargetRegistry::add('ctx.spec.php', $blockLine);
        LineTargetRegistry::beginSpec('ctx.spec.php');

        try {
            $ctx = new Context("WholeContext", $block);
            $ctx->setWorld(new Subject());
            $ctx->run();
        } finally {
            LineTargetRegistry::reset();
        }

        expect($ran)->toBe(['first', 'second']);
    });

    it("runs the whole context when one targeted line asks for it whole, whatever another targets inside an example", function () {
        $ran = [];
        $blockLine = __LINE__ + 1;
        $block = function () use (&$ran) {
            it("first", function () use (&$ran) { $ran[] = 'first'; });
            it("second", function () use (&$ran) { $ran[] = 'second'; });
        };
        LineTargetRegistry::add('ctx.spec.php', $blockLine, $blockLine + 1);
        LineTargetRegistry::beginSpec('ctx.spec.php');

        try {
            $ctx = new Context("WholeContext", $block);
            $ctx->setWorld(new Subject());
            $ctx->run();
        } finally {
            LineTargetRegistry::reset();
        }

        expect($ran)->toBe(['first', 'second']);
    });

    it("keeps a nested context whole when the context around it was asked for whole", function () {
        $ran = [];
        $blockLine = __LINE__ + 1;
        $block = function () use (&$ran) {
            context("nested", function () use (&$ran) {
                it("third", function () use (&$ran) { $ran[] = 'third'; });
                it("fourth", function () use (&$ran) { $ran[] = 'fourth'; });
            });
        };
        LineTargetRegistry::add('ctx.spec.php', $blockLine, $blockLine + 2);
        LineTargetRegistry::beginSpec('ctx.spec.php');

        try {
            $ctx = new Context("Deep", $block);
            $ctx->setWorld(new Subject());
            $ctx->run();
        } finally {
            LineTargetRegistry::reset();
        }

        expect($ran)->toBe(['third', 'fourth']);
    });
});
