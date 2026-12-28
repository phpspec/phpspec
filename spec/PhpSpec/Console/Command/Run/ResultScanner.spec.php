<?php

use PhpSpec\Console\Command\Run\ResultScanner;
use PhpSpec\Console\Command\Run\SourceAnalyser;
use PhpSpec\Result\SuiteResult;
use PhpSpec\Result\SpecificationResult;
use PhpSpec\Result\ExampleResult;
use PhpSpec\Result\FeatureResult;
use PhpSpec\Result\ScenarioResult;
use PhpSpec\Result\StepResult;
use PhpSpec\Result\MatchResult;
use PhpSpec\Result\ContextResult;
use PhpSpec\Specification\ExampleError;
use PhpSpec\StoryBDD\StepError;

interface ResultScannerTestInterface {
    public function doWork(): void;
}

describe(ResultScanner::class, function () {

    this('scanner', fn() => new ResultScanner(new SourceAnalyser()));

    context('collectMissingMockTypes', function () {

        it('collects missing mock type from error result', function () {
            $errorMsg = "Cannot create mock: class or interface 'App\\Service\\Mailer' does not exist. Make sure the class is autoloaded or the file is included.";
            $error = new ExampleError($errorMsg, new \RuntimeException($errorMsg));

            $example = new ExampleResult('test', [], isError: true);
            $example->setError($error);
            $spec = new SpecificationResult("spec", [$example]);
            $suite = new SuiteResult([$spec]);

            $result = $this->scanner->collectMissingMockTypes($suite);
            expect($result)->toHaveCount(1)
                ->and($result[0])->toBe('App\\Service\\Mailer');
        });

        it('returns empty array when no mock errors', function () {
            $example = new ExampleResult('test', []);
            $spec = new SpecificationResult("spec", [$example]);
            $suite = new SuiteResult([$spec]);

            $result = $this->scanner->collectMissingMockTypes($suite);
            expect($result)->toHaveCount(0);
        });

        it('recurses into nested context results', function () {
            $errorMsg = "Cannot create mock: class or interface 'App\\Foo' does not exist. Make sure the class is autoloaded or the file is included.";
            $error = new ExampleError($errorMsg, new \RuntimeException($errorMsg));

            $example = new ExampleResult('test', [], isError: true);
            $example->setError($error);
            $ctx = new ContextResult('ctx', [$example]);
            $spec = new SpecificationResult("spec", [$ctx]);
            $suite = new SuiteResult([$spec]);

            $result = $this->scanner->collectMissingMockTypes($suite);
            expect($result)->toHaveCount(1);
        });

        it('ignores non-mock errors', function () {
            $error = new ExampleError("some other error", new \RuntimeException("some other error"));

            $example = new ExampleResult('test', [], isError: true);
            $example->setError($error);
            $spec = new SpecificationResult("spec", [$example]);
            $suite = new SuiteResult([$spec]);

            $result = $this->scanner->collectMissingMockTypes($suite);
            expect($result)->toHaveCount(0);
        });
    });

    context('collectUndefinedClassMethods', function () {

        it('collects undefined class method errors', function () {
            $error = new ExampleError(
                "Call to undefined method App\\Calculator::add()",
                new \RuntimeException("Call to undefined method App\\Calculator::add()")
            );

            $example = new ExampleResult('test', [], isError: true);
            $example->setError($error);
            $spec = new SpecificationResult("spec", [$example]);
            $suite = new SuiteResult([$spec]);

            $result = $this->scanner->collectUndefinedClassMethods($suite);
            expect($result)->toHaveCount(1)
                ->and($result[0]['className'])->toBe('App\\Calculator')
                ->and($result[0]['methodName'])->toBe('add');
        });

        it('leaves a method undefined on an interface to the interface collector', function () {
            $error = new ExampleError(
                "Call to undefined method ResultScannerTestInterface::someMethod()",
                new \RuntimeException("Call to undefined method ResultScannerTestInterface::someMethod()")
            );

            $example = new ExampleResult('test', [], isError: true);
            $example->setError($error);
            $spec = new SpecificationResult("spec", [$example]);
            $suite = new SuiteResult([$spec]);

            $result = $this->scanner->collectUndefinedClassMethods($suite);
            expect($result)->toHaveCount(0);
        });

        it('recurses into nested results', function () {
            $error = new ExampleError(
                "Call to undefined method Foo::bar()",
                new \RuntimeException("Call to undefined method Foo::bar()")
            );

            $example = new ExampleResult('test', [], isError: true);
            $example->setError($error);
            $ctx = new ContextResult('ctx', [$example]);
            $spec = new SpecificationResult("spec", [$ctx]);
            $suite = new SuiteResult([$spec]);

            $result = $this->scanner->collectUndefinedClassMethods($suite);
            expect($result)->toHaveCount(1);
        });
    });

    context('collectUndefinedMockInterfaceMethods', function () {

        it('collects an undefined method on an interface, as a double of it reports the call', function () {
            $error = new ExampleError(
                "Call to undefined method ResultScannerTestInterface::newMethod()",
                new \RuntimeException("Call to undefined method ResultScannerTestInterface::newMethod()")
            );

            $example = new ExampleResult('test', [], isError: true);
            $example->setError($error);
            $spec = new SpecificationResult("spec", [$example]);
            $suite = new SuiteResult([$spec]);

            $result = $this->scanner->collectUndefinedMockInterfaceMethods($suite);
            expect($result)->toHaveCount(1)
                ->and($result[0]['className'])->toBe('ResultScannerTestInterface')
                ->and($result[0]['methodName'])->toBe('newMethod');
        });

        it('sites the call at the spec line the error came through, not in the double\'s generated code, so the arguments can be counted there', function () {
            $error = ExampleError::fromReport(
                'Call to undefined method ResultScannerTestInterface::newMethod()',
                'Error',
                "/vendor/phpspec/src/PhpSpec/Mock/Double.php(194) : eval()'d code",
                14,
                [['file' => '/project/spec/Pricing.spec.php', 'line' => 5, 'function' => '{closure}']],
            );
            $example = new ExampleResult('test', [], isError: true);
            $example->setError($error);

            $result = $this->scanner->collectUndefinedMockInterfaceMethods(new SuiteResult([new SpecificationResult('spec', [$example])]));

            expect($result[0]['file'])->toBe('/project/spec/Pricing.spec.php')
                ->and($result[0]['line'])->toBe(5);
        });

        it('leaves a method undefined on a class to the class collector', function () {
            $error = new ExampleError(
                "Call to undefined method SomeRegularClass::newMethod()",
                new \RuntimeException("Call to undefined method SomeRegularClass::newMethod()")
            );

            $example = new ExampleResult('test', [], isError: true);
            $example->setError($error);
            $spec = new SpecificationResult("spec", [$example]);
            $suite = new SuiteResult([$spec]);

            $result = $this->scanner->collectUndefinedMockInterfaceMethods($suite);
            expect($result)->toHaveCount(0);
        });

        it('recurses into nested results', function () {
            $example = new ExampleResult('test', []);
            $ctx = new ContextResult('ctx', [$example]);
            $spec = new SpecificationResult("spec", [$ctx]);
            $suite = new SuiteResult([$spec]);

            $result = $this->scanner->collectUndefinedMockInterfaceMethods($suite);
            expect($result)->toHaveCount(0);
        });

        it('skips a type that does not exist', function () {
            $error = new ExampleError(
                "Call to undefined method NonExistentType::someMethod()",
                new \RuntimeException("Call to undefined method NonExistentType::someMethod()")
            );

            $example = new ExampleResult('test', [], isError: true);
            $example->setError($error);
            $spec = new SpecificationResult("spec", [$example]);
            $suite = new SuiteResult([$spec]);

            $result = $this->scanner->collectUndefinedMockInterfaceMethods($suite);
            expect($result)->toHaveCount(0);
        });
    });

    context('collectUndefinedSteps', function () {

        it('collects undefined steps from feature results', function () {
            $steps = [
                new StepResult("Given a defined step", "passed"),
                new StepResult("When an undefined step", "undefined"),
                new StepResult("Then another undefined", "undefined"),
            ];
            $scenario = new ScenarioResult("Test", $steps);
            $feature = new FeatureResult("Feature", [$scenario], '/features/test.feature');
            $suite = new SuiteResult([$feature]);

            $result = $this->scanner->collectUndefinedSteps($suite);
            expect($result)->toHaveKey('/features/test.feature')
                ->and($result['/features/test.feature'])->toHaveCount(2)
                ->and($result['/features/test.feature'][0]['keyword'])->toBe('When')
                ->and($result['/features/test.feature'][0]['text'])->toBe('an undefined step');
        });

        it('notes the table or doc string an undefined step carries, read from its feature file', function () {
            $feature = sys_get_temp_dir() . '/phpspec_scanner_' . getmypid() . '.feature';
            file_put_contents($feature, "Feature: Menu\n  Scenario: Reading\n    Given the menu:\n      | item |\n      | tea  |\n    And the note:\n      \"\"\"\n      Closed\n      \"\"\"\n    When I read the menu\n");
            $scenario = new ScenarioResult('Reading', [
                new StepResult('Given the menu:', 'undefined'),
                new StepResult('And the note:', 'undefined'),
                new StepResult('When I read the menu', 'undefined'),
            ]);

            try {
                $steps = $this->scanner->collectUndefinedSteps(new SuiteResult([new FeatureResult('Menu', [$scenario], $feature)]))[$feature];
            } finally {
                unlink($feature);
            }

            expect($steps)->toBe([
                ['keyword' => 'Given', 'text' => 'the menu:', 'table' => true],
                ['keyword' => 'Given', 'text' => 'the note:', 'docString' => true],
                ['keyword' => 'When', 'text' => 'I read the menu'],
            ]);
        });

        it('returns empty array when no undefined steps', function () {
            $steps = [new StepResult("Given passed", "passed")];
            $scenario = new ScenarioResult("Test", $steps);
            $feature = new FeatureResult("Feature", [$scenario], '/features/test.feature');
            $suite = new SuiteResult([$feature]);

            $result = $this->scanner->collectUndefinedSteps($suite);
            expect($result)->toBe([]);
        });

        it('resolves And/But to the primary keyword of the step they follow', function () {
            $steps = [
                new StepResult("Given a precondition", "undefined"),
                new StepResult("And another precondition", "undefined"),
                new StepResult("When an action", "undefined"),
                new StepResult("But not another action", "undefined"),
                new StepResult("Then an outcome", "undefined"),
                new StepResult("And another outcome", "undefined"),
            ];
            $scenario = new ScenarioResult("Test", $steps);
            $feature = new FeatureResult("Feature", [$scenario], '/features/test.feature');

            $collected = $this->scanner->collectUndefinedSteps(new SuiteResult([$feature]));
            $keywords = array_column($collected['/features/test.feature'], 'keyword');

            expect($keywords)->toBe(['Given', 'Given', 'When', 'When', 'Then', 'Then']);
        });

        it('resolves an undefined And that follows a defined primary step', function () {
            $steps = [
                new StepResult("When a defined action", "passed"),
                new StepResult("And an undefined continuation", "undefined"),
            ];
            $scenario = new ScenarioResult("Test", $steps);
            $feature = new FeatureResult("Feature", [$scenario], '/features/test.feature');

            $collected = $this->scanner->collectUndefinedSteps(new SuiteResult([$feature]));

            expect($collected['/features/test.feature'])->toHaveCount(1)
                ->and($collected['/features/test.feature'][0]['keyword'])->toBe('When')
                ->and($collected['/features/test.feature'][0]['text'])->toBe('an undefined continuation');
        });
    });

    context('collectMissingStepClasses', function () {

        it('collects missing class names from step errors', function () {
            $step = new StepResult("Given step", "failure");
            $step->setError(new StepError('Class "App\\Service\\Mailer" not found', new \RuntimeException('Class "App\\Service\\Mailer" not found')));

            $scenario = new ScenarioResult("Test", [$step]);
            $feature = new FeatureResult("Feature", [$scenario]);
            $suite = new SuiteResult([$feature]);

            $result = $this->scanner->collectMissingStepClasses($suite);
            expect($result)->toHaveCount(1)
                ->and($result[0])->toBe('App\\Service\\Mailer');
        });

        it('returns empty when no class not found errors', function () {
            $step = new StepResult("Given step", "failure");
            $step->setError(new StepError('Some other error', new \RuntimeException('Some other error')));

            $scenario = new ScenarioResult("Test", [$step]);
            $feature = new FeatureResult("Feature", [$scenario]);
            $suite = new SuiteResult([$feature]);

            $result = $this->scanner->collectMissingStepClasses($suite);
            expect($result)->toBe([]);
        });
    });

    context('collectMissingSpecClasses', function () {

        it('keys each missing class to the class its spec describes', function () {
            $error = new ExampleError(
                'Class "App\\Coupon" not found',
                new \RuntimeException('Class "App\\Coupon" not found')
            );

            $example = new ExampleResult('applies a coupon', [], isError: true);
            $example->setError($error);
            $describe = new ContextResult('App\\Basket', [new ContextResult('when discounted', [$example])]);
            $suite = new SuiteResult([new SpecificationResult("Basket", [$describe])]);

            expect($this->scanner->collectMissingSpecClasses($suite))->toBe(['App\\Coupon' => 'App\\Basket']);
        });

        it('keys a missing class to itself when no describe block encloses the example', function () {
            $error = new ExampleError(
                'Class "App\\Service\\Mailer" not found',
                new \RuntimeException('Class "App\\Service\\Mailer" not found')
            );

            $example = new ExampleResult('test', [], isError: true);
            $example->setError($error);
            $spec = new SpecificationResult("spec", [$example]);
            $suite = new SuiteResult([$spec]);

            expect($this->scanner->collectMissingSpecClasses($suite))->toBe(['App\\Service\\Mailer' => 'App\\Service\\Mailer']);
        });

        it('deduplicates missing classes', function () {
            $error = new ExampleError(
                'Class "App\\Foo" not found',
                new \RuntimeException('Class "App\\Foo" not found')
            );

            $ex1 = new ExampleResult('test1', [], isError: true);
            $ex1->setError($error);
            $ex2 = new ExampleResult('test2', [], isError: true);
            $ex2->setError($error);
            $spec = new SpecificationResult("spec", [$ex1, $ex2]);
            $suite = new SuiteResult([$spec]);

            $result = $this->scanner->collectMissingSpecClasses($suite);
            expect($result)->toHaveCount(1);
        });

        it('returns empty when no class-not-found errors', function () {
            $example = new ExampleResult('test', []);
            $spec = new SpecificationResult("spec", [$example]);
            $suite = new SuiteResult([$spec]);

            $result = $this->scanner->collectMissingSpecClasses($suite);
            expect($result)->toBe([]);
        });

        it('recurses into nested results', function () {
            $error = new ExampleError(
                'Class "App\\Bar" not found',
                new \RuntimeException('Class "App\\Bar" not found')
            );

            $example = new ExampleResult('test', [], isError: true);
            $example->setError($error);
            $ctx = new ContextResult('ctx', [$example]);
            $spec = new SpecificationResult("spec", [$ctx]);
            $suite = new SuiteResult([$spec]);

            $result = $this->scanner->collectMissingSpecClasses($suite);
            expect($result)->toBe(['App\\Bar' => 'ctx']);
        });
    });

    context('collectFakeableMethods', function () {

        it('collects fakeable methods from failed results with fakeExpression', function () {
            // Create a temp file that has the right source pattern
            $tmpFile = tempnam(sys_get_temp_dir(), 'phpspec_test_');
            file_put_contents($tmpFile, implode("\n", [
                '<?php',
                '$calc = new App\\Calculator();',
                'expect($calc->add(1, 2))->toBe(3);',
            ]));

            $match = MatchResult::failed(3, null, 'Expected 3', $tmpFile, 3, 'return 3');
            $example = new ExampleResult('test', [$match]);
            $spec = new SpecificationResult("spec", [$example]);
            $suite = new SuiteResult([$spec]);

            $result = $this->scanner->collectFakeableMethods($suite);
            unlink($tmpFile);
            expect($result)->toHaveCount(1)
                ->and($result[0]['className'])->toBe('App\\Calculator')
                ->and($result[0]['methodName'])->toBe('add')
                ->and($result[0]['fakeExpression'])->toBe('return 3');
        });

        it('collects fakeable methods from $this->prop->method() pattern', function () {
            $tmpFile = tempnam(sys_get_temp_dir(), 'phpspec_test_');
            file_put_contents($tmpFile, implode("\n", [
                '<?php',
                'use App\\Calculator;',
                'this("calc", fn() => new Calculator());',
                'expect($this->calc->add(1, 2))->toBe(3);',
            ]));

            $match = MatchResult::failed(3, null, 'Expected 3', $tmpFile, 4, 'return 3');
            $example = new ExampleResult('test', [$match]);
            $spec = new SpecificationResult("spec", [$example]);
            $suite = new SuiteResult([$spec]);

            $result = $this->scanner->collectFakeableMethods($suite);
            unlink($tmpFile);
            expect($result)->toHaveCount(1)
                ->and($result[0]['className'])->toBe('App\\Calculator')
                ->and($result[0]['methodName'])->toBe('add');
        });

        it('collects a method called on a subject built inline, named by import or in full, in parentheses or not', function () {
            $tmpFile = tempnam(sys_get_temp_dir(), 'phpspec_test_');
            file_put_contents($tmpFile, implode("\n", [
                '<?php',
                'use App\\Greeter;',
                "expect((new Greeter('Ann'))->greet())->toBe('Hello');",
                "expect((new \\App\\Shouter(new Greeter()))->shout('a(b'))->toBe('HELLO');",
                "expect(\$greeter->hello()->twice())->toBe('Hello Hello');",
                "expect(new Greeter()->wave())->toBe('Hi');",
            ]));

            $suite = new SuiteResult([new SpecificationResult('spec', [new ExampleResult('test', [
                MatchResult::failed('Hello', null, 'Expected', $tmpFile, 3, "'Hello'"),
                MatchResult::failed('HELLO', null, 'Expected', $tmpFile, 4, "'HELLO'"),
                MatchResult::failed('Hello Hello', null, 'Expected', $tmpFile, 5, "'Hello Hello'"),
                MatchResult::failed('Hi', null, 'Expected', $tmpFile, 6, "'Hi'"),
            ])])]);

            $result = $this->scanner->collectFakeableMethods($suite);
            unlink($tmpFile);
            expect(array_map(fn(array $c) => [$c['className'], $c['methodName']], $result))->toBe([
                ['App\\Greeter', 'greet'],
                ['App\\Shouter', 'shout'],
                ['App\\Greeter', 'wave'],
            ]);
        });

        it('skips passed match results', function () {
            $match = MatchResult::failed(null, null, 'Failed', '/tmp/fake.php', 1);
            $example = new ExampleResult('test', [$match]);
            $spec = new SpecificationResult("spec", [$example]);
            $suite = new SuiteResult([$spec]);

            $result = $this->scanner->collectFakeableMethods($suite);
            expect($result)->toHaveCount(0);
        });

        it('recurses into nested results', function () {
            $example = new ExampleResult('test', []);
            $ctx = new ContextResult('ctx', [$example]);
            $spec = new SpecificationResult("spec", [$ctx]);
            $suite = new SuiteResult([$spec]);

            $result = $this->scanner->collectFakeableMethods($suite);
            expect($result)->toHaveCount(0);
        });

        it('skips when file does not exist', function () {
            $match = MatchResult::failed(42, null, 'Expected 42', '/nonexistent/file.php', 1, 'return 42');
            $example = new ExampleResult('test', [$match]);
            $spec = new SpecificationResult("spec", [$example]);
            $suite = new SuiteResult([$spec]);

            $result = $this->scanner->collectFakeableMethods($suite);
            expect($result)->toHaveCount(0);
        });
    });

});
