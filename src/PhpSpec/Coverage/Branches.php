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
 * The branches of the functions an engine compiled, and which of them ran. A
 * branch is a stretch of code that runs from its first line to its last once
 * it is entered: the body of an if, an arm of a match, an operand of "||". It
 * is known by those two lines and its place among the branches of its
 * function. Kept packed, a suite having tens of thousands: four bytes a line,
 * and a byte a branch that says whether it ran.
 */
final class Branches
{
    private const string RAN = "\1";

    /** @var array<string, array<string, array{string, string}>> file => function => the lines of its branches, and whether each ran */
    private array $functions = [];

    /**
     * Takes in a function's branches and those of them that ran.
     *
     * @param list<array{int, int}> $branches the first and last line of each, in the function's order
     * @param list<int> $ran the places, in that order, of the ones that ran
     */
    public function saw(string $file, string $function, array $branches, array $ran): void
    {
        if ($branches === []) {
            return;
        }

        $hits = str_repeat("\0", count($branches));

        foreach ($ran as $place) {
            if (isset($hits[$place])) {
                $hits[$place] = self::RAN;
            }
        }

        $this->took($file, $function, pack('V*', ...array_merge(...$branches)), $hits);
    }

    /**
     * Takes in what another recording holds: a branch ran when it ran in
     * either.
     */
    public function merge(self $other): void
    {
        foreach ($other->functions as $file => $functions) {
            foreach ($functions as $function => [$lines, $hits]) {
                $this->took($file, (string) $function, $lines, $hits);
            }
        }
    }

    public function isEmpty(): bool
    {
        return $this->functions === [];
    }

    /**
     * How many branches ran, of how many, by the line of each file they
     * start on, the files by the path the engine gave.
     *
     * @return array<string, array<int, array{int, int}>> file => line => how many ran, of how many
     */
    public function byLine(): array
    {
        $byLine = [];

        foreach ($this->functions as $file => $functions) {
            $ofTheFile = [];

            foreach ($functions as [$lines, $hits]) {
                foreach ($this->firstLines($lines) as $place => $line) {
                    $ofTheFile[$line] ??= [0, 0];
                    $ofTheFile[$line][0] += (int) ($hits[$place] === self::RAN);
                    $ofTheFile[$line][1]++;
                }
            }

            ksort($ofTheFile);
            $byLine[$file] = $ofTheFile;
        }

        return $byLine;
    }

    /**
     * What it holds as plain values another process can read back with
     * apply().
     *
     * @return array<string, array<string, array{string, string}>>
     */
    public function toArray(): array
    {
        return array_map(
            static fn(array $functions): array => array_map(static fn(array $recording): array => array_map(base64_encode(...), $recording), $functions),
            $this->functions,
        );
    }

    /**
     * Takes in what toArray() gave in another process. Anything else in the
     * state is passed over.
     *
     * @param array<mixed> $state
     */
    public function apply(array $state): void
    {
        foreach ($state as $file => $functions) {
            foreach (is_array($functions) ? $functions : [] as $function => $recording) {
                $lines = is_array($recording) && is_string($recording[0] ?? null) ? base64_decode($recording[0], true) : false;
                $hits = is_array($recording) && is_string($recording[1] ?? null) ? base64_decode($recording[1], true) : false;

                if (is_string($lines) && is_string($hits) && $hits !== '' && strlen($lines) === 8 * strlen($hits)) {
                    $this->took((string) $file, (string) $function, $lines, $hits);
                }
            }
        }
    }

    private function took(string $file, string $function, string $lines, string $hits): void
    {
        $known = $this->functions[$file][$function] ?? null;

        if ($known === null) {
            $this->functions[$file][$function] = [$lines, $hits];

            return;
        }

        $this->functions[$file][$function] = $known[0] === $lines
            ? [$lines, $known[1] | $hits]
            : $this->toldApartByTheirLines($known, [$lines, $hits]);
    }

    /**
     * One function as two processes compiled it, PHP folding a constant into
     * its value in the one that had its class loaded: a branch is the same in
     * both when it has the same lines and the same place among those.
     *
     * @param array{string, string} ...$recordings
     * @return array{string, string}
     */
    private function toldApartByTheirLines(array ...$recordings): array
    {
        $ran = [];

        foreach ($recordings as [$lines, $hits]) {
            $placed = [];

            foreach (array_chunk(array_values((array) unpack('V*', $lines)), 2) as $place => [$first, $last]) {
                $nth = $placed[$first][$last] = ($placed[$first][$last] ?? -1) + 1;
                $ran[$first][$last][$nth] = ($ran[$first][$last][$nth] ?? false) || $hits[$place] === self::RAN;
            }
        }

        $lines = [];
        $hits = '';
        ksort($ran);

        foreach ($ran as $first => $byLastLine) {
            ksort($byLastLine);

            foreach ($byLastLine as $last => $each) {
                ksort($each);

                foreach ($each as $didRun) {
                    array_push($lines, $first, $last);
                    $hits .= $didRun ? self::RAN : "\0";
                }
            }
        }

        return [pack('V*', ...$lines), $hits];
    }

    /**
     * @return list<int> the first line of each branch, in order
     */
    private function firstLines(string $lines): array
    {
        return array_column(array_chunk(array_values((array) unpack('V*', $lines)), 2), 0);
    }
}
