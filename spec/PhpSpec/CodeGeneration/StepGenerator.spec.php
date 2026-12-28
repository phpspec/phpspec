<?php

use PhpSpec\CodeGeneration\StepGenerator;
use PhpSpec\Filesystem;

describe(StepGenerator::class, function () {

    this('written', fn() => new ArrayObject());
    this('filesystem', function (Filesystem $fs) {
        allow($fs->exists(any()))->toReturn(false);
        allow($fs->mkdir(any()));
        allow($fs->write(cetera()))->toReturnUsing(function (string $path, string $content) {
            $this->written['content'] = $content;
        });

        return $fs;
    });

    it('generates given/when/then from the primary keywords', function () {
        (new StepGenerator($this->filesystem))->generate('/proj/features/steps/steps.php', [
            ['keyword' => 'Given', 'text' => 'a precondition'],
            ['keyword' => 'When', 'text' => 'an action'],
            ['keyword' => 'Then', 'text' => 'an outcome'],
        ]);

        expect($this->written['content'])->toContain('given("a precondition"')
            ->and($this->written['content'])->toContain('when("an action"')
            ->and($this->written['content'])->toContain('then("an outcome"');
    });

    it('generates And and But as the keyword of the step they follow', function () {
        (new StepGenerator($this->filesystem))->generate('/proj/features/steps/steps.php', [
            ['keyword' => 'Given', 'text' => 'a precondition'],
            ['keyword' => 'And', 'text' => 'another precondition'],
            ['keyword' => 'When', 'text' => 'an action'],
            ['keyword' => 'But', 'text' => 'not another action'],
            ['keyword' => 'Then', 'text' => 'an outcome'],
            ['keyword' => 'And', 'text' => 'another outcome'],
        ]);

        $content = $this->written['content'];
        expect($content)->toContain('given("another precondition"')
            ->and($content)->toContain('when("not another action"')
            ->and($content)->toContain('then("another outcome"')
            ->and($content)->not()->toContain('given("not another action"')
            ->and($content)->not()->toContain('given("another outcome"');
    });

    it('defaults a leading And with no preceding primary to given', function () {
        (new StepGenerator($this->filesystem))->generate('/proj/features/steps/steps.php', [
            ['keyword' => 'And', 'text' => 'a stray step'],
        ]);

        expect($this->written['content'])->toContain('given("a stray step"');
    });

    it('parses the Given/When/Then lines out of a feature text', function () {
        $steps = StepGenerator::parseSteps(<<<'GHERKIN'
        Feature: Adding a task
          Scenario: Adding a task
            Given I have a todo list
            When I add the task "Buy milk"
            Then I should have 1 task on my list
            And the task "Buy milk" should be on my list
        GHERKIN);

        expect($steps)->toBe([
            ['keyword' => 'Given', 'text' => 'I have a todo list'],
            ['keyword' => 'When', 'text' => 'I add the task "Buy milk"'],
            ['keyword' => 'Then', 'text' => 'I should have 1 task on my list'],
            ['keyword' => 'And', 'text' => 'the task "Buy milk" should be on my list'],
        ]);
    });

    it('notes the doc string or the table a step carries, so the definition can take it', function () {
        $steps = StepGenerator::parseSteps(<<<'GHERKIN'
        Feature: Menu
          Scenario: Reading the menu
            Given the menu:
              | item | price |
              | tea  | 2     |
            And the note:
              """
              Closed on Sundays
              """
            When I read the menu
        GHERKIN);

        expect($steps)->toBe([
            ['keyword' => 'Given', 'text' => 'the menu:', 'table' => true],
            ['keyword' => 'And', 'text' => 'the note:', 'docString' => true],
            ['keyword' => 'When', 'text' => 'I read the menu'],
        ]);
    });

    it('gives a step its table as a DataTable and its doc string as a string, after the parameters of its pattern', function () {
        $content = (new StepGenerator($this->filesystem))->skeleton([
            ['keyword' => 'Given', 'text' => 'the menu:', 'table' => true],
            ['keyword' => 'And', 'text' => 'a note for "Monday":', 'docString' => true],
        ]);

        expect($content)->toStartWith("<?php\n\nuse PhpSpec\\StoryBDD\\DataTable;\n")
            ->and($content)->toContain('given("the menu:", function (DataTable $table)')
            ->and($content)->toContain('given("a note for {string}:", function (string $arg1, string $docString)');
    });

    it('imports DataTable once, however many steps take a table, and not at all when none does', function () {
        $twice = (new StepGenerator($this->filesystem))->skeleton([
            ['keyword' => 'Given', 'text' => 'the menu:', 'table' => true],
            ['keyword' => 'And', 'text' => 'the prices:', 'table' => true],
        ]);
        $existing = "<?php\n\nuse PhpSpec\\StoryBDD\\DataTable;\n\ngiven(\"the menu:\", function (DataTable \$table) {\n    pending();\n});\n";
        $appended = (new StepGenerator($this->filesystem))->skeleton([['keyword' => 'Given', 'text' => 'the prices:', 'table' => true]], $existing);
        $none = (new StepGenerator($this->filesystem))->skeleton([['keyword' => 'Given', 'text' => 'a basket']]);

        expect(substr_count($twice, 'use PhpSpec\\StoryBDD\\DataTable;'))->toBe(1)
            ->and(substr_count($appended, 'use PhpSpec\\StoryBDD\\DataTable;'))->toBe(1)
            ->and($none)->not()->toContain('DataTable');
    });

    it('drafts a complete steps file from parsed steps without touching disk', function () {
        $content = (new StepGenerator($this->filesystem))->skeleton([
            ['keyword' => 'Given', 'text' => 'I have a todo list'],
            ['keyword' => 'When', 'text' => 'I add the task "Buy milk"'],
        ]);

        expect($content)->toContain('<?php')
            ->and($content)->toContain('given("I have a todo list"')
            ->and($content)->toContain('when("I add the task {string}", function (string $arg1)')
            ->and($content)->toContain('pending();');
    });

    it('appends only the missing steps to an existing steps file', function () {
        $existing = "<?php\n\ngiven(\"I have a todo list\", function () {\n    pending();\n});\n";

        $content = (new StepGenerator($this->filesystem))->skeleton([
            ['keyword' => 'Given', 'text' => 'I have a todo list'],
            ['keyword' => 'Then', 'text' => 'I should have 1 task on my list'],
        ], $existing);

        expect(substr_count($content, 'I have a todo list'))->toBe(1); // kept, not duplicated
        expect($content)->toContain('then("I should have {int} task on my list"');
    });

    it('emits one definition for a step used twice, whatever its values', function () {
        $content = (new StepGenerator($this->filesystem))->skeleton([
            ['keyword' => 'Given', 'text' => 'I add a "pending" task "Buy milk"'],
            ['keyword' => 'And', 'text' => 'I add a "completed" task "Buy eggs"'],
        ]);

        expect(substr_count($content, 'I add a {string} task {string}'))->toBe(1);
    });

    it('writes the steps file it is given, making its directory first', function (Filesystem $fs) {
        allow($fs->exists(any()))->toReturn(false);
        expect($fs->mkdir('/proj/acceptance'))->toBeCalled()
            ->and($fs->write('/proj/acceptance/steps.php', any()))->toBeCalled();

        $written = (new StepGenerator($fs))->generate('/proj/acceptance/steps.php', [['keyword' => 'Given', 'text' => 'a precondition']]);

        expect($written)->toBe('/proj/acceptance/steps.php');
    });

    it('appends to the steps file it is given, skipping a title another steps file defines', function (Filesystem $fs) {
        allow($fs->exists(any()))->toReturn(true);
        allow($fs->read(any()))->toReturn("<?php\n\ngiven(\"I visit {string}\", function (string \$arg1) {\n    pending();\n});\n");
        $content = '';
        allow($fs->write(cetera()))->toReturnUsing(function (string $path, string $written) use (&$content) {
            $content = $written;
        });

        (new StepGenerator($fs))->generate('/proj/features/steps/web.steps.php', [
            ['keyword' => 'Given', 'text' => 'a precondition'],
            ['keyword' => 'When', 'text' => 'the user reads'],
        ], ['the user reads']);

        expect($content)->toStartWith("<?php\n\ngiven(\"I visit {string}\"")
            ->and($content)->toContain('given("a precondition"')
            ->and($content)->not()->toContain('the user reads');
    });

    it('turns a decimal into a {float}, taken as a float, and a whole number into an {int}', function () {
        $content = (new StepGenerator($this->filesystem))->skeleton([
            ['keyword' => 'Given', 'text' => 'some 42 stuff costing 4.5'],
        ]);

        expect($content)->toContain('given("some {int} stuff costing {float}", function (int $arg1, float $arg2) {');
    });

    it('never scaffolds a title another steps file already defines', function () {
        $content = (new StepGenerator($this->filesystem))->skeleton([
            ['keyword' => 'Given', 'text' => 'I have a todo list'],
            ['keyword' => 'When', 'text' => 'I clear the list'],
        ], '', ['I have a todo list']);

        expect($content)->not()->toContain('I have a todo list')
            ->and($content)->toContain('when("I clear the list"');
    });

    it('recognises a single-quoted existing definition as already defined', function () {
        $existing = "<?php\n\ngiven('I have a todo list', function () {\n    pending();\n});\n";

        $content = (new StepGenerator($this->filesystem))->skeleton([
            ['keyword' => 'Given', 'text' => 'I have a todo list'],
        ], $existing);

        expect(substr_count($content, 'I have a todo list'))->toBe(1);
    });
});
