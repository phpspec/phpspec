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

namespace PhpSpec\Coverage;

/**
 * @internal
 * Collects line coverage around each example and scenario, so only what they
 * run counts. When crediting, it collects at the end of each one and keeps
 * which test ran each line, naming tests from the current spec file and
 * context titles: "spec/App/Calculator.spec.php::Calculator > adds two numbers".
 * Otherwise it pauses the driver between them and collects once, at finish().
 */
final class PerExampleCollector
{
    /** @var array<string, array<int, string>> file path => line number => the numbers of the tests that ran it, each its place in $tests, packed four bytes apiece: a large suite runs millions of pairs */
    private array $lines = [];

    /** @var array<string, int> test identifier => its number */
    private array $numbers = [];

    /** @var array<string, array<int, int>> line hit data merged across this process's cycles, in raw driver shape */
    private array $aggregate = [];

    /** @var list<array<string, array<int, int>>> what each process that handed over its state recorded */
    private array $handedOver = [];

    /** @var array<string, array{time: float, memory: int, spec_file: string}> per-test metadata keyed by test identifier */
    private array $tests = [];

    private ?string $specPath = null;

    /** @var array<int, string> stack of context titles for the currently running spec */
    private array $contextTitles = [];

    /** @var float example start time from hrtime(), in nanoseconds */
    private float $startTime = 0.0;

    /** @var int how many examples are open, an example run by another example being part of it */
    private int $open = 0;

    /** @var bool whether the paused driver holds what ran since it was last collected */
    private bool $pending = false;

    /** The branches the processes that handed over their state recorded */
    private readonly Branches $handedOverBranches;

    /**
     * @param bool $crediting whether to keep which test ran each line, or only what ran
     */
    public function __construct(
        private readonly CoverageDriver $driver,
        private readonly bool $crediting = true,
    ) {
        $this->handedOverBranches = new Branches();
    }

    /**
     * Records the spec file that examples are about to run from.
     * A leading "./" is stripped and backslashes are normalised to forward
     * slashes, so test identifiers use the same clean relative paths on
     * every platform.
     *
     * @param string $path the spec file path
     */
    public function beginSpec(string $path): void
    {
        if ($this->open > 0) {
            return;
        }

        $path = str_replace('\\', '/', $path);
        $this->specPath = str_starts_with($path, './') ? substr($path, 2) : $path;
        $this->contextTitles = [];
    }

    /**
     * Pushes a describe/context title onto the current title stack.
     *
     * @param string $title the context title
     */
    public function pushContext(string $title): void
    {
        if ($this->open > 0) {
            return;
        }

        $this->contextTitles[] = $title;
    }

    /**
     * Pops the innermost context title off the current title stack.
     */
    public function popContext(): void
    {
        if ($this->open > 0) {
            return;
        }

        array_pop($this->contextTitles);
    }

    /**
     * Starts or resumes collection for a single example, resetting the peak
     * memory watermark and recording the start time.
     */
    public function beginExample(): void
    {
        if ($this->open++ > 0) {
            return;
        }

        memory_reset_peak_usage();
        $this->startTime = hrtime(true);
        $this->driver->start();
    }

    /**
     * Ends collection for the example. When crediting, what ran goes into the
     * aggregate and every executed line is credited to the example named by
     * the current spec path, context titles and title, with the example's
     * duration and peak memory usage; otherwise the driver is paused until the
     * next example or finish().
     *
     * @param string $title the example title
     */
    public function endExample(string $title): void
    {
        if (--$this->open > 0) {
            return;
        }

        if (!$this->crediting) {
            $this->driver->pause();
            $this->pending = true;

            return;
        }

        $this->collected($this->driver->stop(), $this->testId($title));
    }

    /**
     * Collects what the examples ran since the driver was last collected,
     * when it was paused rather than collected after each one.
     */
    public function finish(): void
    {
        if (!$this->pending) {
            return;
        }

        $this->pending = false;
        $this->collected($this->driver->stop());
    }

    /**
     * The files a test ran a line of.
     *
     * @return list<string>
     */
    public function coveredFiles(): array
    {
        return array_keys($this->lines);
    }

    /**
     * One file's executed lines, each with the identifiers of the tests that
     * ran it, read a file at a time so no copy of the whole is ever made.
     *
     * @return array<int, list<string>> line number => test identifiers
     */
    public function linesOf(string $file): array
    {
        $names = array_keys($this->tests);

        return array_map(static fn(string $numbers): array => array_map(static fn(int $number): string => $names[$number], array_values((array) unpack('V*', $numbers))), $this->lines[$file] ?? []);
    }

    /**
     * Returns line hit data merged across all example cycles and every
     * process that handed over its state, which the text, Clover and HTML
     * reports render.
     *
     * @return array<string, array<int, int>> file paths mapped to line-level hit counts
     */
    public function getAggregate(): array
    {
        $recordings = new Recordings();
        $recordings->add($this->aggregate);

        foreach ($this->handedOver as $recorded) {
            $recordings->add($recorded);
        }

        return $recordings->merged();
    }

    /**
     * Counts the source files nothing was recorded of as code that did not
     * run, when the driver's engine can tell what there is to run in a file
     * no test loaded. The files are looked for only then.
     */
    public function accountFor(SourceFiles $sources): void
    {
        if ($this->driver instanceof CompilingDriver) {
            $this->collected($this->driver->compile($sources->neverRecorded($this->getAggregate())));
        }
    }

    /**
     * The branches the driver recorded, with those of every process that
     * handed over its state, or null when its engine records none.
     */
    public function branches(): ?Branches
    {
        $recorded = $this->driver instanceof BranchDriver ? $this->driver->branches() : null;

        if ($recorded === null) {
            return null;
        }

        $branches = new Branches();
        $branches->merge($this->handedOverBranches);
        $branches->merge($recorded);

        return $branches;
    }

    /**
     * Builds the stable test identifier for the currently running example.
     *
     * @param string $title the example title
     * @return string identifier such as "spec/App/Calculator.spec.php::Calculator > adds two numbers"
     */
    private function testId(string $title): string
    {
        $titles = [...$this->contextTitles, $title];

        return $this->specPath . '::' . implode(' > ', $titles);
    }

    /**
     * Returns per-test timing, memory and spec file metadata.
     *
     * @return array<string, array{time: float, memory: int, spec_file: string}> metadata keyed by test identifier
     */
    public function getTests(): array
    {
        return $this->tests;
    }

    /**
     * Exports the collector state for transfer between processes. Each line
     * names its tests by their place in the test list: a test's name, repeated
     * on every line it ran, would make the state many times the size.
     *
     * @return array{tests: array<string, array{time: float, memory: int, spec_file: string}>, lines: array<string, array<int, string>>, aggregate: array<string, array<int, int>>, branches?: array<string, array<string, array{string, string}>>}
     */
    public function toArray(): array
    {
        $branches = $this->branches();

        return [
            'tests' => $this->tests,
            'lines' => array_map(static fn(array $lines): array => array_map(base64_encode(...), $lines), $this->lines),
            'aggregate' => $this->aggregate,
            ...($branches === null || $branches->isEmpty() ? [] : ['branches' => $branches->toArray()]),
        ];
    }

    /**
     * Merges state exported by another collector (e.g. from a parallel worker)
     * into this one. Line attributions are unioned without duplicates, and
     * what the other process recorded is kept apart from this one's, to be
     * merged by what each of them compiled.
     *
     * @param array{tests?: array<string, array{time: float, memory: int, spec_file: string}>, lines?: array<string, array<int, string>>, aggregate?: array<string, array<int, int>>, branches?: array<mixed>} $state state produced by toArray()
     */
    public function applyState(array $state): void
    {
        $this->handedOverBranches->apply($state['branches'] ?? []);

        $numbers = [];

        foreach ($state['tests'] ?? [] as $testId => $test) {
            $numbers[] = $this->numbered((string) $testId);
            $this->tests[(string) $testId] = $test;
        }

        foreach ($state['lines'] ?? [] as $file => $lines) {
            foreach ($lines as $lineNumber => $places) {
                foreach ((array) unpack('V*', (string) base64_decode($places)) as $place) {
                    $this->ran($file, $lineNumber, ...$numbers[$place]);
                }
            }
        }

        $this->handedOver[] = $state['aggregate'] ?? [];
    }

    /**
     * Merges what the driver recorded into the aggregate, crediting the test
     * that ran it, when there is one, with every line it ran.
     *
     * @param array<string, array<int, int>> $data file => line => 1 for a line that ran, -1 for code that did not, -2 for a line that is not code
     */
    private function collected(array $data, ?string $testId = null): void
    {
        $test = $testId === null ? null : $this->credit($testId);

        foreach ($data as $file => $lines) {
            // Searched natively: each cycle holds every line of every file
            // compiled so far, of which a test runs a few.
            $run = array_keys($lines, 1, true);
            $this->aggregated($file, $lines, $run);

            if ($test !== null) {
                foreach ($run as $lineNumber) {
                    $this->ran($file, $lineNumber, ...$test);
                }
            }
        }
    }

    /**
     * Merges one file's lines into the aggregate, each at the most any cycle
     * made of it: run, then code, then no code.
     *
     * @param array<int, int> $lines line => 1, -1 or -2
     * @param list<int> $run the lines among them that ran
     */
    private function aggregated(string $file, array $lines, array $run): void
    {
        if (!isset($this->aggregate[$file])) {
            $this->aggregate[$file] = $lines;

            return;
        }

        $noCode = array_keys($this->aggregate[$file], -2, true);
        $this->aggregate[$file] += $lines;

        foreach ($run as $lineNumber) {
            $this->aggregate[$file][$lineNumber] = 1;
        }

        foreach ($noCode as $lineNumber) {
            if (($lines[$lineNumber] ?? null) === -1) {
                $this->aggregate[$file][$lineNumber] = -1;
            }
        }
    }

    /**
     * Records the test's duration and peak memory.
     *
     * @return array{string, bool} its number, packed, and whether it had one already
     */
    private function credit(string $testId): array
    {
        $test = $this->numbered($testId);
        $this->tests[$testId] = [
            'time' => (hrtime(true) - $this->startTime) / 1e9,
            'memory' => memory_get_peak_usage(),
            'spec_file' => (string) $this->specPath,
        ];

        return $test;
    }

    /**
     * The test's number, packed, and whether it had one already: a test named
     * again, as two examples of one title are, keeps the number it was given.
     *
     * @return array{string, bool}
     */
    private function numbered(string $testId): array
    {
        $seen = isset($this->numbers[$testId]);

        return [pack('V', $this->numbers[$testId] ??= count($this->numbers)), $seen];
    }

    /**
     * Records that the test ran the line, once however often it is told.
     */
    private function ran(string $file, int $lineNumber, string $number, bool $seen): void
    {
        if ($seen && in_array($number, str_split($this->lines[$file][$lineNumber] ?? '', 4), true)) {
            return;
        }

        $this->lines[$file][$lineNumber] ??= '';
        $this->lines[$file][$lineNumber] .= $number;
    }
}
