<?php

use PhpSpec\Ai\Contracts\ProviderCatalogueInterface;
use PhpSpec\Ai\Response;
use PhpSpec\Ai\ToolCall;
use PhpSpec\Configuration;
use PhpSpec\Console\Command\Generate;
use PhpSpec\Console\Prompt;
use PhpSpec\Filesystem;
use Symfony\Component\Console\Tester\CommandTester;

require_once __DIR__ . '/../../Ai/ReplayProvider.php';

describe(Generate::class, function () {

    beforeEach(function (Filesystem $fs) {
        allow($fs->exists(any()))->toReturn(false);
        allow($fs->isFile(any()))->toReturn(false);
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->scandir(any()))->toReturn([]);
        allow($fs->read(any()))->toReturn('');
        allow($fs->mkdir(any()));
    });

    $withAi = fn(): Configuration => new Configuration(['ai' => ['provider' => 'openai', 'api_key' => 'test-key']]);

    it('errors without AI configuration', function (Filesystem $fs) {
        $cmd = new Generate(new Configuration());
        $tester = new CommandTester($cmd);

        $tester->execute(['instruction' => ['a', 'Calc']], ['interactive' => false]);

        expect($tester->getDisplay())->toContain('AI configuration required. Create phpspec.yml with an "ai" section')
            ->and($tester->getStatusCode())->toBe(1);
    });

    it('refuses in JSON under the agent format, naming the file to configure', function () {
        $tester = new CommandTester(new Generate(new Configuration()));

        $tester->execute(['instruction' => ['a', 'Calc'], '--format' => 'agent'], ['interactive' => false]);

        $document = json_decode(trim($tester->getDisplay()), true, flags: JSON_THROW_ON_ERROR);
        expect($document['action'])->toBe('generate')
            ->and($document['error'])->toBe('AI configuration required. Create phpspec.yml with an "ai" section.')
            ->and($document['remedy'])->toContain('api_key: YOUR_API_KEY')
            ->and($tester->getStatusCode())->toBe(1);
    });

    $proposing = fn(): ReplayProvider => new ReplayProvider([
        new Response('', [new ToolCall('1', 'propose_edit', ['path' => 'src/App/Calc.php', 'content' => "<?php\nclass Calc {}"])]),
    ]);

    // The offer book keeps itself on disk; a write to .phpspec is bookkeeping,
    // not a change to the project.
    $projectWrites = fn(array $written): array => array_filter(
        $written,
        fn(string $path): bool => !str_contains($path, '/.phpspec/'),
        ARRAY_FILTER_USE_KEY,
    );

    it('shows a NEW FILE diff and offers the change rather than writing it', function (Filesystem $fs) use ($withAi, $proposing, $projectWrites) {
        $written = [];
        allow($fs->write(cetera()))->toReturnUsing(function (string $p, string $c) use (&$written) {
            $written[$p] = $c;
        });

        $cmd = new Generate($withAi(), $fs, $proposing());
        $tester = new CommandTester($cmd);

        // Nobody to ask is not the same as a yes.
        $tester->execute(['instruction' => ['a', 'Calc', 'class']], ['interactive' => false]);

        $out = $tester->getDisplay();
        expect($out)->toContain('[NEW FILE]')
            ->and($out)->toContain('src/App/Calc.php')
            ->and($out)->toContain('phpspec accept o_')
            ->and($projectWrites($written))->toBe([]);
    });

    it('writes the change when told yes', function (Filesystem $fs) use ($withAi, $proposing, $projectWrites) {
        $written = [];
        allow($fs->write(cetera()))->toReturnUsing(function (string $p, string $c) use (&$written) {
            $written[$p] = $c;
        });
        $tester = new CommandTester(new Generate($withAi(), $fs, $proposing()));
        $tester->setInputs(['yes']);

        $tester->execute(['instruction' => ['a', 'Calc', 'class']]);

        expect($tester->getDisplay())->toContain('Created src/App/Calc.php')
            ->and(array_keys($projectWrites($written)))->toBe([getcwd() . '/src/App/Calc.php']);
    });

    it('offers the change rather than writing it when nobody answers', function (Filesystem $fs, Prompt $prompt) use ($withAi, $proposing, $projectWrites) {
        $written = [];
        allow($fs->write(cetera()))->toReturnUsing(function (string $p, string $c) use (&$written) {
            $written[$p] = $c;
        });
        allow($prompt->ask(any()))->toReturn(null);
        $tester = new CommandTester(new Generate($withAi(), $fs, $proposing(), $prompt));

        $tester->execute(['instruction' => ['a', 'Calc', 'class']]);

        expect($tester->getDisplay())->toContain('phpspec accept o_')
            ->and($projectWrites($written))->toBe([]);
    });

    it('gives an agent an id for each proposal, unapplied', function (Filesystem $fs) use ($withAi, $proposing, $projectWrites) {
        $written = [];
        allow($fs->write(cetera()))->toReturnUsing(function (string $p, string $c) use (&$written) {
            $written[$p] = $c;
        });

        $cmd = new Generate($withAi(), $fs, $proposing());
        $tester = new CommandTester($cmd);

        $tester->execute(['instruction' => ['a', 'Calc', 'class'], '--format' => 'agent'], ['interactive' => false]);

        $document = json_decode(trim($tester->getDisplay()), true, flags: JSON_THROW_ON_ERROR);
        expect($document['proposals'][0]['path'])->toBe('src/App/Calc.php')
            ->and($document['proposals'][0]['applied'])->toBeFalse()
            ->and($document['proposals'][0]['id'])->toStartWith('o_')
            ->and($projectWrites($written))->toBe([]);
    });

    it('puts the proposal on the table, so accept can take exactly what was read', function (Filesystem $fs) use ($withAi, $proposing) {
        $stored = [];
        allow($fs->write(cetera()))->toReturnUsing(function (string $p, string $c) use (&$stored) {
            $stored[$p] = $c;
        });

        $cmd = new Generate($withAi(), $fs, $proposing());
        $tester = new CommandTester($cmd);

        $tester->execute(['instruction' => ['a', 'Calc', 'class'], '--format' => 'agent'], ['interactive' => false]);

        $book = json_decode($stored[getcwd() . '/.phpspec/offers.json'] ?? '{}', true);
        expect($book['offers'][0]['target'])->toBe('src/App/Calc.php')
            ->and($book['offers'][0]['data']['content'])->toContain('class Calc');
    });

    it('refuses when the model does not answer, on the channel its reader reads', function (Filesystem $fs) use ($withAi) {
        allow($fs->write(cetera()));
        $pretty = new CommandTester(new Generate($withAi(), $fs, new ReplayProvider([new RuntimeException('Google API error (500): boom')])));
        $agent = new CommandTester(new Generate($withAi(), $fs, new ReplayProvider([new RuntimeException('Google API error (500): boom')])));

        $pretty->execute(['instruction' => ['a', 'Calc', 'class']], ['interactive' => false]);
        $agent->execute(['instruction' => ['a', 'Calc', 'class'], '--format' => 'agent'], ['interactive' => false]);

        expect($pretty->getStatusCode())->toBe(1)
            ->and($pretty->getDisplay())->toContain('The model did not answer: Google API error (500): boom')
            ->and($agent->getStatusCode())->toBe(1)
            ->and(json_decode(trim($agent->getDisplay()), true))->toBe(['v' => 2, 'action' => 'generate', 'error' => 'The model did not answer: Google API error (500): boom']);
    });

    it('refuses with why the provider could not be built, the model never having been asked', function (Filesystem $fs, ProviderCatalogueInterface $providers) {
        allow($fs->write(cetera()));
        allow($providers->settings('google'))->toReturn(['api_key']);
        allow($providers->create('google', ['api_key' => 'k', 'timeot' => 5]))->toThrow(new InvalidArgumentException('Provider "google" has no setting "timeot". It takes: api_key.'));
        $misconfigured = fn(): Configuration => new Configuration(['ai' => ['provider' => 'google', 'api_key' => 'k', 'timeot' => 5]], providers: $providers);
        $pretty = new CommandTester(new Generate($misconfigured(), $fs));
        $agent = new CommandTester(new Generate($misconfigured(), $fs));

        $pretty->execute(['instruction' => ['a', 'Calc', 'class']], ['interactive' => false]);
        $agent->execute(['instruction' => ['a', 'Calc', 'class'], '--format' => 'agent'], ['interactive' => false]);

        expect($pretty->getStatusCode())->toBe(1)
            ->and($pretty->getDisplay())->toContain('Provider "google" has no setting "timeot". It takes: api_key.')
            ->and($pretty->getDisplay())->not()->toContain('The model did not answer')
            ->and($agent->getStatusCode())->toBe(1)
            ->and(json_decode(trim($agent->getDisplay()), true))->toBe(['v' => 2, 'action' => 'generate', 'error' => 'Provider "google" has no setting "timeot". It takes: api_key.']);
    });

    it('reports when nothing could be generated', function (Filesystem $fs) use ($withAi) {
        allow($fs->write(cetera()));
        $cmd = new Generate($withAi(), $fs, new ReplayProvider());
        $tester = new CommandTester($cmd);

        $tester->execute(['instruction' => ['x']], ['interactive' => false]);

        expect($tester->getDisplay())->toContain('no usable answer');
    });

});
