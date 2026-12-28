<?php

use PhpSpec\Console\Command\Pair\Chooser;
use PhpSpec\Console\Command\Pair\Notes;
use PhpSpec\Console\Command\Pair\PairOutput;
use Symfony\Component\Console\Output\BufferedOutput;

describe(Chooser::class, function () {

    beforeEach(function () {
        $this->buffer = new BufferedOutput();
        $this->output = new PairOutput($this->buffer);
        $this->answers = [];
        $this->reads = 0;
        $this->reader = function () {
            $this->reads++;
            return array_shift($this->answers) ?? '';
        };
    });

    it('renders the question with three numbered options', function () {
        $this->answers = ['1'];
        $chooser = new Chooser($this->output, true, $this->reader);

        $chooser->choose('Do you want me to create class App\Wanted for you?', 'create-class', 'create classes');

        $text = $this->buffer->fetch();
        expect($text)->toContain('Do you want me to create class')
            ->and($text)->toContain('1. Yes')
            ->and($text)->toContain("2. Yes, and don't ask again: always create classes")
            ->and($text)->toContain('3. No');
    });

    it('says what a no would do, when it would do something', function () {
        $this->answers = ['3'];
        $chooser = new Chooser($this->output, true, $this->reader);

        expect($chooser->choose('Apply this step?', 'refactor-step', 'apply the steps', 'this will undo all changes until the last green state'))->toBeFalse()
            ->and($this->buffer->fetch())->toContain('3. No (this will undo all changes until the last green state)');
    });

    it('accepts on 1, empty input and y', function () {
        $chooser = new Chooser($this->output, true, $this->reader);

        $this->answers = ['1'];
        expect($chooser->choose('Generate?', 'k', 'do it'))->toBeTrue();
        $this->answers = [''];
        expect($chooser->choose('Generate?', 'k2', 'do it'))->toBeTrue();
        $this->answers = ['y'];
        expect($chooser->choose('Generate?', 'k3', 'do it'))->toBeTrue();
    });

    it('declines on 3 and n', function () {
        $chooser = new Chooser($this->output, true, $this->reader);

        $this->answers = ['3'];
        expect($chooser->choose('Generate?', 'k', 'do it'))->toBeFalse();
        $this->answers = ['n'];
        expect($chooser->choose('Generate?', 'k2', 'do it'))->toBeFalse();
    });

    it('takes yes, always and no as words, and an answer it does not know for no', function () {
        $chooser = new Chooser($this->output, true, $this->reader);

        $this->answers = ['yes'];
        expect($chooser->choose('Generate?', 'k', 'do it'))->toBeTrue();
        $this->answers = ['no'];
        expect($chooser->choose('Generate?', 'k2', 'do it'))->toBeFalse();
        $this->answers = ['maybe'];
        expect($chooser->choose('Generate?', 'k3', 'do it'))->toBeFalse();
        $this->answers = ['always'];
        expect($chooser->choose('Generate?', 'k4', 'do it'))->toBeTrue()
            ->and($chooser->hasAlways('k4'))->toBeTrue();
    });

    it('takes input that ends for nobody answering: nothing is done, and it says so', function () {
        $line = new Chooser($this->output, true, fn(): ?string => null);
        $keys = new Chooser($this->output, true, null, fn(): ?string => null);

        expect($line->choose('Apply this step?', 'refactor-step', 'apply the steps'))->toBeFalse()
            ->and($keys->choose('Apply this step?', 'refactor-step', 'apply the steps'))->toBeFalse()
            ->and(substr_count($this->buffer->fetch(), 'Nothing was written: there is nobody to answer.'))->toBe(2);
    });

    it('remembers always per question kind and stops asking', function () {
        $chooser = new Chooser($this->output, true, $this->reader);

        $this->answers = ['2'];
        expect($chooser->choose('Create class App\First?', 'create-class', 'create classes'))->toBeTrue()
            ->and($this->reads)->toBe(1);

        expect($chooser->choose('Create class App\Second?', 'create-class', 'create classes'))->toBeTrue()
            ->and($this->reads)->toBe(1)
            ->and($this->buffer->fetch())->not()->toContain('App\Second');
    });

    it('still asks for a different question kind after always', function () {
        $chooser = new Chooser($this->output, true, $this->reader);

        $this->answers = ['2', '3'];
        $chooser->choose('Create class?', 'create-class', 'create classes');

        expect($chooser->choose('Run specs now?', 'run-specs', 'run specs'))->toBeFalse()
            ->and($this->reads)->toBe(2);
    });

    it('selects instantly on a single key without enter', function () {
        $keys = ['3'];
        $chooser = new Chooser($this->output, true, null, function () use (&$keys) {
            return array_shift($keys) ?? "\n";
        });

        expect($chooser->choose('Generate?', 'k', 'do it'))->toBeFalse()
            ->and($keys)->toBe([])
            ->and($this->buffer->fetch())->toContain('▸ 1. Yes');
    });

    it('selects yes with y and always with a instantly', function () {
        $keys = ['y', 'a'];
        $chooser = new Chooser($this->output, true, null, function () use (&$keys) {
            return array_shift($keys) ?? "\n";
        });

        expect($chooser->choose('Generate?', 'k', 'do it'))->toBeTrue()
            ->and($chooser->choose('Generate?', 'k2', 'do it'))->toBeTrue()
            ->and($chooser->hasAlways('k2'))->toBeTrue();
    });

    it('moves the selection with arrow keys and confirms with enter', function () {
        $keys = ["\033[B", "\033[B", "\n"];
        $chooser = new Chooser($this->output, true, null, function () use (&$keys) {
            return array_shift($keys) ?? "\n";
        });

        expect($chooser->choose('Generate?', 'k', 'do it'))->toBeFalse()
            ->and($this->buffer->fetch())->toContain('▸ 3. No');
    });

    it('clamps arrow movement at the first and last option', function () {
        $keys = ["\033[A", "\n"];
        $chooser = new Chooser($this->output, true, null, function () use (&$keys) {
            return array_shift($keys) ?? "\n";
        });

        expect($chooser->choose('Generate?', 'k', 'do it'))->toBeTrue();

        $keys = ["\033[B", "\033[B", "\033[B", "\033[B", "\n"];
        expect($chooser->choose('Generate?', 'k2', 'do it'))->toBeFalse();
    });

    it('treats escape as no', function () {
        $keys = ["\033"];
        $chooser = new Chooser($this->output, true, null, function () use (&$keys) {
            return array_shift($keys) ?? "\n";
        });

        expect($chooser->choose('Generate?', 'k', 'do it'))->toBeFalse();
    });

    it('exposes whether a kind was answered always', function () {
        $chooser = new Chooser($this->output, true, $this->reader);

        expect($chooser->hasAlways('create-class'))->toBeFalse();

        $this->answers = ['2'];
        $chooser->choose('Create class?', 'create-class', 'create classes');

        expect($chooser->hasAlways('create-class'))->toBeTrue()
            ->and($chooser->hasAlways('run-specs'))->toBeFalse();
    });

    it('prints the question and auto-accepts when not interactive', function () {
        $chooser = new Chooser($this->output, false, $this->reader);

        expect($chooser->choose('Create class App\Auto?', 'create-class', 'create classes'))->toBeTrue()
            ->and($this->reads)->toBe(0)
            ->and($this->buffer->fetch())->toContain('Create class App\Auto?');
    });

    context('Tab annotates the answer with a note', function () {
        it('captures a note after Tab on Yes and exposes it', function () {
            $keys = ["\t", 'r', 'e', 'n', 'a', 'm', 'e', "\n"];
            $chooser = new Chooser($this->output, true, null, function () use (&$keys) {
                return array_shift($keys) ?? "\n";
            });

            expect($chooser->choose('Apply?', 'k', 'do it'))->toBeTrue()
                ->and($chooser->notes()->take())->toBe('rename')
                ->and($this->buffer->fetch())->toContain('1. Yes, rename');
        });

        it('captures a note after Tab on No', function () {
            $keys = ["\033[B", "\033[B", "\t", 'u', 's', 'e', ' ', 'X', "\n"];
            $chooser = new Chooser($this->output, true, null, function () use (&$keys) {
                return array_shift($keys) ?? "\n";
            });

            expect($chooser->choose('Apply?', 'k', 'do it'))->toBeFalse()
                ->and($chooser->notes()->take())->toBe('use X')
                ->and($this->buffer->fetch())->toContain('3. No, use X');
        });

        it('edits the note with backspace', function () {
            $keys = ["\t", 'a', 'b', "\x7f", "\n"];
            $chooser = new Chooser($this->output, true, null, function () use (&$keys) {
                return array_shift($keys) ?? "\n";
            });

            expect($chooser->choose('Apply?', 'k', 'do it'))->toBeTrue()
                ->and($chooser->notes()->take())->toBe('a');
        });

        it('cancels the note on escape but keeps the selection', function () {
            $keys = ["\t", 'a', "\033", "\n"];
            $chooser = new Chooser($this->output, true, null, function () use (&$keys) {
                return array_shift($keys) ?? "\n";
            });

            expect($chooser->choose('Apply?', 'k', 'do it'))->toBeTrue()
                ->and($chooser->notes()->take())->toBe('');
        });

        it('ignores Tab on the always option', function () {
            $keys = ["\033[B", "\t", "\n"];
            $chooser = new Chooser($this->output, true, null, function () use (&$keys) {
                return array_shift($keys) ?? "\n";
            });

            expect($chooser->choose('Apply?', 'k', 'do it'))->toBeTrue()
                ->and($chooser->hasAlways('k'))->toBeTrue()
                ->and($chooser->notes()->take())->toBe('');
        });

        it('resets the note between questions', function () {
            $keys = ["\t", 'x', "\n", "\n"];
            $chooser = new Chooser($this->output, true, null, function () use (&$keys) {
                return array_shift($keys) ?? "\n";
            });

            $chooser->choose('First?', 'k', 'do it');
            expect($chooser->notes()->take())->toBe('x');

            $chooser->choose('Second?', 'k2', 'do it');
            expect($chooser->notes()->take())->toBe('');
        });

        it('reads a note after a comma in line mode', function () {
            $chooser = new Chooser($this->output, true, $this->reader);

            $this->answers = ['1, rename it to tasks'];
            expect($chooser->choose('Apply?', 'k', 'do it'))->toBeTrue()
                ->and($chooser->notes()->take())->toBe('rename it to tasks');
        });

        it('reads a decline note after a comma in line mode', function () {
            $chooser = new Chooser($this->output, true, $this->reader);

            $this->answers = ['n, make it a Feature instead'];
            expect($chooser->choose('Apply?', 'k', 'do it'))->toBeFalse()
                ->and($chooser->notes()->take())->toBe('make it a Feature instead');
        });

        it('leaves the note empty for a plain line answer', function () {
            $chooser = new Chooser($this->output, true, $this->reader);

            $this->answers = ['3'];
            expect($chooser->choose('Apply?', 'k', 'do it'))->toBeFalse()
                ->and($chooser->notes()->take())->toBe('');
        });

        it('reports every answered question to the session note book', function () {
            $notes = new Notes();
            $chooser = new Chooser($this->output, true, $this->reader, null, $notes);

            $this->answers = ['n, it should be a value object'];
            $chooser->choose('Do you want me to create class App\Todo for you?', 'create-class', 'create classes');

            expect($notes->brief('what next?'))->toContain('I declined "Do you want me to create class App\Todo for you?" and said: it should be a value object');
        });

        it('reports a note left on an auto-accepted question', function () {
            $chooser = new Chooser($this->output, true, $this->reader);

            $this->answers = ['1, name it TaskList'];
            $chooser->choose('Create the class?', 'create-class', 'create classes');

            expect($chooser->notes()->brief('go on'))->toContain('I accepted "Create the class?" and said: name it TaskList');
        });
    });
});
