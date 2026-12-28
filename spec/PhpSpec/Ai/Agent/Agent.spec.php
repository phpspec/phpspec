<?php

use PhpSpec\Ai\Agent\Agent;
use PhpSpec\Ai\Agent\CommandProfile;
use PhpSpec\Ai\Agent\Grounding;
use PhpSpec\Ai\Agent\Phase;
use PhpSpec\Ai\Agent\Transcript;
use PhpSpec\Ai\Contracts\ProviderCatalogueInterface;
use PhpSpec\Ai\Response;
use PhpSpec\Ai\Role;
use PhpSpec\Ai\ToolCall;
use PhpSpec\Configuration;
use PhpSpec\Console\Command\Run\SuiteSummary;
use PhpSpec\Filesystem;
use PhpSpec\Source\ComposerAutoload;

require_once __DIR__ . '/../ReplayProvider.php';

// A provider whose chat always fails, the way a live one does on a bad key.
class AgentSpecThrowingProvider implements PhpSpec\Ai\Contracts\ProviderInterface
{
    public function chat(array $messages, array $options = []): Response
    {
        throw new RuntimeException('Google API error (400): API key not valid.');
    }
}

// A scripted live-session seam: records what the loop executes, optionally ends
// the turn with a hand-back line, exactly the contract pair's executor fulfils.
class AgentSpecScriptedExecutor implements PhpSpec\Ai\Contracts\ToolExecutor
{
    /** @var list<string> */
    public array $executed = [];

    public ?string $handBackAfter = null;

    public ?string $correction = null;

    public ?array $suggestion = null;

    public function beginTurn(): void
    {
    }

    public function advertised(): array
    {
        return [];
    }

    public function execute(PhpSpec\Ai\ToolCall $call): mixed
    {
        $this->executed[] = $call->name;

        return 'ok:' . $call->name;
    }

    public function observations(): array
    {
        return [];
    }

    public function turnComplete(Response $response): ?string
    {
        return $this->handBackAfter;
    }

    public function correction(Response $response): ?string
    {
        $correction = $this->correction;
        $this->correction = null;

        return $correction;
    }

    public function lastSuggestion(): ?array
    {
        return $this->suggestion;
    }
}

// The one verb every AI command calls: ground, resolve the step, act
// deterministically when the step fully determines the artifact, otherwise ask
// the model on the declared answer channel (with one corrective re-ask), and
// capture the whole exchange either way.
describe(Agent::class, function () {

    beforeEach(function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturn(false);
        allow($fs->mkdir(any()))->ignoreOthers();
        $this->written = [];
        $written = &$this->written;
        allow($fs->write(cetera()))->toReturnUsing(function (string $path, string $content) use (&$written) {
            $written[$path] = $content;
        });
    });

    this('config', fn() => new Configuration());

    it('consults the model for a named new feature and keeps the derived path over its content', function (Filesystem $fs) {
        $replay = new ReplayProvider([
            new Response('', [new ToolCall('1', 'write_feature', ['content' => "Feature: Adding tasks\n  Scenario: Adds a task\n    Given an empty list\n    When I add \"milk\"\n    Then the list holds it"])]),
        ]);
        $agent = new Agent($this->config, $fs, $replay);

        $outcome = $agent->chat('generate', 'a simple scenario in features/user_adds_tasks.feature');

        expect($replay->requests)->toHaveLength(1)
            ->and($outcome->step->phase)->toBe(Phase::WriteFeature)
            ->and($outcome->proposals[0]->path)->toBe('features/user_adds_tasks.feature')
            ->and($outcome->proposals[0]->new)->toContain('When I add "milk"');
    });

    it('shows the model the steps that serve a named feature, whatever their file is called', function (Filesystem $fs) {
        $cwd = getcwd();
        $files = [
            "$cwd/features/clearing.feature" => "Feature: Clearing\n  Scenario: Clears\n    When I clear completed tasks\n",
            "$cwd/features/steps/lists.steps.php" => "<?php\nwhen('I clear completed tasks', fn() => \$this->todoList->getTasks());\n",
        ];
        allow($fs->exists(any()))->toReturnUsing(fn(string $p): bool => isset($files[$p]) || in_array($p, ["$cwd/features", "$cwd/features/steps"], true));
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p): bool => in_array($p, ["$cwd/features", "$cwd/features/steps"], true));
        allow($fs->scandir(any()))->toReturnUsing(fn(string $p): array => match ($p) {
            "$cwd/features" => ['clearing.feature', 'steps'],
            "$cwd/features/steps" => ['lists.steps.php'],
            default => [],
        });
        allow($fs->read(any()))->toReturnUsing(fn(string $p): string => $files[$p] ?? '');
        $replay = new ReplayProvider([new Response('', [new ToolCall('1', 'propose_edit', ['path' => 'features/steps/lists.steps.php', 'content' => "<?php\nwhen('I clear completed tasks', function () {});\n"])])]);

        (new Agent($this->config, $fs, $replay))->chat('generate', 'the body of the steps for features/clearing.feature');

        $context = $replay->requests[0]['messages'][1]->content;
        expect($context)->toContain('features/steps/lists.steps.php')
            ->and($context)->toContain('getTasks');
    });

    it('asks the model on the tool channel and lands its call as a proposal', function (Filesystem $fs) {
        $replay = new ReplayProvider([
            new Response('', [new ToolCall('1', 'propose_edit', ['path' => 'spec/App/Whatever.spec.php', 'content' => "<?php\ndescribe('Coupon', fn() => null);"])]),
        ]);
        $agent = new Agent($this->config, $fs, $replay);

        $outcome = $agent->chat('generate', 'a spec for a Coupon that reduces a total');

        expect($outcome->proposals[0]->path)->toBe('spec/Coupon.spec.php')
            ->and($replay->requests)->toHaveLength(1)
            ->and($replay->requests[0]['messages'][1]->content)->toContain('a spec for a Coupon')
            ->and($replay->requests[0]['options'])->not()->toHaveKey('temperature')
            ->and($replay->requests[0]['options']['tools'])->toHaveLength(3);
    });

    it('places a new class named bare under the project\'s one namespace, as describe would', function (Filesystem $fs) {
        $proposing = fn(): ReplayProvider => new ReplayProvider([new Response('', [new ToolCall('1', 'propose_edit', ['path' => 'spec/Coupon.spec.php', 'content' => "<?php\ndescribe(Brew\\Coupon::class, fn() => null);"])])]);

        $one = (new Agent(new Configuration(['autoload' => ['Brew\\' => 'src/Brew']]), $fs, $proposing()))->chat('generate', 'a spec for a Coupon');
        $named = (new Agent(new Configuration(['autoload' => ['Brew\\' => 'src/Brew', 'Acme\\' => 'lib'], 'default_namespace' => 'Acme']), $fs, $proposing()))->chat('generate', 'a spec for a Coupon');
        $several = (new Agent(new Configuration(['autoload' => ['Brew\\' => 'src/Brew', 'Acme\\' => 'lib']]), $fs, $proposing()))->chat('generate', 'a spec for a Coupon');

        expect($one->proposals[0]->path)->toBe('spec/Brew/Coupon.spec.php')
            ->and($named->proposals[0]->path)->toBe('spec/Acme/Coupon.spec.php')
            ->and($several->proposals[0]->path)->toBe('spec/Coupon.spec.php');
    });

    it('names a bare class the source holds by where it lies, as the layout maps it', function (Filesystem $fs) {
        $src = getcwd() . '/src';
        allow($fs->exists(any()))->toReturnUsing(fn(string $p): bool => $p === $src);
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p): bool => $p === $src);
        allow($fs->scandir(any()))->toReturnUsing(fn(string $p): array => $p === $src ? ['Coupon.php'] : []);
        $replay = new ReplayProvider([new Response('', [new ToolCall('1', 'propose_edit', ['path' => 'spec/Coupon.spec.php', 'content' => "<?php\ndescribe(Roastery\\Coupon::class, fn() => null);"])])]);
        $config = new Configuration(['src_path' => 'src'], '.', new ComposerAutoload(['Roastery\\' => ['src/'], 'Tools\\' => ['tools/']]));

        $outcome = (new Agent($config, $fs, $replay))->chat('generate', 'a spec for a Coupon');

        expect($outcome->proposals[0]->path)->toBe('spec/Roastery/Coupon.spec.php');
    });

    it('names a bare class found in any directory the project\'s classes are in', function (Filesystem $fs) {
        $lib = getcwd() . '/lib/Acme';
        allow($fs->exists(any()))->toReturnUsing(fn(string $p): bool => in_array($p, [getcwd() . '/lib', $lib], true));
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p): bool => in_array($p, [getcwd() . '/lib', $lib], true));
        allow($fs->scandir(any()))->toReturnUsing(fn(string $p): array => match ($p) {
            getcwd() . '/lib' => ['Acme'],
            $lib => ['Coupon.php'],
            default => [],
        });
        $replay = new ReplayProvider([new Response('', [new ToolCall('1', 'propose_edit', ['path' => 'spec/Coupon.spec.php', 'content' => "<?php\ndescribe(Acme\\Coupon::class, fn() => null);"])])]);
        $config = new Configuration(['autoload' => ['Brew\\' => 'src/Brew', 'Acme\\' => 'lib/Acme']]);

        $outcome = (new Agent($config, $fs, $replay))->chat('generate', 'a spec for a Coupon');

        expect($outcome->proposals[0]->path)->toBe('spec/Acme/Coupon.spec.php');
    });

    it('asks for a tool answer in the prompt, never by forcing the tool choice, which current models refuse', function (Filesystem $fs) {
        $generating = new ReplayProvider([
            new Response('', [new ToolCall('1', 'propose_edit', ['path' => 'spec/Coupon.spec.php', 'content' => "<?php\ndescribe('Coupon', fn() => null);"])]),
        ]);
        $advising = new ReplayProvider([
            new Response('', [new ToolCall('1', 'suggest_next', ['type' => 'spec', 'target' => 'App\\Coupon', 'reason' => 'ok'])]),
        ]);

        (new Agent($this->config, $fs, $generating))->chat('generate', 'a spec for a Coupon');
        (new Agent($this->config, $fs, $advising))->chat('next', '');

        foreach ([$generating, $advising] as $replay) {
            expect($replay->requests[0]['options'])->not()->toHaveKey('toolChoice')
                ->and($replay->requests[0]['messages'][0]->content)->toContain('only a tool call carries your answer');
        }
    });

    it('lets the user config max_tokens beat the manifest and the default', function (Filesystem $fs) {
        $replay = new ReplayProvider([
            new Response('', [new ToolCall('1', 'propose_edit', ['path' => 'spec/Coupon.spec.php', 'content' => "<?php\ndescribe('Coupon', fn() => null);"])]),
        ]);
        $agent = new Agent(new Configuration(['ai' => ['provider' => 'google', 'api_key' => 'k', 'max_tokens' => 9999]]), $fs, $replay);

        $agent->chat('generate', 'a spec for a Coupon');

        expect($replay->requests[0]['options']['maxTokens'])->toBe(9999);
    });

    it('passes the configured reasoning effort through to the provider', function (Filesystem $fs) {
        $replay = new ReplayProvider([
            new Response('', [new ToolCall('1', 'propose_edit', ['path' => 'spec/Coupon.spec.php', 'content' => "<?php\ndescribe('Coupon', fn() => null);"])]),
        ]);
        $agent = new Agent(new Configuration(['ai' => ['provider' => 'google', 'api_key' => 'k', 'effort' => 'high']]), $fs, $replay);

        $agent->chat('generate', 'a spec for a Coupon');

        expect($replay->requests[0]['options']['effort'])->toBe('high');
    });

    it('falls back from the manifest max_tokens to it before any code default', function (Filesystem $fs) {
        $replay = new ReplayProvider([
            new Response('', [new ToolCall('1', 'propose_edit', ['path' => 'spec/Coupon.spec.php', 'content' => "<?php\ndescribe('Coupon', fn() => null);"])]),
        ]);
        $agent = new Agent($this->config, $fs, $replay);

        $agent->chat('generate', 'a spec for a Coupon');

        expect($replay->requests[0]['options']['maxTokens'])->toBe(16384);   // the shipped generate manifest
    });

    it('sends no toolChoice for a prose command, resolved from a project prompt', function (Filesystem $fs) {
        $override = getcwd() . '/.phpspec/prompts/commands/advice.txt';
        allow($fs->exists(any()))->toReturnUsing(fn(string $p): bool => $p === $override);
        allow($fs->read(any()))->toReturnUsing(fn(string $p): string => $p === $override ? 'TALK to the human.' : '');
        $replay = new ReplayProvider([new Response('some advice')]);
        $agent = new Agent($this->config, $fs, $replay);

        $agent->chat('advice', 'what next?');

        expect($replay->requests[0]['options'])->not()->toHaveKey('toolChoice')
            ->and($replay->requests[0]['messages'][0]->content)->toContain('TALK to the human.');
    });

    it('folds a project override over the shipped manifest per key', function (Filesystem $fs) {
        $override = getcwd() . '/.phpspec/prompts/commands/generate.txt';
        allow($fs->exists(any()))->toReturnUsing(fn(string $p): bool => $p === $override);
        allow($fs->read(any()))->toReturnUsing(fn(string $p): string => $p === $override ? "---\ntemperature: 0.9\n---\nOUR house rules." : '');
        $replay = new ReplayProvider([
            new Response('', [new ToolCall('1', 'propose_edit', ['path' => 'spec/Coupon.spec.php', 'content' => "<?php\ndescribe('Coupon', fn() => null);"])]),
        ]);
        $agent = new Agent($this->config, $fs, $replay);

        $agent->chat('generate', 'a spec for a Coupon');

        expect($replay->requests[0]['options']['temperature'])->toBe(0.9);        // the project's key
        expect($replay->requests[0]['options']['tools'])->toHaveLength(3);        // the shipped tools survive
        expect($replay->requests[0]['messages'][0]->content)->toContain('OUR house rules.');
    });

    it('reports an unknown command as prose instead of crashing', function (Filesystem $fs) {
        $agent = new Agent($this->config, $fs, new ReplayProvider());

        $outcome = $agent->chat('nonsense', 'anything');

        expect($outcome->proposals)->toBe([])
            ->and($outcome->prose)->toContain('Unknown AI command "nonsense"');
    });

    it('surfaces a provider failure as prose instead of crashing the command', function (Filesystem $fs) {
        $agent = new Agent($this->config, $fs, new AgentSpecThrowingProvider());

        $outcome = $agent->chat('generate', 'a spec for a Coupon');

        expect($outcome->proposals)->toBe([])
            ->and($outcome->prose)->toContain('API key not valid');
    });

    it('says the model did not answer, in the provider\'s words, when asking it fails', function (Filesystem $fs) {
        $agent = new Agent($this->config, $fs, new AgentSpecThrowingProvider());

        $outcome = $agent->chat('generate', 'a spec for a Coupon');

        expect($outcome->failure)->toBe('The model did not answer: Google API error (400): API key not valid.');
    });

    it('says the model did not answer when asking it fails in a live session', function (Filesystem $fs) {
        $agent = new Agent($this->config, $fs, new AgentSpecThrowingProvider(), transcript: new Transcript(), executor: new AgentSpecScriptedExecutor());

        $outcome = $agent->chat('generate', 'a spec for a Coupon');

        expect($outcome->failure)->toBe('The model did not answer: Google API error (400): API key not valid.');
    });

    it('says why the provider could not be built, the model never having been asked', function (Filesystem $fs, ProviderCatalogueInterface $providers) {
        allow($providers->settings('google'))->toReturn(['api_key']);
        allow($providers->create('google', ['api_key' => 'k', 'timeot' => 5]))->toThrow(new InvalidArgumentException('Provider "google" has no setting "timeot". It takes: api_key.'));
        $agent = new Agent(new Configuration(['ai' => ['provider' => 'google', 'api_key' => 'k', 'timeot' => 5]], providers: $providers), $fs);

        $outcome = $agent->chat('generate', 'a spec for a Coupon');

        expect($outcome->proposals)->toBe([])
            ->and($outcome->failure)->toBe('Provider "google" has no setting "timeot". It takes: api_key.');
    });

    it('stands in with the feature skeleton when the provider fails on a write-feature ask', function (Filesystem $fs) {
        $agent = new Agent($this->config, $fs, new AgentSpecThrowingProvider());

        $outcome = $agent->chat('generate', 'a feature for completing_a_task.feature');

        expect($outcome->proposals[0]->path)->toBe('features/completing_a_task.feature')
            ->and($outcome->proposals[0]->new)->toContain('Feature:')
            ->and($outcome->prose)->toContain('API key not valid');   // the failure stays visible beside the stand-in
    });

    it('re-asks once when a tool_call command is answered in prose', function (Filesystem $fs) {
        $replay = new ReplayProvider([
            new Response('here is some chatty prose instead'),
            new Response('', [new ToolCall('1', 'propose_edit', ['path' => 'spec/Coupon.spec.php', 'content' => "<?php\ndescribe('Coupon', fn() => null);"])]),
        ]);
        $agent = new Agent($this->config, $fs, $replay);

        $outcome = $agent->chat('generate', 'a spec for a Coupon');

        expect($replay->requests)->toHaveLength(2)
            ->and(end($replay->requests[1]['messages'])->content)->toContain('only a tool call carries your answer')
            ->and($outcome->proposals[0]->path)->toBe('spec/Coupon.spec.php');
    });

    it('fails cleanly when the model never answers on the tool channel', function (Filesystem $fs) {
        $replay = new ReplayProvider([new Response('prose'), new Response('more prose')]);
        $agent = new Agent($this->config, $fs, $replay);

        $outcome = $agent->chat('generate', 'a spec for a Coupon');

        expect($outcome->proposals)->toBe([])
            ->and($outcome->prose)->not()->toBe('')
            ->and($replay->requests)->toHaveLength(2);
    });

    it('surfaces a tool rejection as the outcome prose', function (Filesystem $fs) {
        $replay = new ReplayProvider([
            new Response('', [new ToolCall('1', 'propose_edit', ['path' => 'spec/Calc.spec.php', 'content' => "<?php\ndescribe('Calc', function () { it('adds', function () { \$this->add(2)->shouldReturn(2); }); });"])]),
        ]);
        $agent = new Agent($this->config, $fs, $replay);

        $outcome = $agent->chat('generate', 'a spec for a Calc');

        expect($outcome->proposals)->toBe([])
            ->and($outcome->prose)->toContain('ObjectBehavior');
    });

    it('surfaces a deterministic refusal as the outcome prose', function (Filesystem $fs) {
        $agent = new Agent($this->config, $fs, new ReplayProvider());

        $outcome = $agent->chat('generate', 'the steps for features/missing.feature');

        expect($outcome->proposals)->toBe([])
            ->and($outcome->prose)->toContain('features/missing.feature');
    });

    it('feeds the model the project tree and the files the instruction names', function (Filesystem $fs) {
        allow($fs->exists(any()))->toReturnUsing(fn(string $p): bool => str_ends_with($p, '/src') || str_ends_with($p, 'src/Calc.php'));
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p): bool => str_ends_with($p, '/src'));
        allow($fs->scandir(any()))->toReturn(['Calc.php']);
        allow($fs->read(any()))->toReturnUsing(fn(string $p): string => str_ends_with($p, 'Calc.php') ? '<?php class Calc {}' : '');
        $replay = new ReplayProvider([
            new Response('', [new ToolCall('1', 'propose_edit', ['path' => 'src/Calc.php', 'content' => '<?php // updated'])]),
        ]);
        $agent = new Agent($this->config, $fs, $replay);

        $agent->chat('generate', 'change Calc to do something');

        $context = $replay->requests[0]['messages'][1]->content;
        expect($context)->toContain('Calc.php');            // the tree
        expect($context)->toContain('class Calc');          // the named file's contents
        expect($context)->toContain('change Calc to do something');
    });

    it('captures every exchange to the debug recording', function (Filesystem $fs) {
        $replay = new ReplayProvider([
            new Response('', [new ToolCall('1', 'propose_edit', ['path' => 'spec/Coupon.spec.php', 'content' => "<?php\ndescribe('Coupon', fn() => null);"])]),
        ]);
        $agent = new Agent($this->config, $fs, $replay);

        $agent->chat('generate', 'a spec for a Coupon');

        $captures = array_filter(array_keys($this->written), fn(string $path) => str_ends_with($path, '.phpspec/ai/last-request.json'));

        expect($captures)->toHaveLength(1);
    });

    context('conversation: a persistent transcript and a live executor', function () {

        it('keeps one system message across two chats on the same transcript', function (Filesystem $fs) {
            $replay = new ReplayProvider([new Response('first answer'), new Response('second answer')]);
            $agent = new Agent($this->config, $fs, $replay, transcript: new Transcript(), executor: new AgentSpecScriptedExecutor());

            $agent->chat('navigator', 'hello');
            $agent->chat('navigator', 'and again');

            $first = $replay->requests[0]['messages'];
            $second = $replay->requests[1]['messages'];

            expect(count(array_filter($second, fn($message) => $message->role === Role::System)))->toBe(1)
                ->and($second[0]->content)->toBe($first[0]->content)
                ->and(end($second)->content)->toContain('and again')
                ->and(count($second))->toBe(count($first) + 2);
        });

        it('executes tool calls through the executor and feeds results back until prose', function (Filesystem $fs) {
            $replay = new ReplayProvider([
                new Response('', [new ToolCall('t1', 'run_specs', ['path' => ''])]),
                new Response('all green'),
            ]);
            $executor = new AgentSpecScriptedExecutor();
            $agent = new Agent($this->config, $fs, $replay, transcript: new Transcript(), executor: $executor);

            $outcome = $agent->chat('navigator', 'run the suite');

            expect($executor->executed)->toBe(['run_specs'])
                ->and($replay->requests)->toHaveLength(2);
            $toolResults = array_values(array_filter($replay->requests[1]['messages'], fn($message) => $message->role === Role::Tool));
            expect($toolResults[0]->content)->toBe('ok:run_specs')
                ->and($toolResults[0]->toolCallId)->toBe('t1')
                ->and($outcome->prose)->toBe('all green');
        });

        it('ends the turn with the executor\'s hand-back line', function (Filesystem $fs) {
            $replay = new ReplayProvider([
                new Response('', [new ToolCall('t1', 'run_specs', ['path' => ''])]),
                new Response('never reached'),
            ]);
            $executor = new AgentSpecScriptedExecutor();
            $executor->handBackAfter = 'That is my one change for this turn.';
            $agent = new Agent($this->config, $fs, $replay, transcript: new Transcript(), executor: $executor);

            $outcome = $agent->chat('navigator', 'do the thing');

            expect($replay->requests)->toHaveLength(1)
                ->and($outcome->prose)->toBe('That is my one change for this turn.');
        });

        it('re-asks the round the session says was misdelivered', function (Filesystem $fs) {
            $replay = new ReplayProvider([
                new Response('Shall I offer the updated spec?'),
                new Response('here is the change'),
            ]);
            $executor = new AgentSpecScriptedExecutor();
            $executor->correction = 'Make the offer now with offer_change.';
            $agent = new Agent($this->config, $fs, $replay, transcript: new Transcript(), executor: $executor);

            $outcome = $agent->chat('navigator', 'what next?');

            expect($replay->requests)->toHaveLength(2)
                ->and((string) json_encode($replay->requests[1]['messages']))->toContain('Make the offer now with offer_change.')
                ->and($outcome->prose)->toBe('here is the change');
        });

        it('ends a prose turn the session has nothing to correct', function (Filesystem $fs) {
            $replay = new ReplayProvider([new Response('what should the argument be?'), new Response('never reached')]);
            $agent = new Agent($this->config, $fs, $replay, transcript: new Transcript(), executor: new AgentSpecScriptedExecutor());

            $outcome = $agent->chat('navigator', 'what next?');

            expect($replay->requests)->toHaveLength(1)
                ->and($outcome->prose)->toBe('what should the argument be?');
        });

        it('says the new command\'s system prompt after the input when the command changes, leaving the first in place', function (Filesystem $fs) {
            $replay = new ReplayProvider([new Response('as navigator'), new Response('as driver')]);
            $agent = new Agent($this->config, $fs, $replay, transcript: new Transcript(), executor: new AgentSpecScriptedExecutor());

            $agent->chat('navigator', 'hello');
            $agent->chat('driver', 'you drive now');

            $first = $replay->requests[0]['messages'];
            $second = $replay->requests[1]['messages'];

            expect(array_slice($second, 0, count($first)))->toBeLike($first)
                ->and($second[0]->content)->toContain('NAVIGATOR')
                ->and(end($second)->role)->toBe(Role::System)
                ->and(end($second)->content)->toContain('DRIVER')
                ->and(prev($second)->content)->toContain('you drive now');
        });

        it('grounds the suite state once: the situation message carries it, the context block does not', function (Filesystem $fs) {
            $replay = new ReplayProvider([new Response('understood')]);
            $agent = new Agent($this->config, $fs, $replay, transcript: new Transcript(), executor: new AgentSpecScriptedExecutor());
            $suite = new SuiteSummary(
                'red',
                ['examples' => 3, 'passes' => 2, 'failures' => 1, 'errors' => 0, 'pending' => 0],
                [],
                [],
                ['features' => 1, 'scenarios' => 1, 'steps' => 3, 'stepFailures' => 1, 'undefined' => 0],
                [['path' => 'features/adding.feature', 'status' => 'red', 'undefined' => 0]],
            );

            $agent->chat('navigator', 'what now?', new Grounding(suite: $suite));

            $messages = $replay->requests[0]['messages'];
            $situations = array_values(array_filter($messages, fn($message) => is_string($message->content) && str_starts_with($message->content, '[Current situation]')));
            expect($situations)->toHaveLength(1)
                ->and($situations[0]->content)->toContain('FEATURES: 1 features')
                ->and(end($messages)->content)->not()->toContain('# Suite state');
        });

        it('never executes a tool call without an executor: the call stays a proposal', function (Filesystem $fs) {
            $replay = new ReplayProvider([
                new Response('', [new ToolCall('1', 'propose_edit', ['path' => 'src/App/A.php', 'content' => '<?php class A {}'])]),
                new Response('never reached'),
            ]);
            $agent = new Agent($this->config, $fs, $replay);

            $outcome = $agent->chat('generate', 'update src/App/A.php please');

            expect($replay->requests)->toHaveLength(1)
                ->and($outcome->proposals)->toHaveLength(1);
            $captures = array_filter(array_keys($this->written), fn(string $path) => str_ends_with($path, '.phpspec/ai/last-request.json'));
            expect(array_keys($this->written))->toBe(array_values($captures));
        });

    });

});
