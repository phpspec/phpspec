<?php

use PhpSpec\Console\Command\Run\SourceAnalyser;

describe(SourceAnalyser::class, function () {

    this('analyser', fn() => new SourceAnalyser());

    context('countArguments', function () {

        it('returns 0 for empty string', function () {
            expect($this->analyser->countArguments(''))->toBe(0);
        });

        it('counts simple arguments', function () {
            expect($this->analyser->countArguments("'a', 'b', 'c'"))->toBe(3);
        });

        it('handles nested parentheses', function () {
            expect($this->analyser->countArguments("fn(1, 2), 'b'"))->toBe(2);
        });

        it('handles nested brackets', function () {
            expect($this->analyser->countArguments("[1, 2], 'b'"))->toBe(2);
        });

        it('handles nested braces', function () {
            expect($this->analyser->countArguments("fn() { return 1; }, 'b'"))->toBe(2);
        });

        it('returns 1 for single argument', function () {
            expect($this->analyser->countArguments("'hello'"))->toBe(1);
        });
    });

    context('extractArgumentCount', function () {

        it('extracts argument count from file', function () {
            $count = $this->analyser->extractArgumentCount(__FILE__, __LINE__, 'extractArgumentCount');
            expect($count)->toBeOfType('int');
        });

        it('returns 0 for non-existent file', function () {
            $count = $this->analyser->extractArgumentCount('/nonexistent/file.php', 1, 'foo');
            expect($count)->toBe(0);
        });

        it('returns 0 when method call not found on line', function () {
            $tmpFile = tempnam(sys_get_temp_dir(), 'phpspec_test_');
            file_put_contents($tmpFile, "<?php\n\$x = 42;\n");

            $count = $this->analyser->extractArgumentCount($tmpFile, 2, 'nonExistentMethod');
            unlink($tmpFile);
            expect($count)->toBe(0);
        });

        it('counts the arguments of a static call', function () {
            $tmpFile = tempnam(sys_get_temp_dir(), 'phpspec_test_');
            file_put_contents($tmpFile, "<?php\nexpect(TaskList::of('write the spec', 'make it pass'))->toBeAnInstanceOf(TaskList::class);\n");

            $count = $this->analyser->extractArgumentCount($tmpFile, 2, 'of');
            unlink($tmpFile);
            expect($count)->toBe(2);
        });
    });

    context('extractExpectedReturnValue', function () {
        $lineOf = function (string $code): array {
            $tmpFile = tempnam(sys_get_temp_dir(), 'phpspec_test_');
            file_put_contents($tmpFile, "<?php\n" . $code . "\n");

            return [$tmpFile, 2];
        };

        it('reads the value the expectation wants of the method call itself', function () use ($lineOf) {
            [$file, $line] = $lineOf("expect(\$calc->add(2, 3))->toBe(5);");

            expect($this->analyser->extractExpectedReturnValue($file, $line, 'add'))->toBe('5');

            unlink($file);
        });

        it('reads nothing when the expectation is about a call made on the method result', function () use ($lineOf) {
            [$file, $line] = $lineOf("expect(Oops::for('x')->getMessage())->toBe('x is not on the menu');");

            expect($this->analyser->extractExpectedReturnValue($file, $line, 'for'))->toBeNull();

            unlink($file);
        });

        it('reads only the value from an arrow-function example, not the parenthesis closing it()', function () use ($lineOf) {
            [$file, $line] = $lineOf("it('is short', fn () => expect(\$voucher->shortCode())->toBe('B5'));");

            expect($this->analyser->extractExpectedReturnValue($file, $line, 'shortCode'))->toBe("'B5'");

            unlink($file);
        });

        it('reads a value that holds parentheses and a closing parenthesis inside a string', function () use ($lineOf) {
            [$file, $line] = $lineOf("it('labels', fn () => expect(\$voucher->label())->toBe(sprintf('%s)', 'B5')));");

            expect($this->analyser->extractExpectedReturnValue($file, $line, 'label'))->toBe("sprintf('%s)', 'B5')");

            unlink($file);
        });
    });

    context('isStaticCall', function () {

        $lineOf = function (string $code): array {
            $tmpFile = tempnam(sys_get_temp_dir(), 'phpspec_test_');
            file_put_contents($tmpFile, "<?php\n" . $code . "\n");

            return [$tmpFile, 2];
        };

        it('tells a static call from an instance call', function () use ($lineOf) {
            [$static, $line] = $lineOf("expect(TaskList::empty())->toBeAnInstanceOf(TaskList::class);");
            [$instance] = $lineOf("expect(\$list->empty())->toBeTrue();");

            expect($this->analyser->isStaticCall($static, $line, 'empty'))->toBeTrue()
                ->and($this->analyser->isStaticCall($instance, $line, 'empty'))->toBeFalse();

            unlink($static);
            unlink($instance);
        });

        it('treats self and static calls as static', function () use ($lineOf) {
            [$self, $line] = $lineOf("return self::build(\$title);");
            [$lateStatic] = $lineOf("return static::build(\$title);");

            expect($this->analyser->isStaticCall($self, $line, 'build'))->toBeTrue()
                ->and($this->analyser->isStaticCall($lateStatic, $line, 'build'))->toBeTrue();

            unlink($self);
            unlink($lateStatic);
        });

        it('is not static when the file or the call is not there', function () use ($lineOf) {
            [$other, $line] = $lineOf("\$x = 42;");

            expect($this->analyser->isStaticCall('/nonexistent/file.php', 1, 'build'))->toBeFalse()
                ->and($this->analyser->isStaticCall($other, $line, 'build'))->toBeFalse();

            unlink($other);
        });
    });

    context('resolveVariableClass', function () {

        it('resolves variable from direct assignment', function () {
            $lines = [
                '$calc = new App\\Calculator();' . "\n",
                'expect($calc->add(1, 2))->toBe(3);' . "\n",
            ];

            $result = $this->analyser->resolveVariableClass($lines, 1, 'calc');
            expect($result)->toBe('App\\Calculator');
        });

        it('resolves variable from this() binding', function () {
            $lines = [
                "use App\\Calculator;\n",
                "describe(Calculator::class, function() {\n",
                "    this(\"calc\", fn() => new Calculator());\n",
                "    it(\"adds\", fn() => expect(\$this->calc->add(1,2))->toBe(3));\n",
            ];

            $result = $this->analyser->resolveVariableClass($lines, 3, 'calc');
            expect($result)->toBe('App\\Calculator');
        });

        it('resolves short name via use import from this()', function () {
            $lines = [
                "use Rafael\\Duarte;\n",
                "this(\"duarte\", fn() => new Duarte());\n",
                "expect(\$this->duarte->greet())->toBe(\"hi\");\n",
            ];

            $result = $this->analyser->resolveVariableClass($lines, 2, 'duarte');
            expect($result)->toBe('Rafael\\Duarte');
        });

        it('returns null when variable not found', function () {
            $lines = [
                'expect($unknown->foo())->toBe(1);' . "\n",
            ];

            $result = $this->analyser->resolveVariableClass($lines, 0, 'unknown');
            expect($result)->toBeNull();
        });
    });

    context('resolveUseImport', function () {

        it('resolves short name to FQCN via use statement', function () {
            $lines = [
                "use App\\Service\\Mailer;\n",
                "use App\\Model\\User;\n",
            ];

            expect($this->analyser->resolveUseImport($lines, 'Mailer'))->toBe('App\\Service\\Mailer')
                ->and($this->analyser->resolveUseImport($lines, 'User'))->toBe('App\\Model\\User');
        });

        it('returns short name when no use import found', function () {
            $lines = ["use Other\\Thing;\n"];

            expect($this->analyser->resolveUseImport($lines, 'NotImported'))->toBe('NotImported');
        });
    });

    context('extractExpectedReturnValue', function () {

        it('extracts toBe value from file', function () {
            // Create a temp file with a toBe assertion
            $tmpFile = tempnam(sys_get_temp_dir(), 'phpspec_test_');
            file_put_contents($tmpFile, "<?php\nexpect(\$calc->add(1, 2))->toBe(3);\n");

            $result = $this->analyser->extractExpectedReturnValue($tmpFile, 2, 'add');
            unlink($tmpFile);
            expect($result)->toBe('3');
        });

        it('returns null for non-existent file', function () {
            $result = $this->analyser->extractExpectedReturnValue('/nonexistent/file.php', 1, 'foo');
            expect($result)->toBeNull();
        });

        it('returns null when no toBe found', function () {
            $tmpFile = tempnam(sys_get_temp_dir(), 'phpspec_test_');
            file_put_contents($tmpFile, "<?php\nexpect(\$calc->add(1, 2))->toBeGreaterThan(0);\n");

            $result = $this->analyser->extractExpectedReturnValue($tmpFile, 2, 'add');
            unlink($tmpFile);
            expect($result)->toBeNull();
        });
    });

});
