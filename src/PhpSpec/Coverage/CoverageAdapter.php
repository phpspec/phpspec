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

use PhpSpec\Coverage\Driver\PcovDriver;
use PhpSpec\Coverage\Driver\TurbocovDriver;
use PhpSpec\Coverage\Driver\XdebugDriver;

/**
 * @internal
 * The engines that count the lines a run executes: PCOV, Xdebug in coverage
 * mode, or turbocov. A project names one in its config; a run with none named
 * takes whichever is enabled, in this order.
 */
enum CoverageAdapter: string
{
    case Pcov = 'pcov';
    case Xdebug = 'xdebug';
    case Turbocov = 'turbocov';

    /**
     * @param list<string> $traced the directories the run reports on; PCOV's
     *                             own pcov.directory decides what it records,
     *                             and turbocov's turbocov.collect_paths
     */
    public function driver(array $traced = []): CoverageDriver
    {
        return match ($this) {
            self::Pcov => new PcovDriver(),
            self::Xdebug => new XdebugDriver($traced),
            self::Turbocov => new TurbocovDriver(),
        };
    }

    /**
     * The ini settings that make a child process collect with this engine,
     * the other it could be loaded beside switched off: turbocov collects
     * beside neither.
     *
     * @return list<string>
     */
    public function ini(): array
    {
        return match ($this) {
            self::Pcov => ['pcov.enabled=1', 'xdebug.mode=off'],
            self::Xdebug => ['xdebug.mode=coverage', 'pcov.enabled=0'],
            self::Turbocov => ['turbocov.enabled=1'],
        };
    }

    /**
     * The ini settings that say what this engine records, which a child
     * collecting with it takes from the process that starts it.
     *
     * @return list<string>
     */
    public function inherited(): array
    {
        return match ($this) {
            self::Pcov => ['pcov.directory', 'pcov.exclude'],
            self::Xdebug => [],
            self::Turbocov => ['turbocov.collect_paths', 'turbocov.exclude_paths', 'turbocov.exclude_pattern', 'turbocov.branches'],
        };
    }

    /**
     * Why a run that wanted coverage could not collect with this engine.
     */
    public function refusal(): string
    {
        return match ($this) {
            self::Pcov => 'Code coverage requires PCOV enabled',
            self::Xdebug => 'Code coverage requires Xdebug with coverage mode enabled',
            self::Turbocov => 'Code coverage requires turbocov enabled',
        };
    }

    /**
     * The same command, run with this engine collecting.
     */
    public function remedy(string $invocation): string
    {
        return match ($this) {
            self::Pcov => 'php -d pcov.enabled=1 ' . $invocation,
            self::Xdebug => 'XDEBUG_MODE=coverage ' . $invocation,
            self::Turbocov => 'php -d turbocov.enabled=1 ' . $invocation,
        };
    }
}
