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

use PhpSpec\Filesystem;
use PhpSpec\ProjectRoot;
use PhpSpec\Source\Members;

/**
 * @internal
 * Assembles the data for the JSON coverage report from a per-example
 * collection: filters covered files down to the source path, relativizes
 * paths against the project root, and adds source/spec file checksums so
 * consumers can detect stale coverage data.
 */
final class JsonReportBuilder
{
    /**
     * @param Exclusions|null $exclusions what the report leaves out; nothing when null
     */
    public function __construct(
        private readonly Filesystem $filesystem,
        private readonly ?Exclusions $exclusions = null,
    ) {}

    /**
     * Builds the tests and sources sections of the JSON coverage report. The
     * sources are built as they are read, one at a time, so the report is
     * never held whole.
     *
     * @param PerExampleCollector $collector the collector holding per-example coverage
     * @param list<string> $sources absolute paths to the source directories to include
     * @param string $projectRoot absolute path to the project root used to relativize paths
     * @param Branches|null $branches the branches the engine recorded, or null for a report of lines alone
     * @return array{tests: array<string, array{time: float, memory: int, spec_file: string, spec_checksum: string}>, sources: \Generator<string, array{checksum: string, lines: array<int, list<string>>, executable: list<int>, methods: array<string, array{start: int, end: int}>, branches?: array<int, array{covered: int, total: int}>}>}
     */
    public function build(PerExampleCollector $collector, array $sources, string $projectRoot, ?Branches $branches = null): array
    {
        return [
            'tests' => $this->buildTests($collector->getTests()),
            'sources' => $this->buildSources($collector, $sources, $projectRoot, $branches?->byLine()),
        ];
    }

    /**
     * Adds a content checksum of each spec file to the per-test metadata.
     *
     * @param array<string, array{time: float, memory: int, spec_file: string}> $tests per-test metadata keyed by test identifier
     * @return array<string, array{time: float, memory: int, spec_file: string, spec_checksum: string}>
     */
    private function buildTests(array $tests): array
    {
        $checksums = [];
        $result = [];

        foreach ($tests as $testId => $test) {
            $specFile = $test['spec_file'];
            $checksums[$specFile] ??= md5($this->filesystem->read($specFile));
            $result[$testId] = $test + ['spec_checksum' => $checksums[$specFile]];
        }

        return $result;
    }

    /**
     * The lines of one file that were executable, whether or not anything
     * reached them: Xdebug marks the rest -2.
     *
     * @param array<int, int> $hits line => hit value
     * @return list<int>
     */
    private static function executable(array $hits): array
    {
        $lines = [];
        foreach ($hits as $line => $hit) {
            if ($hit !== -2) {
                $lines[] = $line;
            }
        }
        sort($lines);

        return $lines;
    }

    /**
     * Filters covered files down to the source directories, relativizes them against
     * the project root and pairs each with a content checksum, in the order of
     * their relative paths. Paths are normalised to forward slashes on every
     * platform (Xdebug and realpath() report backslash paths on Windows).
     *
     * @param PerExampleCollector $collector the collector holding per-example coverage
     * @param list<string> $sources absolute paths to the source directories to include
     * @param string $projectRoot absolute path to the project root used to relativize paths
     * @param array<string, array<int, array{int, int}>>|null $branches how many of the branches that start on each line of each file ran, of how many, or null for a report of lines alone
     * @return \Generator<string, array{checksum: string, lines: array<int, list<string>>, executable: list<int>, methods: array<string, array{start: int, end: int}>, branches?: array<int, array{covered: int, total: int}>}>
     */
    private function buildSources(PerExampleCollector $collector, array $sources, string $projectRoot, ?array $branches): \Generator
    {
        $sourceRoots = array_map(ProjectRoot::at(...), $sources);
        $root = ProjectRoot::at($projectRoot);
        $files = [];

        foreach ($collector->coveredFiles() as $file) {
            $held = array_filter($sourceRoots, static fn(ProjectRoot $source): bool => $source->holds($file));

            if ($held !== [] && !str_contains(str_replace('\\', '/', $file), "eval()'d code")) {
                $files[$root->relative($file)] = $file;
            }
        }

        ksort($files);
        $aggregate = $collector->getAggregate();

        foreach ($files as $relative => $file) {
            $fileLines = $this->kept($file, $collector->linesOf($file));

            if ($fileLines === []) {
                continue;
            }

            $source = $this->filesystem->read($file);

            yield $relative => [
                'checksum' => md5($source),
                'lines' => $fileLines,
                // Which lines there were to reach at all, so a reader of the
                // artifact can tell a line nothing reached from a line that
                // was never code: "lines" holds only what ran.
                'executable' => self::executable($this->kept($file, $aggregate[$file] ?? [])),
                // Where each method begins and ends, because a mutation is a
                // change to a method and the tests to re-run are the ones that
                // covered it.
                'methods' => $this->spansLeft($file, Members::in($source)->spans()),
                ...($branches === null ? [] : ['branches' => array_map(
                    static fn(array $ranOf): array => ['covered' => $ranOf[0], 'total' => $ranOf[1]],
                    $this->kept($file, $branches[$file] ?? []),
                )]),
            ];
        }
    }

    /**
     * A source's lines without those coverage leaves out.
     *
     * @template T
     * @param array<int, T> $lines
     * @return array<int, T>
     */
    private function kept(string $file, array $lines): array
    {
        return $this->exclusions === null ? $lines : ($this->exclusions->appliedTo([$file => $lines])[$file] ?? []);
    }

    /**
     * The method spans with at least one line coverage does not leave out.
     *
     * @param array<string, array{start: int, end: int}> $spans
     * @return array<string, array{start: int, end: int}>
     */
    private function spansLeft(string $file, array $spans): array
    {
        $exclusions = $this->exclusions;

        if ($exclusions === null) {
            return $spans;
        }

        return array_filter($spans, static function (array $span) use ($file, $exclusions): bool {
            foreach (range($span['start'], $span['end']) as $line) {
                if (!$exclusions->excludes($file, $line)) {
                    return true;
                }
            }

            return false;
        });
    }
}
