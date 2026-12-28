<?php

use PhpSpec\Ai\Agent\CommandProfile;
use PhpSpec\Ai\PromptLibrary;

// The shipped prompt artifacts, asserted through the library (with @include
// expansion), because the expanded text is what a model actually receives. Raw
// reads are used only to lock the single-sourcing directives themselves.
describe('prompt artifacts', function () {

    $read = fn(string $name): string => (new PromptLibrary())->read($name);
    $raw = fn(string $name): string => (string) @file_get_contents(getcwd() . '/src/PhpSpec/Ai/Prompts/' . $name . '.txt');

    it('ships a navigator prompt that forbids writing, teaches the abstraction ladder, and guards the design', function () use ($read) {
        $text = $read('navigator');

        expect($text)->toContain('NAVIGATOR')
            ->and($text)->toContain('never write')
            ->and($text)->toContain('Intent')
            ->and($text)->toContain('park')
            ->and($text)->toContain('Guard the design')
            ->and($text)->toContain('never ask whether to offer')
            ->and($text)->toContain('report the outcome and hand back');
    });

    it('ships a driver prompt that runs the collaboration cycle and caps one artifact per turn', function () use ($read) {
        $text = $read('driver');

        expect($text)->toContain('DRIVER')
            ->and($text)->toContain('artifact per turn')
            ->and($text)->toContain('CLARIFY')
            ->and($text)->toContain('CONFIRM')
            ->and($text)->toContain('add_example');
    });

    it('ships navigator and driver as command manifests declaring each role\'s tool surface', function () {
        $stack = fn(string $name) => (new PromptLibrary())->stack($name);

        $navigator = CommandProfile::compose('navigator', ...$stack('commands/navigator'));
        $driver = CommandProfile::compose('driver', ...$stack('commands/driver'));

        expect($navigator->tools)->toContain('offer_change')
            ->and($navigator->tools)->not()->toContain('write_file')
            ->and($driver->tools)->toContain('write_file')
            ->and($driver->tools)->not()->toContain('offer_change')
            ->and($navigator->answer)->toBe('prose')
            ->and($navigator->maxTurns)->toBe(50)
            ->and($driver->maxTurns)->toBe(50)
            ->and($navigator->body)->toContain('NAVIGATOR')
            ->and($driver->body)->toContain('DRIVER');
    });

    it('asks every command that answers through a tool for a tool call, never prose, in its own words', function () use ($read) {
        foreach (['commands/generate', 'commands/next', 'commands/refactor'] as $name) {
            expect($read($name))->toContain('only a tool call carries your answer');
        }
    });

    it('leaves sampling to the model in every shipped command, since current models reject a temperature', function () {
        $library = new PromptLibrary();

        foreach (glob(getcwd() . '/src/PhpSpec/Ai/Prompts/commands/*.txt') ?: [] as $file) {
            $name = basename($file, '.txt');
            $profile = CommandProfile::compose($name, ...$library->stack('commands/' . $name));

            expect($profile->providerOptions(['provider' => 'anthropic']))->not()->toHaveKey('temperature');
        }
    });

    it('ships editable descriptions for the live pair tools', function () use ($read) {
        expect($read('tools/run_specs'))->toContain('red/green')
            ->and($read('tools/inspect_symbol'))->toContain('Reflection')
            ->and($read('tools/ask_user'))->toContain('YES/NO')
            ->and($read('tools/read_file'))->toContain('contents of a file')
            ->and($read('tools/list_files'))->toContain('List files');
    });

    it('steers open clarifying questions to plain text, reserving ask_user for yes/no', function () use ($read) {
        $text = $read('driver');

        expect($text)->toContain('plain-text question')
            ->and($text)->toContain('Use ask_user only for a straight yes/no.');
    });

    it('ships the syntax primers as single-source files', function () use ($read) {
        expect($read('instructions/spec-syntax'))->toContain('describe(')
            ->and($read('instructions/spec-syntax'))->toContain('ObjectBehavior');           // the guard rides with the exemplar
        expect($read('instructions/steps-syntax'))->toContain('given(), when(), then() are GLOBAL functions')
            ->and($read('instructions/gherkin-syntax'))->toContain('Feature:');
    });

    it('teaches generate every syntax it can write, via the primers', function () use ($read, $raw) {
        $text = $read('commands/generate');

        expect($text)->toContain('describe(');                       // spec DSL exemplar reached the prompt
        expect($text)->toContain('given(');                          // steps exemplar too
        expect($text)->toContain('Feature:');                        // and Gherkin
        expect($raw('commands/generate'))->toContain('@include instructions/spec-syntax');   // single-sourced, not copied
    });

    it('keeps every syntax primer out of the advisor: next suggests, it does not write', function () use ($read) {
        $text = $read('commands/next');

        expect($text)->not()->toContain('describe(')
            ->and($text)->not()->toContain('given(');
    });

    it('steers every steps writer to steps.php or a file grouped by what the steps do, never a file per feature', function () use ($read) {
        foreach (['tools/write_steps', 'tools/generate_steps', 'instructions/write-steps'] as $prompt) {
            expect($read($prompt))->toContain('steps.php')
                ->and($read($prompt))->toContain('never one file per feature');
        }
        expect($read('tools/generate_steps'))->toContain('keep every definition')
            ->and($read('instructions/pair-guidance'))->not()->toContain('Create new `.steps.php` files')
            ->and($read('instructions/pair-guidance'))->not()->toContain('generate a new `.steps.php` file');
    });

    it('ships every pair write tool description as an editable file', function () use ($read) {
        expect($read('tools/describe'))->toContain('describe() skeleton')
            ->and($read('tools/add_example'))->toContain('ONE it() example')
            ->and($read('tools/generate_feature'))->toContain('Gherkin')
            ->and($read('tools/generate_steps'))->toContain('.steps.php')
            ->and($read('tools/write_file'))->toContain('not covered by describe')
            ->and($read('tools/update_file'))->toContain('add_example')
            ->and($read('tools/offer_change'))->toContain('diff')
            ->and($read('tools/suggest_next'))->toContain('suggestion');
    });

    it('teaches the navigator to offer concrete changes instead of dictating typing', function () use ($read) {
        $text = $read('navigator');

        expect($text)->toContain('offer_change')
            ->and($text)->toContain('never write');   // unbidden writes stay forbidden
    });

    it('ships the refactor command as a manifest: a plan of baby steps, a spec first for a collaborator, and an honest decline', function () use ($read) {
        $text = $read('commands/refactor');

        expect($text)->toContain('propose_plan')
            ->and($text)->toContain('propose_step')
            ->and($text)->toContain('A new collaborator gets its own spec first')
            ->and($text)->toContain('through a double')
            ->and($text)->toContain('decline_refactoring')
            ->and($text)->toContain('## PhpSpec DSL');
    });

    it('describes the refactor tools, the step one saying what red means', function () use ($read) {
        expect($read('tools/propose_plan'))->toContain('baby')
            ->and($read('tools/propose_step'))->toContain('red to true')
            ->and($read('tools/decline_refactoring'))->toContain('nothing');
    });

    it('ships the pair base guidance with layout placeholders, composed from the primers', function () use ($read, $raw) {
        $text = $read('instructions/pair-guidance');

        expect($text)->toContain('%spec_path%')
            ->and($text)->toContain('%features_path%')
            ->and($text)->toContain('ObjectBehavior')
            ->and($text)->toContain('describe(')
            ->and($text)->toContain('given(), when(), then() are GLOBAL functions')
            ->and($raw('instructions/pair-guidance'))->toContain('@include instructions/spec-syntax');
    });

    it('ships a next prompt that teaches the outside-in, feature-first cycle in baby steps', function () use ($read, $raw) {
        $text = $read('next');

        expect($text)->toContain('OUTSIDE-IN')
            ->and($text)->toContain('FEATURE FIRST')
            ->and($text)->toContain('OUTER CYCLE')
            ->and($text)->toContain('INNER CYCLE')
            ->and($text)->toContain('BARELY-ENOUGH-DESIGN')
            ->and($text)->toContain('BABY STEP')
            ->and($text)->toContain('NO FEATURES')
            ->and($text)->toContain('Voice:')
            ->and($raw('next'))->toContain('@include instructions/tdd-cycle');   // the cycle is single-sourced
    });

    it('keeps next.txt to choosing the step, leaving delivery to the role artifact', function () use ($read) {
        // The coaching rides on top of navigator.txt or driver.txt, so a second
        // statement of what a role does can only contradict the first.
        $text = $read('next');

        expect($text)->not()->toContain('NAVIGATOR')
            ->and($text)->not()->toContain('DRIVER')
            ->and($text)->not()->toContain('only when asked');
    });

    it('demands real scenario content from write_feature, never a placeholder', function () use ($read) {
        $text = $read('tools/write_feature');

        expect($text)->toContain('Gherkin content')
            ->and($text)->toContain('concrete');
    });

    it('teaches next that a polished, unchanged class gets growth, not more polish', function () use ($read) {
        $text = $read('commands/next');

        expect($text)->toContain('journal')
            ->and($text)->toContain('scenario or feature');
    });

    it('keeps next on the working story while its steps are pending', function () use ($read) {
        $text = $read('commands/next');

        expect($text)->toContain('pending')
            ->and($text)->toContain('working story');
    });

    it('keeps next.txt pure coaching, with no machine-readable contract to leak', function () use ($read) {
        // The {type,target,reason} contract lives in the suggest_next tool
        // schema now; prose prompts carry nothing a conversation could leak.
        $text = $read('next');

        expect($text)->not()->toContain('"type"')
            ->and($text)->not()->toContain('machine-readable');
    });

});
