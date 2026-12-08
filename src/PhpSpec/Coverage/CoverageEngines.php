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

use PhpSpec\CommandLine;
use PhpSpec\Configuration;

/**
 * @internal
 * Which engine a run collects coverage with. The config may name one; with
 * none named, PCOV when it is enabled, else Xdebug in coverage mode, else
 * turbocov. A phpspec this one starts is told the same way, by php options.
 */
final readonly class CoverageEngines
{
    private const array OFF = ['pcov.enabled=0', 'xdebug.mode=off', 'turbocov.enabled=0'];

    /** Set in the environment of a phpspec run again for its engine to collect what the run reports on, so that one runs no other */
    public const string RESTARTED = 'PHPSPEC_COVERAGE_RESTARTED';

    /**
     * @param CoverageAdapter|null $named the engine the config names, or null for whichever is enabled
     * @param string $invocation the command line this process was started by, which the remedies repeat
     * @param list<string> $command that command line, word by word, to run again under other php options; empty when it must not be
     */
    public function __construct(
        private ?CoverageAdapter $named,
        private PhpRuntime $php,
        private string $invocation,
        private array $command = [],
    ) {}

    /**
     * The engines of the process phpspec runs in, for the project it runs.
     *
     * @param array<int, mixed>|null $argv the command line the process was started by, or null for the process's own
     */
    public static function of(Configuration $config, ?array $argv = null): self
    {
        $argv ??= $_SERVER['argv'] ?? [];
        $words = array_values(array_map('strval', array_filter(is_array($argv) ? $argv : [], 'is_scalar')));

        return new self($config->coverageAdapter(), new LivePhpRuntime(), (new CommandLine(null))->for(...$words), getenv(self::RESTARTED) === false ? $words : []);
    }

    /**
     * The engine this process collects with, or why it cannot.
     *
     * @param list<string> $traced the directories the run reports on
     * @param bool $branches whether the run reports branches, which turbocov has to be started to record; an engine that records none collects the lines all the same
     */
    public function inThisProcess(array $traced, bool $branches = false): CoverageAdapter|CoverageRefusal
    {
        $adapter = $this->named ?? $this->firstAdapterThat($this->php->enabled(...));

        if ($adapter === null) {
            return new CoverageRefusal(
                'Code coverage requires PCOV, Xdebug in coverage mode, or turbocov',
                $this->firstAdapterThat($this->php->loaded(...))?->remedy($this->invocation),
            );
        }

        if ($adapter === CoverageAdapter::Turbocov) {
            return $this->turbocovRefusal($traced, $branches) ?? $adapter;
        }

        if (!$this->php->enabled($adapter)) {
            return $this->switchedOff($adapter);
        }

        if ($adapter === CoverageAdapter::Pcov) {
            return $this->outsidePcov($traced) ?? $adapter;
        }

        return $adapter;
    }

    /**
     * The engine a phpspec this process starts collects with: the named one,
     * else the first loaded, which the child switches on for itself.
     */
    public function forChildren(): ?CoverageAdapter
    {
        return $this->named ?? $this->firstAdapterThat($this->php->loaded(...));
    }

    /**
     * The php options under which a child collects with the engine, or
     * collects nothing.
     *
     * @return list<string>
     */
    public function switches(?CoverageAdapter $adapter): array
    {
        $settings = $adapter?->ini() ?? self::OFF;

        foreach ($adapter?->inherited() ?? [] as $name) {
            if ($this->php->ini($name) !== '') {
                $settings[] = $name . '=' . $this->php->ini($name);
            }
        }

        return array_merge(...array_map(static fn(string $setting): array => ['-d', $setting], $settings));
    }

    /**
     * @param callable(CoverageAdapter): bool $has
     */
    private function firstAdapterThat(callable $has): ?CoverageAdapter
    {
        foreach (CoverageAdapter::cases() as $adapter) {
            if ($has($adapter)) {
                return $adapter;
            }
        }

        return null;
    }

    /**
     * Why turbocov cannot collect this run, or null when it can. What it
     * collects and whether it records branches are settled as php starts, so
     * a php that started it short of what the run reports is one phpspec can
     * start again. Short of branches alone, with no way to start again, it
     * collects the lines.
     *
     * @param list<string> $traced
     */
    private function turbocovRefusal(array $traced, bool $branches): ?CoverageRefusal
    {
        $problem = $this->php->turbocovProblem();

        if (!$this->php->enabled(CoverageAdapter::Turbocov)) {
            return $problem === null ? $this->switchedOff(CoverageAdapter::Turbocov) : $this->inTheWordsOfTurbocov($problem);
        }

        $starting = $this->pathsTurbocovMisses($traced);

        if ($branches && ($starting !== [] || $this->command !== [])) {
            $starting += $this->branchesTurbocovIsNotRecording();
        }

        if ($starting === []) {
            return $problem === null ? null : $this->inTheWordsOfTurbocov($problem);
        }

        $settings = array_keys($starting);

        return new CoverageRefusal(
            array_values($starting)[0][0],
            sprintf('php -d %s %s', implode(' -d ', $settings), $this->invocation),
            array_column($starting, 1),
            $this->command === [] ? [] : [...array_merge(...array_map(static fn(string $setting): array => ['-d', $setting], $settings)), ...$this->command],
        );
    }

    /**
     * The setting turbocov has to start with to collect the directories the
     * run reports on, with why and how to keep it; none when it collects
     * them. It takes paths that are there only: the directories that are,
     * else the working directory.
     *
     * @param list<string> $traced
     * @return array<string, array{string, string}>
     */
    private function pathsTurbocovMisses(array $traced): array
    {
        $toCollect = array_values(array_filter($traced, $this->php->turbocovTakes(...))) ?: ['.'];
        $missed = array_values(array_filter($toCollect, fn(string $directory): bool => !$this->php->turbocovCollects($directory)));

        if ($missed === []) {
            return [];
        }

        $told = $this->php->ini('turbocov.collect_paths');
        $paths = implode(PATH_SEPARATOR, $toCollect);

        return ['turbocov.collect_paths=' . $paths => [
            $told === '' ? 'turbocov.collect_paths is not set' : sprintf('turbocov collects %s, not %s', $told, implode(' or ', array_map($this->name(...), $missed))),
            sprintf('Set turbocov.collect_paths=%s in php.ini to collect it in every run.', $paths),
        ]];
    }

    /**
     * The setting turbocov has to start with to record branches, with why and
     * how to keep it; none when it is recording them, or cannot.
     *
     * @return array<string, array{string, string}>
     */
    private function branchesTurbocovIsNotRecording(): array
    {
        $recording = $this->php->ini('turbocov.branches');

        if ($recording === '' || filter_var($recording, FILTER_VALIDATE_BOOL)) {
            return [];
        }

        return ['turbocov.branches=1' => ['turbocov.branches is off', 'Set turbocov.branches=1 in php.ini to record branches in every run.']];
    }

    private function inTheWordsOfTurbocov(string $problem): CoverageRefusal
    {
        return new CoverageRefusal('turbocov cannot collect coverage: ' . $problem);
    }

    private function switchedOff(CoverageAdapter $adapter): CoverageRefusal
    {
        return new CoverageRefusal($adapter->refusal(), $this->php->loaded($adapter) ? $adapter->remedy($this->invocation) : null);
    }

    /**
     * @param list<string> $traced
     */
    private function outsidePcov(array $traced): ?CoverageRefusal
    {
        $outside = array_values(array_filter($traced, fn(string $directory): bool => !$this->php->traces($directory)));

        if ($outside === []) {
            return null;
        }

        $directory = $this->directoryHoldingAll($traced);
        $options = [sprintf('Set pcov.directory=%s in php.ini to trace it in every run.', $directory)];

        if ($this->php->loaded(CoverageAdapter::Xdebug)) {
            $options[] = 'Set coverage_adapter: xdebug in the config to collect with Xdebug.';
        }

        return new CoverageRefusal(
            sprintf('PCOV traces %s, not %s', $this->php->pcovDirectory(), implode(' or ', array_map($this->name(...), $outside))),
            sprintf('php -d pcov.enabled=1 -d pcov.directory=%s %s', $directory, $this->invocation),
            $options,
            $this->command === [] ? [] : ['-d', 'pcov.enabled=1', '-d', 'pcov.directory=' . $directory, ...$this->command],
        );
    }

    /**
     * @param list<string> $directories
     */
    private function directoryHoldingAll(array $directories): string
    {
        $paths = array_map($this->parts(...), $directories);
        $common = array_shift($paths) ?? [];

        foreach ($paths as $parts) {
            $kept = [];

            foreach ($common as $i => $part) {
                if (($parts[$i] ?? null) !== $part) {
                    break;
                }

                $kept[] = $part;
            }

            $common = $kept;
        }

        return $common === [] ? '.' : implode('/', $common);
    }

    private function name(string $directory): string
    {
        $parts = $this->parts($directory);

        return $parts === [] ? '.' : implode('/', $parts);
    }

    /**
     * @return list<string>
     */
    private function parts(string $directory): array
    {
        return array_values(array_filter(
            explode('/', str_replace('\\', '/', $directory)),
            static fn(string $part): bool => $part !== '' && $part !== '.',
        ));
    }
}
