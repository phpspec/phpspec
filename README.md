# PhpSpec

[![Build status](https://github.com/phpspec/phpspec/actions/workflows/build.yml/badge.svg?branch=main)](https://github.com/phpspec/phpspec/actions/workflows/build.yml?query=branch%3Amain)
[![Total downloads](https://poser.pugx.org/phpspec/phpspec/downloads)](https://packagist.org/packages/phpspec/phpspec)
[![Latest stable version](https://poser.pugx.org/phpspec/phpspec/v/stable)](https://packagist.org/packages/phpspec/phpspec)
[![Latest unstable version](https://poser.pugx.org/phpspec/phpspec/v/unstable)](https://packagist.org/packages/phpspec/phpspec)
[![Software license](https://poser.pugx.org/phpspec/phpspec/license)](LICENSE)

Specification-oriented BDD framework for PHP 8.3+, inspired by RSpec and Jasmine.

## Installation

```bash
composer require phpspec/phpspec --dev
```

## Philosophy

PhpSpec 9.0 unifies Story BDD and Spec BDD in a single tool: no more juggling phpspec and Behat separately. Write Gherkin feature scenarios to clarify *what* you're building, then drop into specs to drive *how* it's built, class by class. With AI-powered pair programming (`pair`, `next`, `refactor`), the BDD cycle becomes the contract that keeps both human and AI-generated code honest. Read the full [Introduction](docs/introduction.md) for the vision behind 9.0.

## Quick Start

Generate a spec:

```bash
vendor/bin/phpspec describe App/Calculator
```

Write your spec in `spec/App/Calculator.spec.php`:

```php
<?php

use App\Calculator;

describe(Calculator::class, function () {
    this('calculator', fn () => new Calculator());

    it('adds two numbers', function () {
        expect($this->calculator->add(2, 3))->toBe(5);
    });

    it('subtracts two numbers', function () {
        expect($this->calculator->subtract(5, 3))->toBe(2);
    });
});
```

Run it:

```bash
vendor/bin/phpspec run
```

```
Once you spec, you never go back!

Spec: Calculator
  Calculator
    ✓ adds two numbers
    ✓ subtracts two numbers

1 spec
2 examples (2 passes)
Finished in 0.0042 seconds
```

## Features

- **Jasmine/RSpec-style DSL**: `describe`, `context`, `it`, `this`, `expect`
- **30+ built-in matchers**: `toBe`, `toBeTrue`, `toContain`, `toThrow`, `toMatch`, `toHaveProperty`, and more
- **Negation**: `expect($x)->not()->toBe($y)`
- **Custom matchers**: `addMatcher('toBePrime', fn ($n) => isPrime($n), 'Expected %s to be prime')`
- **Built-in mocking**: `mock()` with no external dependencies, automatic type-based double generation
- **Mock verification**: `toBeCalled()`, `toBeCalled()->once()`, `toHaveBeenCalled()`
- **Stubbing**: `allow($mock->method())->toReturn($value)`
- **Argument matchers**: `any()`, `type('string')`, `callback(fn ($x) => $x > 0)`
- **Type-hinted mock injection**: `it('test', function (Logger $logger) { ... })`
- **Lifecycle hooks**: `beforeEach`, `afterEach`, `beforeAll`, `afterAll`
- **Pending and focused**: `xit()`, `xdescribe()`, `pending()`, `fit()`, `fdescribe()`
- **Story BDD**: Gherkin `.feature` files with `given()`/`when()`/`then()` step definitions
- **Code generation**: specs, classes, interfaces, method stubs, step definitions
- **`--fake` mode**: auto-generates method bodies with hardcoded return values from specs
- **Multiple formatters**: pretty (default), dot, TAP, JUnit XML, HTML, agent JSON
- **Code coverage**: text, Clover XML, and HTML reports via PCOV, Xdebug or turbocov
- **Configuration**: `phpspec.yml` or `phpspec.json` with spec paths, autoload, formatter, bootstrap
- **CLI options**: `--stop-on-failure`, `--filter`, `--order=random`, `--seed`, `--profile`, `--bootstrap`, `-v`, `-q`

## CLI Usage

```bash
# Run all specs
vendor/bin/phpspec run

# Run a specific file or directory
vendor/bin/phpspec run spec/App/Calculator.spec.php

# Run with options
vendor/bin/phpspec run --stop-on-failure --format dot
vendor/bin/phpspec run --order random --seed 42
vendor/bin/phpspec run --filter Calculator
vendor/bin/phpspec run --profile

# Generate a spec
vendor/bin/phpspec describe App/Calculator
vendor/bin/phpspec describe App/Calculator -e add    # with example for "add" method

# Run features (Story BDD)
vendor/bin/phpspec run features/

# Code coverage
vendor/bin/phpspec run --coverage
vendor/bin/phpspec run --coverage-html coverage/
vendor/bin/phpspec run --coverage-clover clover.xml
vendor/bin/phpspec run --coverage-min 90
```

## Mocking

```php
describe(UserService::class, function () {
    it('returns user name', function (UserRepository $repo) {
        // Stub a return value
        allow($repo->find(1))->toReturn(['name' => 'Alice']);

        $service = new UserService($repo);
        expect($service->getDisplayName(1))->toBe('Alice');
    });

    it('logs activity', function (Logger $logger) {
        // Verify a method is called
        expect($logger->log('hello'))->toBeCalled();
        $logger->log('hello');
    });
});
```

## Story BDD

Write Gherkin features in `features/`:

```gherkin
Feature: Greeting
  Scenario: Say hello
    Given a greeting service
    When I greet "World"
    Then I should see "Hello, World!"
```

Define steps in `features/steps/steps.php`:

```php
<?php

given('a greeting service', function () {
    $this->greeter = new App\Greeter();
});

when('I greet {string}', function (string $name) {
    $this->result = $this->greeter->greet($name);
});

then('I should see {string}', function (string $expected) {
    expect($this->result)->toBe($expected);
});
```

Run features: `vendor/bin/phpspec run features/`

## Coming from phpspec 8.x

PhpSpec 9 is a rewrite with a new way of writing specs. A spec is a file of
`describe` and `it` closures, not an `ObjectBehavior` class, and the doubles
are PhpSpec's own, not Prophecy's. Specs written for 8.x do not run on 9, and
nothing converts them: they are rewritten, a spec at a time.

| phpspec 8 | phpspec 9 |
|---|---|
| `class CalculatorSpec extends ObjectBehavior` in `spec/App/CalculatorSpec.php` | `describe(Calculator::class, function () { ... })` in `spec/App/Calculator.spec.php` |
| `function it_adds_two_numbers()` | `it('adds two numbers', function () { ... })` |
| `function let()`, `$this->beConstructedWith(...)` | `this('calculator', fn () => new Calculator(...))`, `beforeEach()` |
| `$this->add(2, 3)->shouldReturn(5)` | `expect($this->calculator->add(2, 3))->toBe(5)` |
| `$this->shouldThrow(DivisionByZero::class)->during('divide', [1, 0])` | `expect(fn () => $this->calculator->divide(1, 0))->toThrow(DivisionByZero::class)` |
| `$repo->find(1)->willReturn($user)` | `allow($repo->find(1))->toReturn($user)` |
| `$logger->log('hello')->shouldBeCalled()` | `expect($logger->log('hello'))->toBeCalled()` |

The `api` command prints everything a spec can use, read off the code that
runs: every function and matcher with its signature, the mock and story
functions, and when each expectation is judged.

```bash
vendor/bin/phpspec api                   # as prose
vendor/bin/phpspec api --format=agent    # as JSON, for a coding agent doing the rewrite
```

To stay on 8.x, which runs on its own branch until November 2027:

```bash
composer require phpspec/phpspec:^8.4 --dev
```

## Documentation

See the [docs/](docs/) directory for detailed documentation:

0. [Introduction](docs/introduction.md): Philosophy, BDD cycle, what's new in 9.0
1. [Getting Started](docs/getting-started.md): Installation, first spec
2. [Writing Specs](docs/writing-specs.md): DSL functions, hooks, pending/focused
3. [Matchers](docs/matchers.md): All 30+ matchers
4. [Mocking](docs/mocking.md): Test doubles, stubbing, verification
5. [Hooks](docs/hooks.md): Lifecycle hooks
6. [Story BDD](docs/story-bdd.md): Gherkin features and step definitions
7. [Code Generation](docs/code-generation.md): Spec, class, interface, method stub generation
8. [CLI Reference](docs/cli.md): Commands and options
9. [Configuration](docs/configuration.md): config file reference
10. [Architecture](docs/architecture.md): Internal design
11. [Roadmap](docs/roadmap.md): Status and planned features

## Contributing

Contributions are welcome, and PhpSpec 9 is where they count most: new
features, fixes and documentation all go to the `main` branch. See
[CONTRIBUTING.md](CONTRIBUTING.md) for how.

PhpSpec 8.x is maintained on the `8.x` branch until November 2027: bug fixes,
dependency upgrades and security fixes.

## License

MIT License. See [LICENSE](LICENSE) for details.
