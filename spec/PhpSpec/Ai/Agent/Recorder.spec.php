<?php

use PhpSpec\Ai\Agent\Phase;
use PhpSpec\Ai\Agent\Proposal;
use PhpSpec\Ai\Agent\Recorder;
use PhpSpec\Ai\Agent\Request;
use PhpSpec\Ai\Agent\Step;
use PhpSpec\Ai\Response;
use PhpSpec\Ai\ToolCall;
use PhpSpec\Filesystem;

// The debug log IS an eval recording: every exchange lands in
// .phpspec/ai/last-request.json in the eval-recording schema, so promoting a
// misbehaviour to a permanent regression fixture is one copy. Credentials are
// never written.
describe(Recorder::class, function () {

    beforeEach(function (Filesystem $fs) {
        $this->written = [];
        $written = &$this->written;
        allow($fs->exists(any()))->toReturnUsing(function (string $path) use (&$written): bool {
            return isset($written[$path]);
        });
        allow($fs->read(any()))->toReturnUsing(function (string $path) use (&$written): string {
            return $written[$path] ?? '';
        });
        allow($fs->mkdir(any()));
        allow($fs->write(cetera()))->toReturnUsing(function (string $path, string $content) use (&$written) {
            $written[$path] = $content;
        });
    });

    it('appends each turn of a conversation to the session capture', function (Filesystem $fs) {
        $recorder = new Recorder($fs, '/proj');

        $recorder->captureSession('navigator', 'first ask', null, [], new Response('first answer'), [], [], fresh: true);
        $recorder->captureSession('navigator', 'second ask', null, [], new Response('second answer'), [], [], fresh: false);

        $doc = json_decode($this->written['/proj/.phpspec/ai/last-session.json'] ?? '', true);

        expect($doc['command'])->toBe('navigator')
            ->and($doc['turns'])->toHaveLength(2)
            ->and($doc['turns'][0]['instruction'])->toBe('first ask')
            ->and($doc['turns'][1]['response']['text'])->toBe('second answer');
    });

    it('keeps session turns slim: the request never repeats into the session capture', function (Filesystem $fs) {
        $recorder = new Recorder($fs, '/proj');

        $recorder->captureSession('navigator', 'an ask', null, [], new Response('answer'), [], [], fresh: true);

        $doc = json_decode($this->written['/proj/.phpspec/ai/last-session.json'] ?? '', true);

        expect($doc['turns'][0]['request'])->toBeNull()
            ->and($doc['turns'][0]['response']['text'])->toBe('answer');
    });

    it('starts the session capture over when the conversation is fresh', function (Filesystem $fs) {
        $recorder = new Recorder($fs, '/proj');

        $recorder->captureSession('navigator', 'old session', null, [], new Response('stale'), [], [], fresh: true);
        $recorder->captureSession('driver', 'new session', null, [], new Response('fresh'), [], [], fresh: true);

        $doc = json_decode($this->written['/proj/.phpspec/ai/last-session.json'] ?? '', true);

        expect($doc['command'])->toBe('driver')
            ->and($doc['turns'])->toHaveLength(1)
            ->and($doc['turns'][0]['instruction'])->toBe('new session');
    });

    it('captures every round of a multi-round turn', function (Filesystem $fs) {
        $recorder = new Recorder($fs, '/proj');

        $recorder->capture('navigator', 'run the suite', null, null, ['provider' => 'google'], new Response('all green'), [], [
            ['response' => new Response('', [new ToolCall('t1', 'run_specs', ['path' => ''])]), 'tool_results' => ['t1' => 'SUITE: green']],
            ['response' => new Response('all green')],
        ]);

        $doc = json_decode($this->written['/proj/.phpspec/ai/last-request.json'] ?? '', true);

        expect($doc['rounds'])->toHaveLength(2)
            ->and($doc['rounds'][0]['response']['tool_calls'][0]['name'])->toBe('run_specs')
            ->and($doc['rounds'][0]['tool_results']['t1'])->toBe('SUITE: green')
            ->and($doc['response']['text'])->toBe('all green');
    });

    it('captures the exchange to .phpspec/ai/last-request.json in the recording schema', function (Filesystem $fs) {
        $recorder = new Recorder($fs, '/proj');
        $step = new Step(Phase::WriteSteps, null, 'features/adding.feature', 'steps are undefined');
        $request = new Request('SYSTEM', 'CONTEXT', ['commands/generate']);
        $response = new Response('ok', [new ToolCall('1', 'write_steps', ['feature_path' => 'features/adding.feature'])]);

        $recorder->capture('generate', 'the steps', $step, $request, ['provider' => 'google', 'api_key' => 'SECRET'], $response, [
            new Proposal('features/steps/adding.steps.php', '', '<?php', true, 'write_steps'),
        ]);

        $json = $this->written['/proj/.phpspec/ai/last-request.json'] ?? '';
        $doc = json_decode($json, true);

        expect($doc['command'])->toBe('generate')
            ->and($doc['instruction'])->toBe('the steps')
            ->and($doc['step']['phase'])->toBe('write-steps')
            ->and($doc['step']['because'])->toBe('steps are undefined')
            ->and($doc['request']['system'])->toBe('SYSTEM')
            ->and($doc['request']['composed_from'])->toBe(['commands/generate'])
            ->and($doc['response']['text'])->toBe('ok')
            ->and($doc['response']['tool_calls'][0]['name'])->toBe('write_steps')
            ->and($doc['proposals'][0]['path'])->toBe('features/steps/adding.steps.php');
    });

    it('records what the provider left on an answer, so a replay sends it back', function (Filesystem $fs) {
        $recorder = new Recorder($fs, '/proj');
        $response = new Response('ok', [], 0, ['fake' => ['signature' => 'sig']]);

        $recorder->capture('generate', 'the steps', null, new Request('SYSTEM', 'CONTEXT'), ['provider' => 'google'], $response);

        $doc = json_decode($this->written['/proj/.phpspec/ai/last-request.json'] ?? '', true);
        expect($doc['response']['replay'])->toBe(['fake' => ['signature' => 'sig']]);
    });

    it('never writes credentials into the capture', function (Filesystem $fs) {
        $recorder = new Recorder($fs, '/proj');

        $recorder->capture('generate', 'x', null, null, ['provider' => 'google', 'api_key' => 'SECRET'], null);

        expect($this->written['/proj/.phpspec/ai/last-request.json'])->not()->toContain('SECRET')
            ->and($this->written['/proj/.phpspec/ai/last-request.json'])->toContain('google');
    });

    it('captures a deterministic run with no model exchange at all', function (Filesystem $fs) {
        $recorder = new Recorder($fs, '/proj');
        $step = new Step(Phase::WriteSteps, null, 'features/adding.feature', 'steps are undefined');

        $recorder->capture('generate', 'the steps', $step, null, ['provider' => 'google', 'api_key' => 'k'], null, [
            new Proposal('features/steps/adding.steps.php', '', '<?php', true, 'write_steps'),
        ]);

        $doc = json_decode($this->written['/proj/.phpspec/ai/last-request.json'], true);

        expect($doc['response'])->toBeNull()
            ->and($doc['proposals'][0]['origin'])->toBe('write_steps');
    });

});
