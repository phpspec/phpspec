<?php

/*
 * This file is part of PhpSpec, A php toolset to drive emergent
 * design by specification.
 *
 * (c) Marcello Duarte <marcello.duarte@gmail.com>
 * (c) Konstantin Kudryashov <ever.zet@gmail.com>
 * (c) Ciaran McNulty <ciaran@ciaranmcnulty.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PhpSpec\Specification;

use BadMethodCallException;
use Closure;
use Countable;
use InvalidArgumentException;
use PhpSpec\Browser\Response;
use PhpSpec\Mock\Expectation as MockExpectation;
use PhpSpec\Mock\MatchableDouble;
use PhpSpec\ObjectName;
use Psr\Http\Message\ResponseInterface;
use ReflectionClass;
use ReflectionObject;
use Throwable;
use Traversable;

/**
 * Fluent assertion API returned by expect(). Provides built-in matchers (toBe, toContain, etc.)
 * and supports custom matchers via addMatcher(). Negation is handled by the not() method.
 */
class Expectation
{
    use ConjunctionTrait;

    /**
     * What a matcher states when it has no target at all: a predicate decides
     * for itself and can only report the subject it decided about. Said out
     * loud, because a silent null reads as "it expected null".
     */
    public const NO_TARGET = 'N/A';

    /** What a callable that was meant to throw reports having done instead. */
    public const NOTHING_THROWN = 'No exception';

    /** @var bool whether the next matcher should invert its result */
    protected bool $negated = false;

    /** @var array<string, array{matcher: Closure, message: string|Closure}> registered custom matchers */
    private static array $customMatchers = [];

    /**
     * Registers a custom matcher globally available to all expectations.
     *
     * @param string $name matcher name (e.g. 'toBePositive')
     * @param Closure $matcher callback receiving (subject, ...args) returning bool
     * @param string|Closure $message failure message template with %s placeholders, or a closure(subject, ...args) returning string
     * @return void
     */
    public static function addMatcher(string $name, Closure $matcher, string|Closure $message): void
    {
        self::$customMatchers[$name] = ['matcher' => $matcher, 'message' => $message];
    }

    /**
     * Dispatches custom matchers or throws BadMethodCallException with typo suggestions.
     *
     * @param string $name matcher name
     * @param array<mixed> $arguments matcher arguments
     * @return static
     * @throws BadMethodCallException if no matcher matches the name
     */
    public function __call(string $name, array $arguments): static
    {
        if (isset(self::$customMatchers[$name])) {
            $custom = self::$customMatchers[$name];
            $message = $custom['message'];
            if ($message instanceof Closure) {
                $message = $message($this->subject, ...$arguments);
            }
            // A custom matcher's first argument is its target; one that takes
            // none decides for itself and has none to report.
            return $this->match(
                fn($expected) => ($custom['matcher'])($expected, ...$arguments),
                $message,
                $this->subject,
                ...($arguments !== [] ? $arguments : [self::NO_TARGET, ['__implied' => true]]),
            );
        }

        // Predicate matchers: toBe<X> → is<X>(), toHave<X> → has<X>()
        if (is_object($this->subject)) {
            $method = null;
            $prefix = null;
            if (str_starts_with($name, 'toBe') && strlen($name) > 4 && ctype_upper($name[4])) {
                $method = 'is' . substr($name, 4);
                $prefix = 'be';
            } elseif (str_starts_with($name, 'toHave') && strlen($name) > 6 && ctype_upper($name[6])) {
                $method = 'has' . substr($name, 6);
                $prefix = 'have';
            }
            if ($method !== null && method_exists($this->subject, $method) && is_callable([$this->subject, $method])) {
                $humanized = strtolower(ltrim((string) preg_replace('/[A-Z]/', ' $0', substr($name, $prefix === 'be' ? 4 : 6))));
                return $this->match(
                    fn($expected) => (bool) $expected->$method(...$arguments),
                    "Expected %s to {$prefix} {$humanized}",
                    $this->subject,
                    self::NO_TARGET,
                    ['__implied' => true],
                );
            }
        }

        $available = array_merge(
            ['toBe', 'toBeLike', 'toHaveCount', 'toBeAnInstanceOf', 'toBeTrue', 'toBeFalse',
                'toBeNull', 'toBeEmpty', 'toContain', 'toMatch', 'toBeGreaterThan', 'toBeLessThan',
                'toHaveKey', 'toStartWith', 'toEndWith', 'toHaveProperty', 'toBeCallable',
                'toBeOfType', 'toBeGreaterThanOrEqualTo', 'toBeLessThanOrEqualTo', 'toBeBetween',
                'toBeTruthy', 'toBeFalsy', 'toBeCloseTo', 'toHaveLength', 'toContainEqual',
                'toRespondTo', 'toSatisfy', 'toBeOk', 'toBeBad', 'toHaveStatus', 'toHavePath',
                'toHaveHeader', 'toRedirectTo', 'toThrow'],
            array_keys(self::$customMatchers),
        );
        $suggestions = array_filter($available, fn($m) => levenshtein($name, $m) <= 3);
        $hint = !empty($suggestions) ? ' Did you mean: ' . implode(', ', $suggestions) . '?' : '';
        throw new BadMethodCallException("Unknown matcher: {$name}.{$hint}");
    }

    /**
     * @param mixed $subject value being asserted against
     * @param string $file source file where expect() was called
     * @param int $line source line where expect() was called
     * @param EventfulExpectation|null $eventCreator bridge to the event system
     */
    public function __construct(
        private readonly mixed $subject,
        string $file,
        int $line,
        private ?EventfulExpectation $eventCreator = null,
    ) {
        $this->eventCreator = $eventCreator ?? new EventfulExpectation($subject, $file, $line);
    }

    /**
     * The expectation about a subject, stated at a line of a spec. A doubled
     * call gets the one that stubs and verifies calls, which judges what the
     * call returned when a stub gave it a value.
     *
     * @param mixed $subject value or doubled call the expectation is about
     * @param string $file the spec file it is stated in
     * @param int $line the line it is stated on
     */
    public static function about(mixed $subject, string $file, int $line): self
    {
        if ($subject instanceof MatchableDouble) {
            MockExpectation::$lastDouble = null;
            MockExpectation::$lastMockReturn = null;
            MockExpectation::$lastCallForAllow = null;

            return new MockExpectation($subject, $file, $line);
        }

        if (MockExpectation::$lastDouble !== null) {
            $lastDouble = MockExpectation::$lastDouble;
            $lastReturn = MockExpectation::$lastMockReturn;
            MockExpectation::$lastDouble = null;
            MockExpectation::$lastMockReturn = null;
            MockExpectation::$lastCallForAllow = null;

            if ($subject === $lastReturn) {
                return new MockExpectation($lastDouble, $file, $line, $subject);
            }
        }

        return new self($subject, $file, $line);
    }

    /**
     * Returns a negated clone of this expectation. The next matcher will invert its result.
     *
     * @return static negated expectation
     */
    public function not(): static
    {
        $negated = clone $this;
        $negated->negated = true;
        return $negated;
    }

    /**
     * Asserts strict identity (===) between the subject and the expected value.
     *
     * @return static
     */
    public function toBe(mixed $expected): static
    {
        return $this->match(
            fn($subject) => $expected === $subject,
            'Expected %s to be %s',
            $this->subject,
            $expected,
            ['__fake' => self::exportValue($expected)],
        );
    }

    /**
     * Asserts loose equality (==) between the subject and the expected value.
     *
     * @return static
     */
    public function toBeLike(mixed $expected): static
    {
        return $this->match(
            fn($subject) => $expected == $subject,
            'Expected %s to be %s',
            $this->subject,
            $expected,
            ['__fake' => self::exportValue($expected)],
        );
    }

    /**
     * Asserts that the subject (array/countable) has the given count.
     *
     * @return static
     */
    public function toHaveCount(int $count): static
    {
        return $this->match(
            fn($subject) => $count === count($subject),
            'Expected %s to have count %s',
            $this->subject,
            $count,
            ['__fake' => 'array_fill(0, ' . $count . ', null)'],
        );
    }

    /**
     * Asserts that the subject is an instance of the given class or interface.
     *
     * @param string $class fully qualified class name
     * @return static
     */
    public function toBeAnInstanceOf(string $class): static
    {
        return $this->match(
            fn($subject) => $subject instanceof $class,
            'Expected %s to be an instance of %s',
            $this->subject,
            $class,
            ['__fake' => 'new \\' . ltrim($class, '\\') . '()'],
        );
    }

    /**
     * Asserts that the subject is strictly true.
     *
     * @return static
     */
    public function toBeTrue(): static
    {
        return $this->match(
            fn($expected) => $expected === true,
            'Expected %s to be true',
            $this->subject,
            true,
            ['__fake' => 'true', '__implied' => true],
        );
    }

    /**
     * Asserts that the subject is strictly false.
     *
     * @return static
     */
    public function toBeFalse(): static
    {
        return $this->match(
            fn($expected) => $expected === false,
            'Expected %s to be false',
            $this->subject,
            false,
            ['__fake' => 'false', '__implied' => true],
        );
    }

    /**
     * Asserts that the subject is null.
     *
     * @return static
     */
    public function toBeNull(): static
    {
        return $this->match(
            fn($expected) => $expected === null,
            'Expected %s to be null',
            $this->subject,
            null,
            ['__fake' => 'null', '__implied' => true],
        );
    }

    /**
     * Asserts that the subject holds nothing: a string of no characters, an
     * array or a Countable of no elements, or null. A number or a boolean is
     * empty as PHP's empty() has it, at zero or false. An iterator that is not
     * Countable is refused: only advancing it would tell, and an iterator
     * advanced is not the one the caller handed over.
     *
     * @return static
     * @throws InvalidArgumentException when the subject is an iterator that cannot be counted
     */
    public function toBeEmpty(): static
    {
        if ($this->subject instanceof Traversable && !$this->subject instanceof Countable) {
            throw new InvalidArgumentException(sprintf('toBeEmpty() cannot tell whether "%s" holds anything without advancing it: it takes a string, an array, a Countable or null.', get_debug_type($this->subject)));
        }

        return $this->match(
            fn($subject) => self::holdsNothing($subject),
            'Expected %s to be empty',
            $this->subject,
            self::emptyLike($this->subject),
            ['__fake' => '[]', '__implied' => true],
        );
    }

    /**
     * Asserts that the subject contains the given value (in_array for arrays, str_contains for strings).
     *
     * @param mixed $needle element or substring to find
     * @return static
     */
    public function toContain(mixed $needle): static
    {
        $fake = is_string($needle) ? self::exportValue($needle) : '[' . self::exportValue($needle) . ']';

        return $this->match(
            fn($subject) => is_array($subject) ? in_array($needle, $subject, true) : str_contains($subject, $needle),
            'Expected %s to contain %s',
            $this->subject,
            $needle,
            ['__fake' => $fake],
        );
    }

    /**
     * Asserts that the subject string matches the given regular expression.
     *
     * @param string $pattern PCRE pattern
     * @return static
     */
    public function toMatch(string $pattern): static
    {
        return $this->match(
            fn($expected) => preg_match($pattern, $expected) === 1,
            'Expected %s to match %s',
            $this->subject,
            $pattern,
        );
    }

    /**
     * Asserts that the subject is greater than the given value.
     *
     * @param mixed $value comparison threshold
     * @return static
     */
    public function toBeGreaterThan(mixed $value): static
    {
        return $this->match(
            fn($expected) => $expected > $value,
            'Expected %s to be greater than %s',
            $this->subject,
            $value,
            ['__fake' => self::exportValue(is_numeric($value) ? $value + 1 : $value)],
        );
    }

    /**
     * Asserts that the subject is less than the given value.
     *
     * @param mixed $value comparison threshold
     * @return static
     */
    public function toBeLessThan(mixed $value): static
    {
        return $this->match(
            fn($expected) => $expected < $value,
            'Expected %s to be less than %s',
            $this->subject,
            $value,
            ['__fake' => self::exportValue(is_numeric($value) ? $value - 1 : $value)],
        );
    }

    /**
     * Asserts that the subject array has the given key.
     *
     * @param string|int $key array key to check
     * @return static
     */
    public function toHaveKey(string|int $key): static
    {
        return $this->match(
            fn($subject) => is_array($subject) && array_key_exists($key, $subject),
            'Expected %s to have key %s',
            $this->subject,
            $key,
            ['__fake' => '[' . self::exportValue($key) . ' => null]'],
        );
    }

    /**
     * Asserts that the subject string starts with the given prefix.
     *
     * @param string $prefix expected beginning of the string
     * @return static
     */
    public function toStartWith(string $prefix): static
    {
        return $this->match(
            fn($expected) => str_starts_with($expected, $prefix),
            'Expected %s to start with %s',
            $this->subject,
            $prefix,
            ['__fake' => self::exportValue($prefix)],
        );
    }

    /**
     * Asserts that the subject string ends with the given suffix.
     *
     * @param string $suffix expected ending of the string
     * @return static
     */
    public function toEndWith(string $suffix): static
    {
        return $this->match(
            fn($expected) => str_ends_with($expected, $suffix),
            'Expected %s to end with %s',
            $this->subject,
            $suffix,
            ['__fake' => self::exportValue($suffix)],
        );
    }

    /**
     * Asserts that the subject object has the given public property: declared
     * or added, set or not yet.
     *
     * @param string $property property name
     * @return static
     */
    public function toHaveProperty(string $property): static
    {
        return $this->match(
            fn($subject) => self::hasPublicProperty($subject, $property),
            'Expected %s to have property %s',
            $this->subject,
            $property,
        );
    }

    /**
     * Asserts that the subject is callable.
     *
     * @return static
     */
    public function toBeCallable(): static
    {
        return $this->match(
            fn($expected) => is_callable($expected),
            'Expected %s to be callable',
            $this->subject,
            'callable',
            ['__fake' => 'function () {}', '__implied' => true],
        );
    }

    /**
     * Asserts that the subject matches the given type (via get_debug_type or instanceof).
     *
     * @param string $type type name (e.g. 'string', 'int', or a class name)
     * @return static
     */
    public function toBeOfType(string $type): static
    {
        $fakeMap = ['string' => "''", 'int' => '0', 'float' => '0.0', 'bool' => 'false', 'array' => '[]', 'null' => 'null'];
        $fake = $fakeMap[$type] ?? "new \\{$type}()";
        return $this->match(
            fn($expected) => get_debug_type($expected) === $type || ($expected instanceof $type),
            'Expected %s to be of type %s',
            $this->subject,
            $type,
            ['__fake' => $fake],
        );
    }

    /**
     * Asserts that the subject is greater than or equal to the given value.
     *
     * @param mixed $value comparison threshold
     * @return static
     */
    public function toBeGreaterThanOrEqualTo(mixed $value): static
    {
        return $this->match(
            fn($expected) => $expected >= $value,
            'Expected %s to be greater than or equal to %s',
            $this->subject,
            $value,
            ['__fake' => self::exportValue($value)],
        );
    }

    /**
     * Asserts that the subject is less than or equal to the given value.
     *
     * @param mixed $value comparison threshold
     * @return static
     */
    public function toBeLessThanOrEqualTo(mixed $value): static
    {
        return $this->match(
            fn($expected) => $expected <= $value,
            'Expected %s to be less than or equal to %s',
            $this->subject,
            $value,
            ['__fake' => self::exportValue($value)],
        );
    }

    /**
     * Asserts that the subject is between min and max (inclusive).
     *
     * @param mixed $min lower bound
     * @param mixed $max upper bound
     * @return static
     */
    public function toBeBetween(mixed $min, mixed $max): static
    {
        return $this->match(
            fn($expected) => $expected >= $min && $expected <= $max,
            'Expected %s to be between %s and %s',
            $this->subject,
            $min,
            $max,
            ['__fake' => self::exportValue($min)],
        );
    }

    /**
     * Asserts that the subject is truthy (loosely true).
     *
     * @return static
     */
    public function toBeTruthy(): static
    {
        return $this->match(
            fn($expected) => (bool) $expected === true,
            'Expected %s to be truthy',
            $this->subject,
            'truthy',
            ['__fake' => 'true', '__implied' => true],
        );
    }

    /**
     * Asserts that the subject is falsy (loosely false).
     *
     * @return static
     */
    public function toBeFalsy(): static
    {
        return $this->match(
            fn($expected) => (bool) $expected === false,
            'Expected %s to be falsy',
            $this->subject,
            'falsy',
            ['__fake' => 'false', '__implied' => true],
        );
    }

    /**
     * Asserts that the subject is close to the given value within a delta.
     *
     * @param float $value expected value
     * @param float $delta maximum allowed difference
     * @return static
     */
    public function toBeCloseTo(float $value, float $delta = 0.00001): static
    {
        return $this->match(
            fn($expected) => abs($expected - $value) <= $delta,
            'Expected %s to be close to %s (delta %s)',
            $this->subject,
            $value,
            $delta,
            ['__fake' => self::exportValue($value)],
        );
    }

    /**
     * Asserts that the subject string or array has the given length.
     *
     * @param int $length expected length
     * @return static
     */
    public function toHaveLength(int $length): static
    {
        return $this->match(
            fn($expected) => is_string($expected) ? strlen($expected) === $length : count($expected) === $length,
            // The subject alone leaves the reader counting: an array of one array
            // prints as "[array(2)]", which reads like a length of 2. The length
            // asserted on is the one thing the message must state outright.
            'Expected %s to have length %s, has %s',
            $this->subject,
            $length,
            self::lengthOf($this->subject),
            ['__fake' => is_string($this->subject) ? "str_repeat('x', {$length})" : "array_fill(0, {$length}, null)"],
        );
    }

    /**
     * Asserts that the subject array contains an element loosely equal to the value.
     *
     * @param mixed $value value to search for (loose comparison)
     * @return static
     */
    public function toContainEqual(mixed $value): static
    {
        return $this->match(
            fn($expected) => is_array($expected) && in_array($value, $expected),
            'Expected %s to contain equal %s',
            $this->subject,
            $value,
        );
    }

    /**
     * Asserts that the given method can be called on the subject from outside
     * it: a public method, or any name when the object has __call().
     *
     * @param string $method method name
     * @return static
     */
    public function toRespondTo(string $method): static
    {
        return $this->match(
            fn($subject) => is_object($subject) && is_callable([$subject, $method]),
            'Expected %s to respond to %s',
            $this->subject,
            $method,
        );
    }

    /**
     * Asserts that the subject satisfies a custom predicate.
     *
     * @param callable $predicate callback receiving the subject, returning bool
     * @return static
     */
    public function toSatisfy(callable $predicate): static
    {
        return $this->match(
            fn($expected) => $predicate($expected),
            'Expected %s to satisfy predicate',
            $this->subject,
            self::NO_TARGET,
            ['__implied' => true],
        );
    }

    /**
     * Asserts that the subject response has status 200.
     * Works with Browser\Response and PSR-7 ResponseInterface.
     *
     * @return static
     */
    public function toBeOk(): static
    {
        $data = self::extractResponseData($this->subject);
        return $this->match(
            fn($expected) => ($d = self::extractResponseData($expected)) !== null && $d['status'] === 200,
            'Expected response to be OK (200), got %s',
            $data['status'] ?? 'non-Response',
            ['__implied' => true, '__expected' => 200, '__actual' => fn() => $data['status'] ?? 'No response'],
        );
    }

    /**
     * Asserts that the subject response has status 400.
     * Works with Browser\Response and PSR-7 ResponseInterface.
     *
     * @return static
     */
    public function toBeBad(): static
    {
        $data = self::extractResponseData($this->subject);
        return $this->match(
            fn($expected) => ($d = self::extractResponseData($expected)) !== null && $d['status'] === 400,
            'Expected response to be Bad Request (400), got %s',
            $data['status'] ?? 'non-Response',
            ['__implied' => true, '__expected' => 400, '__actual' => fn() => $data['status'] ?? 'No response'],
        );
    }

    /**
     * Asserts that the subject response has the given HTTP status code.
     * Works with Browser\Response and PSR-7 ResponseInterface.
     *
     * @param int $code expected HTTP status code
     * @return static
     */
    public function toHaveStatus(int $code): static
    {
        $data = self::extractResponseData($this->subject);
        return $this->match(
            fn($expected) => ($d = self::extractResponseData($expected)) !== null && $d['status'] === $code,
            'Expected response status %s, got %s',
            $code,
            $data['status'] ?? 'non-Response',
            ['__expected' => $code, '__actual' => fn() => $data['status'] ?? 'No response'],
        );
    }

    /**
     * Asserts that a dot-notation path in the response JSON body equals the expected value.
     * Works with Browser\Response and PSR-7 ResponseInterface.
     *
     * @param string $path dot-notation path (e.g. 'data.user.name')
     * @param mixed $expected expected value at that path
     * @return static
     */
    public function toHavePath(string $path, mixed $expected): static
    {
        return $this->match(
            function ($subject) use ($path, $expected) {
                $data = self::extractResponseData($subject);
                if ($data === null) {
                    return false;
                }
                $current = $data['json'];
                foreach (explode('.', $path) as $segment) {
                    if (!is_array($current) || !array_key_exists($segment, $current)) {
                        return false;
                    }
                    $current = $current[$segment];
                }
                return $current === $expected;
            },
            'Expected JSON path "%s" to be %s',
            $path,
            $expected,
        );
    }

    /**
     * Asserts that the subject response has a given header, optionally matching a value.
     * The name is found in any case, as HTTP names are. Works with Browser\Response
     * and PSR-7 ResponseInterface.
     *
     * @param string $name header name (e.g. 'Content-Type')
     * @param string|null $value expected header value (null = just check existence)
     * @return static
     */
    public function toHaveHeader(string $name, ?string $value = null): static
    {
        $key = strtolower($name);
        $data = self::extractResponseData($this->subject);
        $actual = $data['headers'][$key] ?? null;
        return $this->match(
            function ($expected) use ($key, $value) {
                $d = self::extractResponseData($expected);
                if ($d === null || !array_key_exists($key, $d['headers'])) {
                    return false;
                }
                if ($value !== null && $d['headers'][$key] !== $value) {
                    return false;
                }
                return true;
            },
            $value !== null
                ? 'Expected header %s to be %s, got %s'
                : 'Expected response to have header %s',
            $name,
            ...($value !== null ? [$value, $actual ?? 'missing'] : []),
        );
    }

    /**
     * Asserts that the subject response is a redirect (3xx) to the given URL.
     * Checks the Location header against the expected path.
     * Works with Browser\Response and PSR-7 ResponseInterface.
     *
     * @param string $url expected redirect URL or path
     * @return static
     */
    public function toRedirectTo(string $url): static
    {
        $data = self::extractResponseData($this->subject);
        return $this->match(
            function ($expected) use ($url) {
                $d = self::extractResponseData($expected);
                if ($d === null) {
                    return false;
                }
                $status = $d['status'];
                if ($status < 300 || $status >= 400) {
                    return false;
                }
                $location = $d['headers']['location'] ?? null;
                return $location === $url;
            },
            'Expected redirect to %s, got %s (status %s)',
            $url,
            $data['headers']['location'] ?? 'no Location header',
            $data['status'] ?? 'non-Response',
            ['__expected' => $url, '__actual' => fn() => $data['headers']['location'] ?? 'No Location header'],
        );
    }

    /**
     * Asserts that invoking the subject callable throws the specified exception.
     * An exception given stands for its class and its message.
     *
     * @param string|Throwable $exception the exception class, or an exception standing for its class and message
     * @param string|null $message expected exception message (exact match), after a class name
     * @return static
     */
    public function toThrow(string|Throwable $exception = '', ?string $message = null): static
    {
        if ($exception instanceof Throwable) {
            if ($message !== null) {
                throw new InvalidArgumentException('toThrow() takes the message inside the exception it is given, or after a class name, not both.');
            }

            return $this->toThrow($exception::class, $exception->getMessage());
        }

        // The subject is the operation under test, so it runs here, where the
        // expectation is written, and what follows in the example sees what it
        // did. Only the verdict waits for the end of the example. The reader
        // is then shown what was asked for against what happened: the
        // exception it threw, or the sentence for having thrown none. A
        // double's stub withholds its exception from a call the spec makes
        // itself, which is how a spec writes that call again; here the spec
        // asks whether it throws, so what was withheld is what it threw.
        $outcome = self::NOTHING_THROWN;
        MockExpectation::$withheld = null;

        try {
            ($this->subject)();
        } catch (Throwable $e) {
            $outcome = $e;
        }

        $outcome = MockExpectation::$withheld ?? $outcome;
        MockExpectation::$withheld = null;

        return $this->match(
            fn() => $outcome instanceof Throwable
                && ($exception === '' || $outcome instanceof $exception)
                && ($message === null || $outcome->getMessage() === $message),
            $exception === '' ? 'Expected callable to throw' : 'Expected callable to throw %s',
            $exception === '' ? '' : ObjectName::named($exception, $message),
            // Whatever it was asked for, or nothing at all when it was asked
            // only to throw.
            $exception === '' ? self::NO_TARGET : ObjectName::named($exception, $message),
            ['__implied' => $exception === '', '__actual' => fn() => $outcome],
        );
    }

    /**
     * Evaluates a matcher against the subject, handling negation and dispatching
     * the match event through EventfulExpectation.
     *
     * The first value is the subject and the second is what the matcher wanted,
     * which is reported as the failure's `expected` whether or not the message
     * has a placeholder for it. A matcher that names its target only in prose
     * ("to be true") therefore still states it as a value, so a reader is never
     * told a failure expected null when it expected true.
     *
     * @param Closure $match callback receiving the subject, returning bool
     * @param mixed ...$message format string followed by values, optionally ending with a fake expression array
     */
    private function match($match, ...$message): static
    {
        // The matcher name is the public method that called this chokepoint
        // (e.g. toBe); __call-based custom/predicate matchers stay anonymous.
        $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? null;
        $matcher = $caller !== null && !in_array($caller, ['__call', 'match'], true) ? $caller : null;
        $negated = $this->negated;

        $fakeExpression = null;
        // A matcher whose target is implied by its own name ("to be true") states
        // the value anyway, so a report can name both sides, but says it is
        // implied so a view does not read back "to be true: true".
        $implied = false;
        // What to report as the actual, for a matcher whose subject is not the
        // interesting half: toThrow is handed a callable and the reader wants
        // the exception it threw, which is only known once it has run, so the
        // marker is a closure resolved after the matcher decides.
        $actual = null;
        // What to report as the expected, for a matcher whose message needs its
        // values in an order the report does not share: "Expected status %s, got
        // %s" wants the target first, and taking the report's target from the
        // second value would report the status it got as the one it wanted.
        $expects = null;
        // Extract the markers if the last argument is the marker array
        $markers = !empty($message) && is_array(end($message)) ? end($message) : [];
        $known = ['__fake', '__implied', '__actual', '__expected'];
        if (array_intersect($known, array_keys($markers)) !== []) {
            array_pop($message);
            $fakeExpression = $markers['__fake'] ?? null;
            $implied = (bool) ($markers['__implied'] ?? false);
            $actual = $markers['__actual'] ?? null;
            $expects = array_key_exists('__expected', $markers) ? [$markers['__expected']] : null;
        }

        if ($this->negated) {
            $originalMatch = $match;
            $match = fn($expected) => !$originalMatch($expected);
            if (is_string($message[0])) {
                $message[0] = (string) preg_replace('/ to /', ' not to ', $message[0], 1);
            }
            $fakeExpression = null; // negated matchers don't produce fakes
        }
        $this->eventCreator?->createMatchEvent($match, $message[0], $fakeExpression, $matcher, $negated, $implied, $actual, $expects, ...array_slice($message, 1));
        return $this;
    }

    /**
     * Replaces %s placeholders in the message with formatted value representations.
     *
     * @param string $message template with %s placeholders
     * @param mixed ...$values values to substitute
     * @return string formatted message
     */
    public static function formatMessage(string $message, mixed ...$values): string
    {
        foreach ($values as $value) {
            $message = match (gettype($value)) {
                'object' => self::replaceOne('%s', ObjectName::of($value), $message),
                'string' => self::replaceOne('%s', '"' . self::clip($value) . '"', $message),
                'boolean' => self::replaceOne('%s', $value ? 'true' : 'false', $message),
                'array' => self::replaceOne('%s', self::formatArray($value), $message),
                'NULL' => self::replaceOne('%s', 'null', $message),
                'double' => self::replaceOne('%s', self::formatFloat($value), $message),
                default => self::replaceOne('%s', (string) $value, $message)
            };
        }
        return $message;
    }

    /**
     * A float as a failure message must show it: keeping the fraction, so a
     * strict comparison that failed on type alone does not read as a tautology
     * ("Expected 90 to be 90"), and at full precision, so the one that failed on
     * a rounding tail says so instead of tidying itself up to 0.3.
     */
    private static function formatFloat(float $value): string
    {
        return is_finite($value) ? var_export($value, true) : (string) $value;
    }

    /**
     * How long a subject is in the terms toHaveLength asserts on: characters for
     * a string, elements for anything countable, and "no length" for a subject
     * that has none (the matcher fails it either way, and the message says why).
     */
    private static function lengthOf(mixed $subject): int|string
    {
        return match (true) {
            is_string($subject) => strlen($subject),
            is_countable($subject) => count($subject),
            default => 'no length',
        };
    }

    /**
     * A string as the failure headline shows it: short single-line values
     * verbatim, anything multiline or overlong clipped to a first-line
     * excerpt. The full values ride the expected/actual detail, so the
     * headline never repeats a wall of captured output.
     */
    private static function clip(string $value): string
    {
        $firstLine = strtok(ltrim($value), "\n");
        $excerpt = $firstLine === false ? '' : trim($firstLine);

        if ($excerpt === $value && mb_strlen($excerpt) <= 60) {
            return $value;
        }

        if (mb_strlen($excerpt) > 60) {
            $excerpt = mb_substr($excerpt, 0, 59);
        }

        return $excerpt . '…';
    }

    /**
     * Renders an array for a failure message, element-safe: objects appear as
     * Class#id and nested arrays by size, so a failing expectation on a list
     * of objects reports the failure instead of crashing the formatter.
     *
     * @param array<array-key, mixed> $value
     */
    private static function formatArray(array $value): string
    {
        $parts = array_map(static fn(mixed $item): string => match (gettype($item)) {
            'object' => ObjectName::of($item),
            'array' => 'array(' . count($item) . ')',
            'string' => '"' . $item . '"',
            'boolean' => $item ? 'true' : 'false',
            'NULL' => 'null',
            'double' => self::formatFloat($item),
            default => (string) $item,
        }, $value);

        return '[' . implode(', ', $parts) . ']';
    }

    /**
     * Replaces the first occurrence of a pattern in the string.
     *
     * @param string $pattern substring to find
     * @param string $replace replacement value
     * @param string $string source string
     * @return string string with first occurrence replaced
     */
    /**
     * The empty form of whatever it was given: what an emptiness matcher wanted
     * instead of what it got. Reporting "" against an array of three hundred
     * items would be a small lie, so the answer keeps the subject's own type.
     */
    private static function emptyLike(mixed $subject): mixed
    {
        return match (true) {
            is_array($subject), $subject instanceof Countable => [],
            is_string($subject) => '',
            is_int($subject) => 0,
            is_float($subject) => 0.0,
            is_bool($subject) => false,
            default => null,
        };
    }

    private static function hasPublicProperty(mixed $subject, string $property): bool
    {
        $class = match (true) {
            is_object($subject) => new ReflectionObject($subject),
            is_string($subject) && class_exists($subject) => new ReflectionClass($subject),
            default => null,
        };

        return $class !== null && $class->hasProperty($property) && $class->getProperty($property)->isPublic();
    }

    private static function holdsNothing(mixed $subject): bool
    {
        return match (true) {
            is_string($subject) => $subject === '',
            is_array($subject) => $subject === [],
            $subject instanceof Countable => count($subject) === 0,
            default => empty($subject),
        };
    }

    private static function replaceOne(string $pattern, string $replace, string $string): string
    {
        $pos = strpos($string, $pattern);
        if ($pos === false) {
            return $string;
        }
        return substr($string, 0, $pos) . $replace . substr($string, $pos + strlen($pattern));
    }

    /**
     * Extracts status, body, headers, and json from a response object, the
     * header names lowered so they are looked up in any case, as HTTP names are.
     * Supports Browser\Response and PSR-7 ResponseInterface (when available).
     *
     * @return array{status: int, body: string, headers: array<string, string>, json: array<string, mixed>}|null
     */
    private static function extractResponseData(mixed $subject): ?array
    {
        if ($subject instanceof Response) {
            return [
                'status' => $subject->status,
                'body' => $subject->body,
                'headers' => array_change_key_case($subject->headers),
                'json' => $subject->json,
            ];
        }

        if ($subject instanceof ResponseInterface) {
            $body = (string) $subject->getBody();
            return [
                'status' => $subject->getStatusCode(),
                'body' => $body,
                'headers' => array_change_key_case(array_map(fn(array $v) => implode(', ', $v), $subject->getHeaders())),
                'json' => json_decode($body, true) ?? [],
            ];
        }

        return null;
    }

    /**
     * Converts a value to the PHP literal --fake would return, or null for a
     * value no literal expresses: an object, or an array holding one, would
     * come out as a __set_state() call the class does not have.
     *
     * @param mixed $value value to export
     * @return string|null PHP source code literal
     */
    private static function exportValue(mixed $value): ?string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_object($value) || is_resource($value) || (is_array($value) && self::holdsAnObject($value))) {
            return null;
        }

        return var_export($value, true);
    }

    /**
     * @param array<mixed> $value
     */
    private static function holdsAnObject(array $value): bool
    {
        foreach ($value as $item) {
            if (is_object($item) || (is_array($item) && self::holdsAnObject($item))) {
                return true;
            }
        }

        return false;
    }
}
