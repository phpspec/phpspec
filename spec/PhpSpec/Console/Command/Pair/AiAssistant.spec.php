<?php

use PhpSpec\Ai\Contracts\ProviderCatalogueInterface;
use PhpSpec\Ai\Contracts\ProviderInterface;
use PhpSpec\Ai\Response;
use PhpSpec\Ai\ToolCall;
use PhpSpec\Configuration;
use PhpSpec\Console\Command\Pair\AiAssistant;
use PhpSpec\Console\Command\Pair\Chooser;
use PhpSpec\Console\Command\Pair\PairOutput;
use PhpSpec\Console\Command\Pair\PairRole;
use PhpSpec\Console\Command\Pair\RoleState;
use PhpSpec\Console\Command\Pair\SpecRunner;
use PhpSpec\Console\Command\Run\RunOutcome;
use PhpSpec\Console\Command\Run\SuiteSummary;
use PhpSpec\Filesystem;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

describe(AiAssistant::class, function () {

    beforeEach(function (Filesystem $fs) {
        allow($fs->mkdir(any()));

        // Every write is tracked by path, with what it wrote; the debug capture
        // under .phpspec/ai/ is bookkeeping, so artifact assertions look through
        // this helper.
        $this->writtenPaths = [];
        $this->written = [];
        $writtenPaths = &$this->writtenPaths;
        $written = &$this->written;
        allow($fs->write(cetera()))->toReturnUsing(function (string $path, string $content) use (&$writtenPaths, &$written) {
            $writtenPaths[] = $path;
            $written[$path] = $content;
        });
        $this->artifactWrites = fn() => array_values(array_filter($this->writtenPaths, fn(string $path) => !str_contains($path, '.phpspec/ai/')));

        $this->buffer = new BufferedOutput();
        $this->pairOutput = new PairOutput($this->buffer);
        $this->answers = [];
        $this->reads = 0;
        $this->chooser = new Chooser($this->pairOutput, true, function () {
            $this->reads++;
            return array_shift($this->answers) ?? '';
        });
        $this->config = new Configuration();

        // A fresh AI-drives role for the write-focused tests; the default (no
        // role passed) is the human driving / AI navigating, where writes are
        // withheld.
        $this->aiDrives = new RoleState(PairRole::AiDrives);

        // Hand-rolled fake: the built-in Double cannot fabricate the concrete
        // Response return type, so we script responses with a closure instead
        $this->provider = new class implements ProviderInterface {
            public ?Closure $responder = null;

            public function chat(array $messages, array $options = []): Response
            {
                return ($this->responder)($messages, $options);
            }
        };

        // Fake spec runner so run_specs and post-write auto-verify never spawn a
        // real phpspec subprocess. Tests set ->outcome to script the result; the
        // default null means auto-verify appends nothing.
        $this->specRunner = new class implements SpecRunner {
            public ?RunOutcome $outcome = null;

            /** @var list<string> */
            public array $arguments = [];

            public function run(string $argument, OutputInterface $output): ?RunOutcome
            {
                $this->arguments[] = $argument;

                return $this->outcome;
            }
        };
    });

    it('shows a navigator offer as a diff and applies it on yes', function (Filesystem $fs) {
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->read(any()))->toReturn("<?php\nnamespace App;\nclass TodoList {}\n");
        allow($fs->mkdir(any()));

        $captured = null;
        $turn = 0;
        $this->provider->responder = function (array $messages) use (&$captured, &$turn) {
            if (++$turn === 1) {
                return new Response('', [new ToolCall('t1', 'offer_change', [
                    'path' => 'src/App/TodoList.php',
                    'content' => "<?php\nnamespace App;\nclass TodoList {\n    public function tasks(): array { return []; }\n}\n",
                    'intent' => 'add a tasks() accessor so the example can assert on it',
                ])]);
            }
            $captured = $messages;

            return new Response('done');
        };

        // Default role: the human drives, the AI navigates and may only offer.
        $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
        $this->answers = ['1'];
        $assistant->handle('how do we make this real?');

        $text = $this->buffer->fetch();
        expect($text)->toContain('add a tasks() accessor');   // the stated intent at the chooser
        expect(array_filter($this->written, fn(string $p) => !str_contains($p, '.phpspec/ai/'), ARRAY_FILTER_USE_KEY))->toHaveLength(1)
            ->and((string) json_encode($captured))->toContain('applied');
    });

    it('keeps a declined offer unwritten and steers the model to re-plan', function (Filesystem $fs) {
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->read(any()))->toReturn("<?php\n// old");
        allow($fs->mkdir(any()));

        $captured = null;
        $turn = 0;
        $this->provider->responder = function (array $messages) use (&$captured, &$turn) {
            if (++$turn === 1) {
                return new Response('', [new ToolCall('t1', 'offer_change', [
                    'path' => 'src/App/TodoList.php',
                    'content' => "<?php\n// new",
                    'intent' => 'rewrite it',
                ])]);
            }
            $captured = $messages;

            return new Response('done');
        };

        $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
        $this->answers = ['3'];
        $assistant->handle('thoughts?');

        expect(($this->artifactWrites)())->toBe([])
            ->and((string) json_encode($captured))->toContain('declined this offer');
    });

    it('verifies a feature offer with the whole suite, not specs alone', function (Filesystem $fs) {
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->read(any()))->toReturn("Feature: Adding\n  Scenario: One\n    Given something\n");
        allow($fs->mkdir(any()));

        $turn = 0;
        $this->provider->responder = function () use (&$turn) {
            if (++$turn === 1) {
                return new Response('', [new ToolCall('t1', 'offer_change', [
                    'path' => 'features/adding.feature',
                    'content' => "Feature: Adding\n  Scenario: One\n    Given something\n    Then it lands\n",
                    'intent' => 'grow the scenario',
                ])]);
            }

            return new Response('done');
        };

        $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
        $this->answers = ['1'];
        $assistant->handle('tighten the feature');

        expect($this->specRunner->arguments)->toContain('--all');
    });

    it('winds the turn down after a verified change instead of registering another suggestion', function (Filesystem $fs) {
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->read(any()))->toReturn("Feature: Adding\n  Scenario: One\n    Given something\n");
        allow($fs->mkdir(any()));

        $captured = null;
        $toolsByRound = [];
        $turn = 0;
        $this->provider->responder = function (array $messages, array $options) use (&$turn, &$captured, &$toolsByRound) {
            $toolsByRound[] = array_map(fn(array $tool) => $tool['name'], $options['tools'] ?? []);

            if (++$turn === 1) {
                return new Response('', [new ToolCall('t1', 'offer_change', [
                    'path' => 'features/adding.feature',
                    'content' => "Feature: Adding\n  Scenario: One\n    Given something\n    Then more\n",
                    'intent' => 'grow the scenario',
                ])]);
            }

            if ($turn === 2) {
                return new Response('', [new ToolCall('t2', 'suggest_next', [
                    'type' => 'example',
                    'target' => 'App\\TodoList',
                    'reason' => 'next up',
                ])]);
            }

            $captured = $messages;

            return new Response('done, handing back');
        };

        $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
        $this->answers = ['1'];
        $assistant->handle('tighten the feature');

        expect($toolsByRound[1])->toBe($toolsByRound[0])
            ->and((string) json_encode($captured))->toContain('hand back')
            ->and($assistant->lastSuggestion())->toBeNull();
    });

    it('hands the acceptance note to the model when an offer is applied', function (Filesystem $fs) {
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->read(any()))->toReturn("<?php\nnamespace App;\nclass TodoList {}\n");
        allow($fs->mkdir(any()));

        $captured = null;
        $turn = 0;
        $this->provider->responder = function (array $messages) use (&$captured, &$turn) {
            if (++$turn === 1) {
                return new Response('', [new ToolCall('t1', 'offer_change', [
                    'path' => 'src/App/TodoList.php',
                    'content' => "<?php\nnamespace App;\nclass TodoList {\n    public function items(): array { return []; }\n}\n",
                    'intent' => 'add an accessor',
                ])]);
            }
            $captured = $messages;

            return new Response('done');
        };

        $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
        $this->answers = ['1, rename the method to tasks'];
        $assistant->handle('how do we make this real?');

        $text = (string) json_encode($captured);
        expect($text)->toContain('The human added')
            ->and($text)->toContain('rename the method to tasks');
    });

    it('hands the decline note to the model as the direction to take instead', function (Filesystem $fs) {
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->read(any()))->toReturn("<?php\n// old");
        allow($fs->mkdir(any()));

        $captured = null;
        $turn = 0;
        $this->provider->responder = function (array $messages) use (&$captured, &$turn) {
            if (++$turn === 1) {
                return new Response('', [new ToolCall('t1', 'offer_change', [
                    'path' => 'src/App/TodoList.php',
                    'content' => "<?php\n// new",
                    'intent' => 'rewrite it',
                ])]);
            }
            $captured = $messages;

            return new Response('done');
        };

        $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
        $this->answers = ['3, make it a Feature instead'];
        $assistant->handle('thoughts?');

        expect(($this->artifactWrites)())->toBe([]);
        $text = (string) json_encode($captured);
        expect($text)->toContain('make it a Feature instead')
            ->and($text)->toContain('Address that');
    });

    it('rejects an offer that would drop spec examples, before any chooser', function (Filesystem $fs) {
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->read(any()))->toReturn("<?php\ndescribe('TodoList', function () {\n    it(\"should add\", fn() => expect(null)->toBe(null));\n    it(\"should tasks\", fn() => expect(null)->toBe(null));\n});\n");

        $captured = null;
        $turn = 0;
        $this->provider->responder = function (array $messages) use (&$captured, &$turn) {
            if (++$turn === 1) {
                return new Response('', [new ToolCall('t1', 'offer_change', [
                    'path' => 'spec/App/TodoList.spec.php',
                    'content' => "<?php\ndescribe('TodoList', function () {\n    it('keeps track of added tasks', fn() => expect(true)->toBe(true));\n});\n",
                    'intent' => 'replace the anemic examples',
                ])]);
            }
            $captured = $messages;

            return new Response('done');
        };

        $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
        $this->answers = ['1'];
        $assistant->handle('sharpen the spec');

        expect(($this->artifactWrites)())->toBe([])
            ->and((string) json_encode($captured))->toContain('drop existing examples');
    });

    it('allows at most one offer per turn, refusing the second', function (Filesystem $fs) {
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->read(any()))->toReturn("<?php\n// old");
        allow($fs->mkdir(any()));

        $captured = null;
        $turn = 0;
        $this->provider->responder = function (array $messages) use (&$captured, &$turn) {
            if (++$turn === 1) {
                return new Response('', [
                    new ToolCall('t1', 'offer_change', ['path' => 'src/A.php', 'content' => "<?php\n// first", 'intent' => 'first change']),
                    new ToolCall('t2', 'offer_change', ['path' => 'src/B.php', 'content' => "<?php\n// second", 'intent' => 'second change']),
                ]);
            }
            $captured = $messages;

            return new Response('done');
        };

        $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
        $this->answers = ['1'];
        $assistant->handle('thoughts?');

        $artifacts = array_filter($this->written, fn(string $p) => !str_contains($p, '.phpspec/ai/'), ARRAY_FILTER_USE_KEY);
        expect($artifacts)->toHaveLength(1);                               // only the first offer landed
        expect((string) json_encode($captured))->toContain('One offer per turn');
    });

    it('ends the driver turn after one artifact instead of chasing a bigger goal', function (Filesystem $fs) {
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->read(any()))->toReturn("<?php\ndescribe(A::class, function () {});\n");

        $calls = 0;
        $this->provider->responder = function () use (&$calls) {
            $calls++;
            if ($calls === 1) {
                return new Response('', [new ToolCall('t1', 'add_example', [
                    'class_name' => 'App/A',
                    'method' => 'sum',
                ])]);
            }

            // The model keeps reaching for more writes to "finish the goal".
            return new Response('', [new ToolCall('t' . $calls, 'write_file', [
                'path' => 'src/App/A.php',
                'content' => '<?php // more',
            ])]);
        };

        $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner);
        $this->answers = ['1'];
        $assistant->handle('get to green');

        // Exactly one artifact landed, and the turn handed back promptly rather
        // than thrashing to the tool-turn ceiling.
        expect(($this->artifactWrites)())->toHaveLength(1)
            ->and($calls)->toBeLessThan(4)
            ->and($this->buffer->fetch())->toContain('one change');
    });

    it('rejects phpspec 8 ObjectBehavior syntax written to a spec path via update_file', function (Filesystem $fs) {
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->read(any()))->toReturn("<?php\ndescribe(Basket::class, function () {});\n");

        $captured = null;
        $turn = 0;
        $this->provider->responder = function (array $messages) use (&$captured, &$turn) {
            if (++$turn === 1) {
                // The DSL guard applies to any write under the spec path, closing the
                // write_file/update_file bypass of the describe/add_example surface.
                return new Response('', [new ToolCall('t1', 'update_file', [
                    'path' => 'spec/App/Basket.spec.php',
                    'content' => "<?php\n\nnamespace spec\\App;\n\nuse App\\Basket;\nuse PhpSpec\\ObjectBehavior;\n\nclass BasketSpec extends ObjectBehavior\n{\n    function it_is_initializable()\n    {\n        \$this->shouldHaveType(Basket::class);\n    }\n}\n",
                ])]);
            }
            $captured = $messages;
            return new Response('done');
        };

        $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner);
        $this->answers = ['1'];
        $assistant->handle('bring it back to green');

        expect(($this->artifactWrites)())->toBe([])
            ->and((string) json_encode($captured))->toContain('describe(');
    });

    it('rejects steps content redefining a title another steps file owns, steering to reuse', function (Filesystem $fs) {
        $cwd = getcwd();
        allow($fs->exists(any()))->toReturnUsing(fn(string $p): bool => in_array($p, [$cwd . '/features', $cwd . '/features/steps/adding.steps.php'], true));
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p): bool => in_array($p, [$cwd . '/features', $cwd . '/features/steps'], true));
        allow($fs->isFile(any()))->toReturnUsing(fn(string $p): bool => str_ends_with($p, 'adding.steps.php'));
        allow($fs->scandir(any()))->toReturnUsing(fn(string $p): array => match ($p) {
            $cwd . '/features' => ['steps'],
            $cwd . '/features/steps' => ['adding.steps.php'],
            default => [],
        });
        allow($fs->read(any()))->toReturnUsing(fn(string $p): string => str_ends_with($p, 'adding.steps.php')
            ? "<?php\ngiven('I have a todo list', function () { \$this->list = new App\\TodoList(); });\n"
            : '');

        $captured = null;
        $turn = 0;
        $this->provider->responder = function (array $messages) use (&$captured, &$turn) {
            if (++$turn === 1) {
                return new Response('', [new ToolCall('t1', 'generate_steps', [
                    'content' => "<?php\ngiven(\"I have a todo list\", function () {\n    \$this->todoList = new App\\TodoList();\n});\n",
                ])]);
            }
            $captured = $messages;

            return new Response('done');
        };

        $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner);
        $this->answers = ['1'];
        $assistant->handle('write the steps for clearing');

        expect(($this->artifactWrites)())->toBe([])
            ->and((string) json_encode($captured))->toContain('already defined in')
            ->and((string) json_encode($captured))->toContain('reuse');
    });

    it('rejects generated steps that drop a definition the steps file already holds', function (Filesystem $fs) {
        $cwd = getcwd();
        allow($fs->exists(any()))->toReturnUsing(fn(string $p): bool => in_array($p, [$cwd . '/features', $cwd . '/features/steps/steps.php'], true));
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p): bool => in_array($p, [$cwd . '/features', $cwd . '/features/steps'], true));
        allow($fs->scandir(any()))->toReturnUsing(fn(string $p): array => match ($p) {
            $cwd . '/features' => ['steps'],
            $cwd . '/features/steps' => ['steps.php'],
            default => [],
        });
        allow($fs->read(any()))->toReturnUsing(fn(string $p): string => str_ends_with($p, '/features/steps/steps.php')
            ? "<?php\ngiven('I have a todo list', function () {});\n"
            : '');

        $captured = null;
        $turn = 0;
        $this->provider->responder = function (array $messages) use (&$captured, &$turn) {
            if (++$turn === 1) {
                return new Response('', [new ToolCall('t1', 'generate_steps', ['content' => "<?php\nwhen('I clear the list', function () {});\n"])]);
            }
            $captured = $messages;

            return new Response('done');
        };

        $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner);
        $this->answers = ['1'];
        $assistant->handle('write the steps for clearing');

        expect(($this->artifactWrites)())->toBe([])
            ->and((string) json_encode($captured))->toContain('I have a todo list')
            ->and((string) json_encode($captured))->toContain('keep');
    });

    it('rejects shouldXxx spec content even without the ObjectBehavior literal', function (Filesystem $fs) {
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->read(any()))->toReturn("<?php\ndescribe(Basket::class, function () {});\n");

        $captured = null;
        $turn = 0;
        $this->provider->responder = function (array $messages) use (&$captured, &$turn) {
            if (++$turn === 1) {
                // The E5-shaped reply: modern-looking describe() wrapping the old
                // matcher DSL. The shared detector catches it, not just the literal.
                return new Response('', [new ToolCall('t1', 'update_file', [
                    'path' => 'spec/App/Basket.spec.php',
                    'content' => "<?php\ndescribe('Basket', function () { it('adds', function () { \$this->add(2, 3)->shouldReturn(5); }); });\n",
                ])]);
            }
            $captured = $messages;

            return new Response('done');
        };

        $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner);
        $this->answers = ['1'];
        $assistant->handle('bring it back to green');

        expect(($this->artifactWrites)())->toBe([])
            // The rejection reached the model as a tool error (not a swallowed crash),
            // steering it back to the phpspec 9 DSL.
            ->and((string) json_encode($captured))->toContain('phpspec 9');
    });

    it('updates an existing file showing what changed', function (Filesystem $fs) {
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->read(any()))->toReturn("<?php\n// old body\n");

        $turn = 0;
        $this->provider->responder = function () use (&$turn) {
            if (++$turn === 1) {
                return new Response('', [new ToolCall('t1', 'update_file', [
                    'path' => 'src/App/Checkout.php',
                    'content' => "<?php\n// new body\n",
                ])]);
            }
            return new Response('done');
        };

        $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner);
        $this->answers = ['1'];
        $assistant->handle('update the checkout class');

        expect(($this->artifactWrites)())->not()->toBe([]);
    });

    it('rejects a spec overwrite via update_file that would drop existing examples', function (Filesystem $fs) {
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->exists(any()))->toReturn(true);
        // The spec on disk has two examples; the rewrite keeps only one.
        allow($fs->read(any()))->toReturn("<?php\ndescribe(Calculator::class, function() {\n    it(\"adds\", fn() => null);\n    it(\"subtracts\", fn() => null);\n});\n");

        $captured = null;
        $turn = 0;
        $this->provider->responder = function (array $messages) use (&$captured, &$turn) {
            if (++$turn === 1) {
                return new Response('', [new ToolCall('t1', 'update_file', [
                    'path' => 'spec/App/Calculator.spec.php',
                    'content' => "<?php\ndescribe(Calculator::class, function() {\n    it(\"adds\", fn() => null);\n});\n",
                ])]);
            }
            $captured = $messages;
            return new Response('done');
        };

        $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner);
        $this->answers = ['1'];
        $assistant->handle('trim the calculator spec');

        expect(($this->artifactWrites)())->toBe([])
            ->and((string) json_encode($captured))->toContain('add_example');
    });

    it('appends a single example with add_example instead of rewriting the whole spec', function (Filesystem $fs) {
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->read(any()))->toReturn("<?php\ndescribe(Calculator::class, function() {\n    it(\"instantiates\", fn() => null);\n});\n");

        $turn = 0;
        $this->provider->responder = function () use (&$turn) {
            if (++$turn === 1) {
                return new Response('', [new ToolCall('t1', 'add_example', [
                    'class_name' => 'App/Calculator',
                    'method' => 'total',
                ])]);
            }
            return new Response('done');
        };

        $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner);
        $this->answers = ['1'];
        $assistant->handle('add a total example to the calculator spec');

        $text = $this->buffer->fetch();
        expect($text)->toContain('[MODIFIED]')
            ->and($text)->not()->toContain('[NEW FILE]');
        $artifact = implode('', array_filter($this->written, fn(string $path) => !str_contains($path, '.phpspec/ai/'), ARRAY_FILTER_USE_KEY));
        expect($artifact)->toContain('should total')
            ->and($artifact)->toContain('instantiates');
    });

    it('does not duplicate an example when add_example targets an already-exemplified method', function (Filesystem $fs) {
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->read(any()))->toReturn("<?php\ndescribe(Calculator::class, function() {\n    it(\"instantiates\", fn() => null);\n    it(\"should total\", fn() => null);\n});\n");

        $turn = 0;
        $this->provider->responder = function () use (&$turn) {
            if (++$turn === 1) {
                return new Response('', [new ToolCall('t1', 'add_example', [
                    'class_name' => 'App/Calculator',
                    'method' => 'total',
                ])]);
            }
            return new Response('done');
        };

        $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner);
        $this->answers = ['1'];
        $assistant->handle('add a total example');

        expect(($this->artifactWrites)())->toBe([])
            ->and($this->buffer->fetch())->toContain('already exists');
    });

    it('is idempotent: describe on an existing spec writes nothing', function (Filesystem $fs) {
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->read(any()))->toReturn("<?php\ndescribe(Ledger::class, function () {});\n");

        $turn = 0;
        $this->provider->responder = function () use (&$turn) {
            if (++$turn === 1) {
                return new Response('', [new ToolCall('t1', 'describe', ['class_name' => 'App/Ledger'])]);
            }
            return new Response('done');
        };

        $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner);
        $this->answers = ['1'];
        $assistant->handle('describe the ledger');

        expect(($this->artifactWrites)())->toBe([])
            ->and($this->buffer->fetch())->toContain('already exists');
    });

    it('auto-verifies after the driver writes, feeding the fresh state back to the model', function (Filesystem $fs) {
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->read(any()))->toReturn("<?php\ndescribe(Calculator::class, function () {});\n");

        $this->specRunner->outcome = new RunOutcome(null, new SuiteSummary(
            'green',
            ['examples' => 1, 'passes' => 1, 'failures' => 0, 'errors' => 0, 'pending' => 0],
        ));

        $secondTurnMessages = null;
        $turn = 0;
        $this->provider->responder = function (array $messages) use (&$secondTurnMessages, &$turn) {
            if (++$turn === 1) {
                return new Response('', [new ToolCall('t1', 'add_example', [
                    'class_name' => 'App/Calculator',
                    'method' => 'total',
                ])]);
            }
            $secondTurnMessages = $messages;
            return new Response('done');
        };

        $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner);
        $this->answers = ['1'];
        $assistant->handle('spec the calculator');

        $json = (string) json_encode($secondTurnMessages);
        expect($json)->toContain('[Auto-verify after your change]')
            ->and($json)->toContain('SUITE: green');
    });

    it('turns a request for permission to offer into the offer itself', function (Filesystem $fs) {
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->read(any()))->toReturn("<?php\nnamespace App;\nclass TodoList {}\n");
        allow($fs->mkdir(any()));

        $seen = [];
        $turn = 0;
        $this->provider->responder = function (array $messages) use (&$seen, &$turn) {
            $seen[] = $messages;
            if (++$turn === 1) {
                return new Response('We should add a tasks() accessor. Shall I offer the updated spec?');
            }
            if ($turn === 2) {
                return new Response('', [new ToolCall('t1', 'offer_change', [
                    'path' => 'src/App/TodoList.php',
                    'content' => "<?php\nnamespace App;\nclass TodoList {\n    public function tasks(): array { return []; }\n}\n",
                    'intent' => 'add a tasks() accessor',
                ])]);
            }

            return new Response('applied');
        };

        $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
        $this->answers = ['1'];
        $assistant->handle('how do we make this real?');

        expect((string) json_encode($seen[1]))->toContain('permission you already have')
            ->and(array_keys($this->written))->toContain(getcwd() . '/src/App/TodoList.php');
    });

    context('in a project with nothing on disk', function () {
        beforeEach(function (Filesystem $fs) {
            allow($fs->exists(any()))->toReturn(false);
            allow($fs->read(any()))->toReturn('');
            allow($fs->isDir(any()))->toReturn(false);
            allow($fs->isFile(any()))->toReturn(false);
            allow($fs->scandir(any()))->toReturn([]);
        });

        it('passes the configured reasoning effort through to the provider', function (Filesystem $fs) {
            $options = null;
            $this->provider->responder = function (array $messages, array $chatOptions) use (&$options) {
                $options = $chatOptions;

                return new Response('done');
            };

            $assistant = new AiAssistant($this->provider, new Configuration(['ai' => ['provider' => 'google', 'api_key' => 'k', 'effort' => 'high']]), $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
            $assistant->handle('hello');

            expect($options['effort'])->toBe('high');
        });

        it('keeps the plain spec run when the landed artifact is a spec', function (Filesystem $fs) {
            allow($fs->mkdir(any()));

            $turn = 0;
            $this->provider->responder = function () use (&$turn) {
                if (++$turn === 1) {
                    return new Response('', [new ToolCall('t1', 'describe', [
                        'class_name' => 'App/Wanted',
                    ])]);
                }

                return new Response('done');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner);
            $this->answers = ['1'];
            $assistant->handle('spec App/Wanted');

            expect($this->specRunner->arguments)->toContain('')
                ->and($this->specRunner->arguments)->not()->toContain('--all');
        });

        it('refuses a write while navigating and an offer while driving, offering both roles the same tools', function (Filesystem $fs) {
            $asked = function (string $tool) {
                $answer = ['tools' => [], 'replied' => null];
                $this->provider->responder = function (array $messages, array $options) use ($tool, &$answer) {
                    if ($answer['tools'] === []) {
                        $answer['tools'] = array_column($options['tools'], 'name');

                        return new Response('', [new ToolCall('t1', $tool, ['path' => 'src/App/Calculator.php', 'content' => "<?php\n", 'intent' => 'a calculator'])]);
                    }
                    $answer['replied'] = (string) json_encode($messages);

                    return new Response('done');
                };

                return function () use (&$answer) {
                    return $answer;
                };
            };

            $navigating = $asked('write_file');
            (new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner))->handle('write a calculator');
            $driving = $asked('offer_change');
            (new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner))->handle('offer a calculator');

            expect($navigating()['replied'])->toContain("won't write files")
                ->and($driving()['replied'])->toContain('offer_change is not mine to use while I drive.')
                ->and($navigating()['tools'])->toBe($driving()['tools'])
                ->and(($this->artifactWrites)())->toBe([]);
        });

        it('registers at most one suggestion per turn, ending the advice in prose', function (Filesystem $fs) {
            $turn = 0;
            $this->provider->responder = function () use (&$turn) {
                if (++$turn === 1) {
                    return new Response('', [new ToolCall('t1', 'suggest_next', ['type' => 'spec', 'target' => 'App\\First', 'reason' => 'one'])]);
                }

                return new Response('My advice in prose.');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
            $assistant->handle('what next?');

            expect($assistant->lastSuggestion()['target'])->toBe('App\\First');
        });

        it('registers the model suggestion for the dispatcher ghost', function (Filesystem $fs) {
            $turn = 0;
            $this->provider->responder = function () use (&$turn) {
                if (++$turn === 1) {
                    return new Response('', [new ToolCall('t1', 'suggest_next', [
                        'type' => 'example',
                        'target' => 'App\\TodoList',
                        'reason' => 'The current examples assert null.',
                    ])]);
                }

                return new Response('Let us make the example real.');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
            expect($assistant->lastSuggestion())->toBeNull();

            $assistant->handle('what next?');

            expect($assistant->lastSuggestion())->toBe(['type' => 'example', 'target' => 'App\\TodoList', 'reason' => 'The current examples assert null.']);
        });

        it('routes ask_user tool calls from the model through the chooser', function (Filesystem $fs) {
            $captured = null;
            $turn = 0;
            $this->provider->responder = function (array $messages) use (&$captured, &$turn) {
                if (++$turn === 1) {
                    return new Response('', [new ToolCall('t1', 'ask_user', [
                        'question' => 'Do you want me to generate the method fooBar()?',
                        'action' => 'generate methods',
                    ])]);
                }
                $captured = $messages;
                return new Response('done');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
            $this->answers = ['2'];
            $assistant->handle('add a fooBar method');

            $text = $this->buffer->fetch();
            expect($text)->toContain('Do you want me to generate the method fooBar()?')
                ->and($text)->toContain('1. Yes')
                ->and((string) json_encode($captured))->toContain('always');
        });


        it('refuses a write tool call while the human drives', function (Filesystem $fs) {
            $captured = null;
            $turn = 0;
            $this->provider->responder = function (array $messages) use (&$captured, &$turn) {
                if (++$turn === 1) {
                    return new Response('', [new ToolCall('t1', 'describe', [
                        'class_name' => 'App/Thing',
                    ])]);
                }
                $captured = $messages;
                return new Response('done');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
            $assistant->handle('write a spec');

            expect(($this->artifactWrites)())->toBe([])
                ->and((string) json_encode($captured))->toContain('navigating')
                // A refused write is not displayed as if it ran.
                ->and($this->buffer->fetch())->not()->toContain('Describe');
        });

        it('blocks write tools when the chooser declines', function (Filesystem $fs) {
            $captured = null;
            $turn = 0;
            $this->provider->responder = function (array $messages) use (&$captured, &$turn) {
                if (++$turn === 1) {
                    return new Response('', [new ToolCall('t1', 'describe', [
                        'class_name' => 'App/Wanted',
                    ])]);
                }
                $captured = $messages;
                return new Response('done');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner);
            $this->answers = ['3'];
            $assistant->handle('spec App/Wanted');

            expect(($this->artifactWrites)())->toBe([])
                // Declining steers the driver back into the cycle, rather than a bare "declined".
                ->and((string) json_encode($captured))->toContain('declined this step');
        });

        it('hands an ask_user note back to the model with the answer', function (Filesystem $fs) {
            $captured = null;
            $turn = 0;
            $this->provider->responder = function (array $messages) use (&$captured, &$turn) {
                if (++$turn === 1) {
                    return new Response('', [new ToolCall('t1', 'ask_user', [
                        'question' => 'Shall I generate fooBar()?',
                        'action' => 'generate methods',
                    ])]);
                }
                $captured = $messages;

                return new Response('done');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
            $this->answers = ['3, name it barFoo instead'];
            $assistant->handle('what next?');

            $text = (string) json_encode($captured);
            expect($text)->toContain('no. The human added')
                ->and($text)->toContain('name it barFoo instead');
        });

        it('hands the confirm-step notes to the driving model, on yes and on no', function (Filesystem $fs) {
            $captured = null;
            $turn = 0;
            $this->provider->responder = function (array $messages) use (&$captured, &$turn) {
                if (++$turn === 1) {
                    return new Response('', [new ToolCall('t1', 'describe', [
                        'class_name' => 'App/Wanted',
                    ])]);
                }
                $captured = $messages;

                return new Response('done');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner);
            $this->answers = ['3, exemplify addTask first'];
            $assistant->handle('spec App/Wanted');

            $text = (string) json_encode($captured);
            expect($text)->toContain('exemplify addTask first')
                ->and($text)->toContain('Address that');

            $captured = null;
            $turn = 0;
            allow($fs->mkdir(any()));
            $accepting = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, new RoleState(PairRole::AiDrives), $this->specRunner);
            $this->answers = ['1, then run it'];
            $accepting->handle('spec App/Wanted');

            $text = (string) json_encode($captured);
            expect($text)->toContain('The human added')
                ->and($text)->toContain('then run it');
        });

        it('writes generated steps to steps.php, or to the steps file the assistant names', function (Filesystem $fs) {
            $turn = 0;
            $this->provider->responder = function () use (&$turn) {
                return match (++$turn) {
                    1 => new Response('', [new ToolCall('t1', 'generate_steps', ['content' => "<?php\ngiven(\"a fresh step\", function () {});\n"])]),
                    default => new Response('done'),
                };
            };
            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner);
            $this->answers = ['1'];
            $assistant->handle('write the steps');

            expect(($this->artifactWrites)())->toBe([getcwd() . '/features/steps/steps.php']);

            $turn = 0;
            $this->writtenPaths = [];
            $this->provider->responder = function () use (&$turn) {
                return match (++$turn) {
                    1 => new Response('', [new ToolCall('t1', 'generate_steps', ['steps_file' => 'web', 'content' => "<?php\ngiven(\"I visit {string}\", function (string \$url) {});\n"])]),
                    default => new Response('done'),
                };
            };
            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner);
            $this->answers = ['1'];
            $assistant->handle('write the web steps');

            expect(($this->artifactWrites)())->toBe([getcwd() . '/features/steps/web.steps.php']);
        });

        it('writes only one artifact per turn while driving, rejecting the rest', function (Filesystem $fs) {
            $captured = null;
            $secondTurnMessages = null;
            $turn = 0;
            $this->provider->responder = function (array $messages, array $options) use (&$captured, &$secondTurnMessages, &$turn) {
                if (++$turn === 1) {
                    return new Response('', [
                        new ToolCall('t1', 'generate_feature', ['feature_name' => 'checkout', 'content' => 'Feature: Checkout']),
                        new ToolCall('t2', 'generate_steps', ['content' => '<?php // steps']),
                        new ToolCall('t3', 'write_file', ['path' => 'src/App/Checkout.php', 'content' => '<?php // class']),
                    ]);
                }
                $captured = $options;
                $secondTurnMessages = $messages;
                return new Response('done');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner);
            $this->answers = ['2'];
            $assistant->handle('build the checkout feature');

            // Only the first artifact is written; the other two are rejected.
            expect(($this->artifactWrites)())->toHaveLength(1)
                ->and((string) json_encode($secondTurnMessages))->toContain('One artifact per turn');

        });

        it('starts a new spec with describe, writing a skeleton', function (Filesystem $fs) {
            $turn = 0;
            $this->provider->responder = function () use (&$turn) {
                if (++$turn === 1) {
                    return new Response('', [new ToolCall('t1', 'describe', ['class_name' => 'App/Ledger'])]);
                }
                return new Response('done');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner);
            $this->answers = ['1'];
            $assistant->handle('start a ledger spec');

            expect(($this->artifactWrites)())->not()->toBe([]);
        });

        it('allows a source write via write_file, unaffected by the spec guard', function (Filesystem $fs) {
            $turn = 0;
            $this->provider->responder = function () use (&$turn) {
                if (++$turn === 1) {
                    return new Response('', [new ToolCall('t1', 'write_file', [
                        'path' => 'src/App/Ledger.php',
                        'content' => "<?php\n\nnamespace App;\n\nclass Ledger {}\n",
                    ])]);
                }
                return new Response('done');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner);
            $this->answers = ['1'];
            $assistant->handle('create the Ledger class');

            expect(($this->artifactWrites)())->not()->toBe([]);
        });

        it('shows the driver\'s stated intent at the confirm prompt', function (Filesystem $fs) {
            $turn = 0;
            $this->provider->responder = function () use (&$turn) {
                if (++$turn === 1) {
                    return new Response('', [new ToolCall('t1', 'describe', [
                        'class_name' => 'App/Ledger',
                        'intent' => 'start a spec that pins down how the ledger records entries',
                    ])]);
                }
                return new Response('done');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner);
            $this->answers = ['1'];
            $assistant->handle('describe the ledger');

            expect($this->buffer->fetch())->toContain('Plan: start a spec that pins down how the ledger records entries');
        });

        it('grounds a symbol via inspect_symbol, reporting its real signatures instead of guessing', function (Filesystem $fs) {
            $captured = null;
            $turn = 0;
            $this->provider->responder = function (array $messages) use (&$captured, &$turn) {
                if (++$turn === 1) {
                    return new Response('', [new ToolCall('t1', 'inspect_symbol', [
                        'fqcn' => 'PhpSpec\\CodeGeneration\\ClassLocation',
                    ])]);
                }
                $captured = $messages;
                return new Response('done');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
            $assistant->handle('what does ClassLocation offer?');

            // The tool result carries the real class surface, not a guess or a "File not found".
            $json = (string) json_encode($captured);
            expect($json)->toContain('class PhpSpec')
                ->and($json)->toContain('isAutoloadable');
        });

        it('reports the structured red/green state from run_specs, not raw stdout', function (Filesystem $fs) {
            $this->specRunner->outcome = new RunOutcome(null, new SuiteSummary(
                'red',
                ['examples' => 1, 'passes' => 0, 'failures' => 1, 'errors' => 0, 'pending' => 0],
                [['subject' => 'App\\Calculator', 'example' => 'adds numbers', 'error' => 'Expected 5 but got 3']],
            ));

            $captured = null;
            $turn = 0;
            $this->provider->responder = function (array $messages) use (&$captured, &$turn) {
                if (++$turn === 1) {
                    return new Response('', [new ToolCall('t1', 'run_specs', ['path' => ''])]);
                }
                $captured = $messages;
                return new Response('done');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
            $assistant->handle('run the specs');

            $json = (string) json_encode($captured);
            expect($json)->toContain('SUITE: red')
                ->and($json)->toContain('adds numbers')
                ->and($json)->toContain('Expected 5 but got 3');
        });

        it('does not auto-verify a write the navigator role refused', function (Filesystem $fs) {
            $this->specRunner->outcome = new RunOutcome(null, new SuiteSummary('green'));

            $secondTurnMessages = null;
            $turn = 0;
            $this->provider->responder = function (array $messages) use (&$secondTurnMessages, &$turn) {
                if (++$turn === 1) {
                    return new Response('', [new ToolCall('t1', 'describe', [
                        'class_name' => 'App/Thing',
                    ])]);
                }
                $secondTurnMessages = $messages;
                return new Response('done');
            };

            // No role passed: the human drives, so the write is refused and nothing lands.
            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
            $assistant->handle('write a spec');

            $json = (string) json_encode($secondTurnMessages);
            expect($json)->toContain('navigating')
                ->and($json)->not()->toContain('[Auto-verify');
        });

        it('reports unknown tools back to the model instead of crashing', function (Filesystem $fs) {
            $captured = null;
            $turn = 0;
            $this->provider->responder = function (array $messages) use (&$captured, &$turn) {
                if (++$turn === 1) {
                    return new Response('', [new ToolCall('t1', 'no_such_tool', [])]);
                }
                $captured = $messages;
                return new Response('done');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
            $assistant->handle('do something odd');

            expect((string) json_encode($captured))->toContain('Unknown tool');
        });

        it('reports a provider failure to the human instead of crashing', function (Filesystem $fs) {
            $this->provider->responder = function () {
                throw new RuntimeException('rate limited');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
            $assistant->handle('anything');

            // The pipeline degrades the failure into prose, so the human reads the
            // real reason and the session keeps going.
            expect($this->buffer->fetch())->toContain('rate limited');
        });

        it('grounds the turn in the real suite state, before the input, when a summary is supplied', function (Filesystem $fs) {
            $captured = null;
            $this->provider->responder = function (array $messages) use (&$captured) {
                $captured = $messages;
                return new Response('ok');
            };

            $summary = new SuiteSummary(
                'red',
                ['examples' => 1, 'passes' => 0, 'failures' => 1, 'errors' => 0, 'pending' => 0],
                [['subject' => 'App\\Calculator', 'example' => 'adds numbers', 'error' => 'Expected 5 but got 3']],
            );

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
            $assistant->handle('what should we do next?', $summary);

            $json = (string) json_encode($captured);
            expect($json)->toContain('[Current situation]')
                ->and($json)->toContain('FAILING')
                ->and($json)->toContain('adds numbers')
                ->and($json)->toContain('Expected 5 but got 3');

            // The grounding is injected before the input, so the model reads state first.
            expect(strpos($json, '[Current situation]'))->toBeLessThan(strpos($json, 'what should we do next?'));
        });

        it('grounds the turn in the resolved TDD step, so the model sees where the cycle stands', function (Filesystem $fs) {
            $captured = null;
            $this->provider->responder = function (array $messages) use (&$captured) {
                $captured = $messages;
                return new Response('ok');
            };

            $summary = new SuiteSummary(
                'red',
                ['examples' => 1, 'passes' => 0, 'failures' => 1, 'errors' => 0, 'pending' => 0],
                [['subject' => 'App\\Calculator', 'example' => 'adds numbers', 'error' => 'Expected 5 but got 3']],
            );

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
            $assistant->handle('what should we do next?', $summary);

            $json = (string) json_encode($captured);
            expect($json)->toContain('[Current situation]')
                ->and($json)->toContain('Current step:');
        });

        it('lets the navigator ask again once its one offer is spent', function (Filesystem $fs) {
            $turn = 0;
            $this->provider->responder = function (array $messages) use (&$turn) {
                if (++$turn === 1) {
                    return new Response('', [new ToolCall('t1', 'offer_change', [
                        'path' => 'src/App/TodoList.php',
                        'content' => "<?php\nnamespace App;\nclass TodoList {}\n",
                        'intent' => 'add the class',
                    ])]);
                }

                return new Response('Shall I try a different shape instead?');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
            $this->answers = ['3'];
            $assistant->handle('offer me something');

            // The offer is spent for this turn, so there is nothing to correct: the
            // model has no way to comply and the human answers instead.
            expect($turn)->toBe(2);
        });

        it('leaves a question that is not asking for permission alone', function (Filesystem $fs) {
            $turn = 0;
            $this->provider->responder = function () use (&$turn) {
                return new Response(++$turn === 1 ? 'What should the argument be?' : 'Should we extract a Basket class?');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
            $assistant->handle('where do we go from here?');
            $assistant->handle('and after that?');

            expect($turn)->toBe(2);
        });

        it('carries a note left on a deterministic question into the next turn', function (Filesystem $fs) {
            $captured = null;
            $this->provider->responder = function (array $messages) use (&$captured) {
                $captured = $messages;

                return new Response('a value object it is');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);

            // A scaffolding question answered with a note while no AI turn was running.
            $this->answers = ['n, it should be a value object'];
            $this->chooser->choose('Do you want me to create class App\Todo for you?', 'create-class', 'create classes');

            $assistant->handle('what next?');

            $json = (string) json_encode($captured);
            expect($json)->toContain('[Notes I left on the choices I just made]')
                ->and($json)->toContain('I declined \"Do you want me to create class App\\\\Todo for you?\" and said: it should be a value object')
                ->and(strpos($json, 'Notes I left'))->toBeLessThan(strpos($json, 'what next?'));
        });

        it('does not repeat a note the turn already answered', function (Filesystem $fs) {
            $captured = null;
            $turn = 0;
            $this->provider->responder = function (array $messages) use (&$captured, &$turn) {
                $captured = $messages;
                if (++$turn === 1) {
                    return new Response('', [new ToolCall('t1', 'offer_change', [
                        'path' => 'src/App/Todo.php',
                        'content' => "<?php\nnamespace App;\nclass Todo {}\n",
                        'intent' => 'add the class',
                    ])]);
                }

                return new Response('understood');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
            $this->answers = ['3, use a collection'];
            $assistant->handle('offer me something');

            // The decline steer already told the model, so the second turn must not
            // hand it the same note again.
            $assistant->handle('and now?');

            expect((string) json_encode($captured))->not()->toContain('[Notes I left on the choices I just made]');
        });

        it('captures the pair turn to the ai debug recording', function (Filesystem $fs) {
            allow($fs->mkdir(any()));
            $this->provider->responder = fn() => new Response('hello there');

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
            $assistant->handle('hi');

            $captures = array_filter(array_keys($this->written), fn(string $path) => str_ends_with($path, '.phpspec/ai/last-request.json'));
            expect($captures)->toHaveLength(1);
        });

        it('keeps each turn\'s situation, the latest after the earlier ones', function (Filesystem $fs) {
            $captured = null;
            $this->provider->responder = function (array $messages) use (&$captured) {
                $captured = $messages;
                return new Response('ok');
            };

            $red = new SuiteSummary('red', ['examples' => 1, 'passes' => 0, 'failures' => 1, 'errors' => 0, 'pending' => 0], [['subject' => 'App\\C', 'example' => 'adds', 'error' => 'boom']]);
            $green = new SuiteSummary('green', ['examples' => 1, 'passes' => 1, 'failures' => 0, 'errors' => 0, 'pending' => 0]);

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
            $assistant->handle('turn one', $red);
            $assistant->handle('turn two', $green);

            $situations = array_values(array_filter($captured, fn($message) => str_starts_with((string) $message->content, '[Current situation]')));
            expect($situations)->toHaveLength(2)
                ->and($situations[1]->content)->toContain('green');
        });

        it('injects no situation message when no summary is supplied', function (Filesystem $fs) {
            $captured = null;
            $this->provider->responder = function (array $messages) use (&$captured) {
                $captured = $messages;
                return new Response('ok');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
            $assistant->handle('just chatting');

            expect((string) json_encode($captured))->not()->toContain('[Current situation]');
        });

        it('asks the provider for the generous default token ceiling', function (Filesystem $fs) {
            $captured = null;
            $this->provider->responder = function (array $messages, array $options) use (&$captured) {
                $captured = $options;
                return new Response('ok');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);
            $assistant->handle('anything');

            expect($captured['maxTokens'])->toBe(16384);
        });

        it('stops asking about write tools after answering always, across turns', function (Filesystem $fs) {
            $turn = 0;
            $this->provider->responder = function () use (&$turn) {
                $turn++;
                if ($turn === 1) {
                    return new Response('', [new ToolCall('t1', 'describe', ['class_name' => 'App/First'])]);
                }
                if ($turn === 3) {
                    return new Response('', [new ToolCall('t2', 'describe', ['class_name' => 'App/Second'])]);
                }
                return new Response('done');
            };

            $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $this->aiDrives, $this->specRunner);
            // "always" on the first write; the artifact cap means one write per turn,
            // so the second spec comes on a second turn and must not ask again.
            $this->answers = ['2'];
            $assistant->handle('spec the first class');
            $assistant->handle('spec the second class');

            expect($this->reads)->toBe(1)
                ->and(($this->artifactWrites)())->toHaveLength(2);
        });
    });

    it('keeps one conversation that only grows: every request extends the last, with the same tools, across writes, offers, turns and a swap', function (Filesystem $fs) {
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->read(any()))->toReturn("<?php\nnamespace App;\nclass TodoList {}\n// " . str_repeat('padding ', 80) . "\n");

        $reads = array_map(fn(int $n) => new Response('', [new ToolCall("r$n", 'read_file', ['path' => "src/App/File$n.php"])]), range(1, 6));
        $script = [
            ...$reads,
            new Response('', [new ToolCall('w1', 'write_file', ['path' => 'src/App/TodoList.php', 'content' => "<?php\nnamespace App;\nclass TodoList {}\n"])]),
            new Response('Written; the example can now run.'),
            new Response('', [new ToolCall('o1', 'offer_change', ['path' => 'src/App/TodoList.php', 'content' => "<?php\nnamespace App;\nclass TodoList { public function tasks(): array { return []; } }\n", 'intent' => 'add tasks()'])]),
            new Response('', [new ToolCall('o2', 'offer_change', ['path' => 'src/App/TodoList.php', 'content' => "<?php\n// again", 'intent' => 'again'])]),
            new Response('Offered; over to you.'),
        ];
        $requests = [];
        $this->provider->responder = function (array $messages, array $options) use (&$requests, &$script) {
            $requests[] = ['messages' => $messages, 'tools' => $options['tools'] ?? []];

            return array_shift($script) ?? new Response('done');
        };
        $suite = new SuiteSummary('red', ['examples' => 1, 'passes' => 0, 'failures' => 1, 'errors' => 0, 'pending' => 0], [['subject' => 'App\\TodoList', 'example' => 'holds tasks', 'error' => 'Class App\\TodoList does not exist']]);
        $roles = new RoleState(PairRole::AiDrives);
        $assistant = new AiAssistant($this->provider, $this->config, $this->pairOutput, $fs, true, null, $this->chooser, $roles, $this->specRunner);
        $this->answers = ['1', '1'];

        $assistant->handle('make the list real', $suite);
        $roles->swap();
        $assistant->handle('what now?', $suite);

        expect(count($requests))->toBeGreaterThan(10);
        foreach (array_slice($requests, 1, null, true) as $index => $request) {
            $previous = $requests[$index - 1];
            expect(array_slice($request['messages'], 0, count($previous['messages'])))->toBeLike($previous['messages'])
                ->and($request['tools'])->toBe($requests[0]['tools']);
        }
    });

    it('leaves a long conversation whole when the provider keeps it within budget on its server', function (Filesystem $fs, ProviderCatalogueInterface $catalogue) {
        allow($fs->exists(any()))->toReturn(false);
        allow($fs->isDir(any()))->toReturn(false);
        allow($catalogue->settings('anthropic'))->toReturn(['api_key', 'replay_thinking', 'compact_at']);
        $requests = [];
        $this->provider->responder = function (array $messages) use (&$requests) {
            $requests[] = $messages;

            return new Response('noted');
        };
        $config = new Configuration(['ai' => ['provider' => 'anthropic', 'api_key' => 'k']], '/app', providers: $catalogue);
        $assistant = new AiAssistant($this->provider, $config, $this->pairOutput, $fs, true, null, $this->chooser, null, $this->specRunner);

        for ($turn = 1; $turn <= 25; $turn++) {
            $assistant->handle("turn $turn");
        }

        expect(count(end($requests)))->toBeGreaterThan(40);
        foreach (array_slice($requests, 1, null, true) as $index => $messages) {
            expect(array_slice($messages, 0, count($requests[$index - 1])))->toBeLike($requests[$index - 1]);
        }
    });
});
