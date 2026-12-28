<?php

use PhpSpec\StoryBDD\StepRegistry;
use PhpSpec\StoryBDD\StepMatch;

describe(StepRegistry::class, function () {

    this("registry", fn() => new StepRegistry());

    it("instantiates", function () {
        expect($this->registry)->toBeAnInstanceOf(StepRegistry::class);
    });

    it("rejects a second definition with the same title", function () {
        $this->registry->addStep("I filter the list", function () {});

        expect(fn() => $this->registry->addStep("I filter the list", function () {}))
            ->toThrow(RuntimeException::class);
    });

    // Both registrations live inside the expect closure: expectations are
    // deferred to the example's end, so anything the example body did to the
    // registry afterwards would be what the matcher actually sees.
    it("rejects the duplicate whatever its keyword, because matching is keyword-blind", function () {
        expect(function () {
            $saved = PhpSpec\StoryBDD\StoryBDDRegistry::saveState();

            try {
                given("the list is filtered", function () {});
                then("the list is filtered", function () {});
            } finally {
                PhpSpec\StoryBDD\StoryBDDRegistry::restoreState($saved);
            }
        })->toThrow(RuntimeException::class);
    });

    it("names both definitions in the duplicate error", function () {
        $this->registry->addStep("I filter the list", function () {});

        try {
            $this->registry->addStep("I filter the list", function () {});
        } catch (RuntimeException $e) {
            expect($e->getMessage())->toContain('"I filter the list"')
                ->and($e->getMessage())->toContain('StepRegistry.spec.php');
        }
    });

    it("accepts the same title again after a clear", function () {
        $this->registry->addStep("I filter the list", function () {});
        $this->registry->clear();
        $this->registry->addStep("I filter the list", function () {});

        expect($this->registry->count())->toBe(1);
    });

    it("adopts another registry's definitions as its own", function () {
        $other = new StepRegistry();
        $other->addStep("a basket", function () {});
        $this->registry->addStep("a shelf", function () {});

        $this->registry->adopt($other);

        expect($this->registry->count())->toBe(2)
            ->and($this->registry->match("a basket"))->toBeAnInstanceOf(StepMatch::class);
    });

    it("refuses a title it already has when adopting, naming both definitions", function () {
        $other = new StepRegistry();
        $other->addStep("a basket", function () {});
        $this->registry->addStep("a basket", function () {});

        expect(fn() => $this->registry->adopt($other))->toThrow(RuntimeException::class, sprintf(
            'Step "a basket" is already defined at spec/PhpSpec/StoryBDD/StepRegistry.spec.php:%d; remove the duplicate at spec/PhpSpec/StoryBDD/StepRegistry.spec.php:%d. Step titles must be unique across all steps files, whatever their keyword.',
            __LINE__ - 4,
            __LINE__ - 6,
        ));
    });

    it("returns null for unmatched step", function () {
        expect($this->registry->match("no such step"))->toBeNull();
    });

    it("matches an exact pattern", function () {
        $called = false;
        $this->registry->addStep("I have a greeting", function () use (&$called) {
            $called = true;
        });
        $match = $this->registry->match("I have a greeting");
        expect($match)->toBeAnInstanceOf(StepMatch::class)
            ->and($match->args)->toHaveCount(0);
    });

    it("matches {int} placeholder and captures integer", function () {
        $this->registry->addStep("I have {int} cucumbers", function ($n) {});
        $match = $this->registry->match("I have 5 cucumbers");
        expect($match)->toBeAnInstanceOf(StepMatch::class)
            ->and($match->args[0])->toBe("5");
    });

    it("matches {float} placeholder and captures the decimal", function () {
        $this->registry->addStep("the price is {float}", function ($price) {});
        $match = $this->registry->match("the price is 4.5");
        expect($match)->toBeAnInstanceOf(StepMatch::class)
            ->and($match->args[0])->toBe("4.5");
    });

    it("does not take a decimal for an {int}", function () {
        $this->registry->addStep("the price is {int}", function ($price) {});
        expect($this->registry->match("the price is 4.5"))->toBeNull();
    });

    it("matches {string} placeholder and captures quoted text", function () {
        $this->registry->addStep("I greet {string}", function ($name) {});
        $match = $this->registry->match('I greet "World"');
        expect($match)->toBeAnInstanceOf(StepMatch::class)
            ->and($match->args[0])->toBe("World");
    });

    it("matches {word} placeholder", function () {
        $this->registry->addStep("the color is {word}", function ($color) {});
        $match = $this->registry->match("the color is blue");
        expect($match)->toBeAnInstanceOf(StepMatch::class)
            ->and($match->args[0])->toBe("blue");
    });

    it("matches {*} wildcard placeholder", function () {
        $this->registry->addStep("I see {*}", function ($text) {});
        $match = $this->registry->match("I see everything is fine");
        expect($match)->toBeAnInstanceOf(StepMatch::class)
            ->and($match->args[0])->toBe("everything is fine");
    });

    it("matches multiple placeholders", function () {
        $this->registry->addStep("I have {int} {word} items", function ($n, $kind) {});
        $match = $this->registry->match("I have 3 red items");
        expect($match->args[0])->toBe("3")
            ->and($match->args[1])->toBe("red");
    });

    it("does not match partial text", function () {
        $this->registry->addStep("exact", function () {});
        expect($this->registry->match("exact and more"))->toBeNull();
    });

    it("counts registered steps", function () {
        $registry = new StepRegistry();
        expect($registry->count())->toBe(0);
        $registry->addStep("step one", function () {});
        $registry->addStep("step two", function () {});
        expect($registry->count())->toBe(2);
    });

    it("clears all steps", function () {
        $this->registry->addStep("step one", function () {});
        $this->registry->clear();
        expect($this->registry->count())->toBe(0);
    });

    it("stores the original pattern in the match", function () {
        $this->registry->addStep("I have {int} cucumbers", function ($n) {});
        $match = $this->registry->match("I have 5 cucumbers");
        expect($match->pattern)->toBe("I have {int} cucumbers");
    });

});
