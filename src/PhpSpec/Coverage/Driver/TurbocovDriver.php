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

namespace PhpSpec\Coverage\Driver;

use PhpSpec\Coverage\BranchDriver;
use PhpSpec\Coverage\Branches;
use PhpSpec\Coverage\CompilingDriver;
use PhpSpec\Process\ChildPhp;

use function turbocov\get_executable_branches;
use function turbocov\get_executable_lines;
use function turbocov\start;
use function turbocov\stop;
use function turbocov\stop_with_branches;

/**
 * @internal
 * turbocov-backed coverage driver. Each stop() reports the lines executed
 * since the last one as 1. The executable lines a file did not reach are
 * reported as -1 once, by the first stop() to find the file loaded; a line
 * that cannot execute is never listed. turbocov hands over what it recorded
 * each time it stops, so what a pause recorded is kept here. Started with
 * turbocov.branches, turbocov hands over the branches that ran too, which are
 * kept here until they are asked for. A file no test loaded is compiled by a
 * php of its own: compiling declares the file's functions, and a file that
 * does not compile leaves its php with no destructor to run.
 * Requires turbocov started with the paths it collects.
 */
final class TurbocovDriver implements BranchDriver, CompilingDriver
{
    private const string COMPILING = <<<'PHP'
        $files = json_decode((string) stream_get_contents(STDIN), true);
        array_map('turbocov\compile_file', $files);
        echo json_encode([turbocov\get_executable_lines($files), turbocov\get_executable_branches($files)]);
        PHP;

    /** @var array<string, array<int, int>> */
    private array $paused = [];

    private int $filesReported = 0;

    /** @var array<string, array<string, array<int, true>>> file => function => the places of its branches that ran */
    private array $branchesRan = [];

    /** @var array<string, array<string, list<array{int, int}>>> file => function => the branches of the files it never loaded */
    private array $branchesCompiled = [];

    public function __construct(
        private readonly ChildPhp $php = new ChildPhp(),
    ) {}

    public function start(): void
    {
        start();
    }

    public function pause(): void
    {
        $this->paused = $this->pausedWithWhatRanSince();
    }

    /**
     * @return array<string, array<int, int>> file paths mapped to line-level hit values
     */
    public function stop(): array
    {
        $lines = $this->executableLinesOfFilesLoadedSinceTheLastStop();

        foreach ($this->pausedWithWhatRanSince() as $file => $ran) {
            $lines[$file] = $ran + ($lines[$file] ?? []);
        }

        $this->paused = [];

        return $lines;
    }

    public function compile(array $files): array
    {
        if ($files === [] || !function_exists('turbocov\compile_file')) {
            return [];
        }

        $told = json_decode((string) $this->php->printedBy(self::COMPILING, (string) json_encode($files)), true);

        if (!is_array($told) || !is_array($told[0] ?? null) || !is_array($told[1] ?? null)) {
            return [];
        }

        $this->branchesCompiled = $told[1] + $this->branchesCompiled;

        return $told[0];
    }

    public function branches(): ?Branches
    {
        if (!$this->recordsBranches()) {
            return null;
        }

        $branches = new Branches();

        foreach ($this->branchesCompiled + get_executable_branches(get_included_files()) as $file => $functions) {
            foreach ($functions as $function => $ofTheFunction) {
                $branches->saw($file, (string) $function, $ofTheFunction, array_keys($this->branchesRan[$file][$function] ?? []));
            }
        }

        return $branches;
    }

    /**
     * @return array<string, array<int, int>>
     */
    private function pausedWithWhatRanSince(): array
    {
        $ran = $this->paused;

        foreach ($this->linesRanSinceTheLastStart() as $file => $lines) {
            $ran[$file] = $lines + ($ran[$file] ?? []);
        }

        return $ran;
    }

    /**
     * Stops turbocov, keeping the branches it hands over with the lines.
     *
     * @return array<string, array<int, int>>
     */
    private function linesRanSinceTheLastStart(): array
    {
        if (!$this->recordsBranches()) {
            return stop();
        }

        $ran = stop_with_branches();

        foreach ($ran['branches'] as $file => $functions) {
            foreach ($functions as $function => $places) {
                foreach ($places as $place) {
                    $this->branchesRan[$file][$function][$place] = true;
                }
            }
        }

        return $ran['lines'];
    }

    private function recordsBranches(): bool
    {
        return filter_var(ini_get('turbocov.branches'), FILTER_VALIDATE_BOOL);
    }

    /**
     * @return array<string, array<int, int>>
     */
    private function executableLinesOfFilesLoadedSinceTheLastStop(): array
    {
        $loaded = get_included_files();
        $lines = get_executable_lines(array_slice($loaded, $this->filesReported));
        $this->filesReported = count($loaded);

        return $lines;
    }
}
