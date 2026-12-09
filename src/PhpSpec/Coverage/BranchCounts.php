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
 * How many branches ran, of how many, in the files a report covers, counted
 * by the line each branch starts on.
 */
final readonly class BranchCounts
{
    /**
     * @param array<string, array<int, array{int, int}>> $files file => line => how many of the branches that start on it ran, of how many
     */
    public function __construct(
        private array $files,
    ) {}

    /**
     * The share of a file's branches that ran, or null when it has none.
     */
    public function of(string $file): ?Percentage
    {
        return isset($this->files[$file]) ? $this->share($this->files[$file]) : null;
    }

    /**
     * The share of all the branches that ran.
     */
    public function total(): Percentage
    {
        return $this->share(array_merge(...array_values(array_map(array_values(...), $this->files))));
    }

    /**
     * @return array<int, array{int, int}> line => how many of the branches that start on it did not run, of how many, for each line of the file with one that did not
     */
    public function missedOn(string $file): array
    {
        $missed = [];

        foreach ($this->files[$file] ?? [] as $line => [$ran, $of]) {
            if ($ran < $of) {
                $missed[$line] = [$of - $ran, $of];
            }
        }

        return $missed;
    }

    /**
     * @param array<array{int, int}> $counts
     */
    private function share(array $counts): Percentage
    {
        return new Percentage(array_sum(array_column($counts, 0)), array_sum(array_column($counts, 1)));
    }
}
