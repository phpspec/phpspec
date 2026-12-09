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

use Symfony\Component\Console\Output\OutputInterface;

/**
 * @internal
 * Renders a text-based code coverage report to the console.
 * Displays per-file coverage percentages with color-coded output and a total summary,
 * and the same for branches when it is given them.
 */
final class TextReport
{
    /**
     * Renders the coverage data as a text table with file names, percentages, and line counts.
     *
     * @param array<string, array<int, int>> $data coverage data with relative file paths as keys
     * @param OutputInterface $output the console output to write to
     * @param BranchCounts|null $branches the branches of those files that ran, or null for a report of lines alone
     */
    public function render(array $data, OutputInterface $output, ?BranchCounts $branches = null): void
    {
        $output->writeln('');
        $output->writeln('Code Coverage Report:');

        $totalCovered = 0;
        $totalExecutable = 0;

        $maxLen = 0;
        foreach (array_keys($data) as $file) {
            $maxLen = max($maxLen, strlen($file));
        }

        foreach ($data as $file => $lines) {
            $counts = CoverageData::countLines($lines);
            $covered = $counts['covered'];
            $executable = $counts['executable'];

            $totalCovered += $covered;
            $totalExecutable += $executable;

            if ($executable === 0) {
                continue;
            }

            $percentage = new Percentage($covered, $executable);
            $dots = str_repeat('.', max(1, $maxLen - strlen($file) + 3));
            $ofItsBranches = $branches?->of($file);

            $output->writeln(sprintf(
                '  %s %s <fg=%s>%5s%%</> (%d/%d)%s',
                $file,
                $dots,
                $this->colourOf($percentage),
                $percentage->cut(),
                $covered,
                $executable,
                $ofItsBranches === null ? '' : sprintf(', branches <fg=%s>%5s%%</> (%d/%d)', $this->colourOf($ofItsBranches), $ofItsBranches->cut(), $ofItsBranches->covered, $ofItsBranches->executable),
            ));
        }

        $output->writeln('');

        if ($totalExecutable > 0) {
            $total = new Percentage($totalCovered, $totalExecutable);
            $output->writeln(sprintf(
                '  Total: <fg=%s>%s%%</> (%d/%d)',
                $this->colourOf($total),
                $total->cut(),
                $totalCovered,
                $totalExecutable,
            ));
        } else {
            $output->writeln('  Total: <fg=yellow>No executable lines found</>');
        }

        if ($branches !== null) {
            $output->writeln('  Branches: ' . $this->shown($branches->total()));
        }

        $output->writeln('');
    }

    private function shown(Percentage $branches): string
    {
        if ($branches->executable === 0) {
            return '<fg=yellow>No branches found</>';
        }

        return sprintf('<fg=%s>%s%%</> (%d/%d)', $this->colourOf($branches), $branches->cut(), $branches->covered, $branches->executable);
    }

    private function colourOf(Percentage $percentage): string
    {
        return $percentage->complete() ? 'green' : ($percentage->value() >= 50 ? 'yellow' : 'red');
    }
}
