<?php

use PapiAI\Core\StopReason;
use PhpSpec\Ai\Message;
use PhpSpec\Ai\UnansweredException;
use PhpSpec\Ai\Papi\PapiProvider;
use PhpSpec\Ai\Tool;

// The adapter's whole job is that PhpSpec code never references PapiAI
// directly, and papi providers only consume tool declarations in ARRAY shape
// (objects are silently dropped, and the wire then carries zero tools). The
// examples pin the conversion at the seam, where no eval replay can see it.
describe(PapiProvider::class, function () {

    beforeEach(function () {
        $this->papi = new class implements \PapiAI\Core\Contracts\ProviderInterface {
            /** @var array<string, mixed> */
            public array $options = [];

            /** @var list<\PapiAI\Core\Message> */
            public array $messages = [];

            /** @var array<string, array<mixed>> */
            public array $replay = [];

            /** @var array<string, int> */
            public array $usage = [];

            public StopReason $stoppedBecause = StopReason::Other;

            public function chat(array $messages, array $options = []): \PapiAI\Core\Response
            {
                $this->options = $options;
                $this->messages = $messages;

                return new \PapiAI\Core\Response(text: 'ok', usage: $this->usage, stoppedBecause: $this->stoppedBecause, replay: $this->replay);
            }

            public function stream(array $messages, array $options = []): iterable
            {
                return [];
            }

            public function supportsTool(): bool
            {
                return true;
            }

            public function supportsVision(): bool
            {
                return false;
            }

            public function supportsStructuredOutput(): bool
            {
                return false;
            }

            public function getName(): string
            {
                return 'fake';
            }
        };
        $this->provider = new PapiProvider($this->papi);
    });

    it('serialises Tool objects into the array shape papi providers consume', function () {
        $tool = Tool::make(
            name: 'suggest_next',
            description: 'Register the next step.',
            parameters: ['target' => ['type' => 'string', 'description' => 'the subject']],
            handler: static fn(array $a): string => '',
        );

        $this->provider->chat([Message::user('hi')], ['tools' => [$tool]]);

        $sent = $this->papi->options['tools'][0];
        expect(is_array($sent))->toBeTrue()
            ->and($sent['name'])->toBe('suggest_next')
            ->and($sent['description'])->toBe('Register the next step.')
            ->and($sent['input_schema']['type'])->toBe('object')
            ->and($sent['input_schema']['properties']['target']['type'])->toBe('string');
    });

    it('passes already-serialised tool arrays through untouched', function () {
        $asArray = ['name' => 'run_specs', 'description' => 'Run.', 'input_schema' => ['type' => 'object', 'properties' => []]];

        $this->provider->chat([Message::user('hi')], ['tools' => [$asArray]]);

        expect($this->papi->options['tools'][0])->toBe($asArray);
    });

    it('leaves the other options intact', function () {
        $this->provider->chat([Message::user('hi')], ['effort' => 'low', 'maxTokens' => 64]);

        expect($this->papi->options['effort'])->toBe('low')
            ->and($this->papi->options['maxTokens'])->toBe(64);
    });

    it('carries how many tokens the model wrote, none when the provider does not say', function () {
        expect($this->provider->chat([Message::user('hi')])->outputTokens)->toBe(0);

        $this->papi->usage = ['input_tokens' => 1200, 'output_tokens' => 340];

        expect($this->provider->chat([Message::user('hi')])->outputTokens)->toBe(340);
    });

    it('refuses an answer the token ceiling cut off', function () {
        $this->papi->stoppedBecause = StopReason::MaxTokens;

        expect(fn() => $this->provider->chat([Message::user('hi')], ['maxTokens' => 64]))
            ->toThrow(new UnansweredException('The answer was cut off at 64 tokens.'))
            ->and(fn() => $this->provider->chat([Message::user('hi')]))
                ->toThrow(new UnansweredException('The answer was cut off at the token ceiling.'));
    });

    it('takes an answer that ended any other way', function () {
        foreach ([StopReason::Stop, StopReason::ToolCalls, StopReason::Refused, StopReason::Other] as $reason) {
            $this->papi->stoppedBecause = $reason;

            expect($this->provider->chat([Message::user('hi')], ['maxTokens' => 64])->text)->toBe('ok');
        }
    });

    it('hands back what the provider left on its answer, and sends it with that answer next time', function () {
        $this->papi->replay = ['fake' => ['signature' => 'sig']];

        $answer = $this->provider->chat([Message::user('hi')]);
        $this->provider->chat([Message::user('hi'), $answer->toMessage(), Message::user('and then?')]);

        expect($answer->replay)->toBe(['fake' => ['signature' => 'sig']])
            ->and($this->papi->messages[1]->replay)->toBe(['fake' => ['signature' => 'sig']]);
    });
});
