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
 * What the PHP running phpspec has for coverage: which engines are loaded,
 * which can collect, where PCOV looks, and what turbocov was started to
 * collect.
 */
interface PhpRuntime
{
    /**
     * Whether the engine's extension is loaded, whatever its settings say.
     */
    public function loaded(CoverageAdapter $adapter): bool;

    /**
     * Whether the engine is switched on in this process, turbocov with
     * neither other engine loaded: it collects nothing beside one.
     */
    public function enabled(CoverageAdapter $adapter): bool;

    /**
     * The directory PCOV traces, as the project names it.
     */
    public function pcovDirectory(): string;

    /**
     * Whether the files under this directory are within what PCOV traces.
     */
    public function traces(string $directory): bool;

    /**
     * Whether turbocov takes the path among those it collects: one that is
     * there.
     */
    public function turbocovTakes(string $path): bool;

    /**
     * Whether the files under this directory are within what turbocov was
     * started to collect.
     */
    public function turbocovCollects(string $directory): bool;

    /**
     * Why turbocov, switched on, cannot collect in this process, in its own
     * words, or null when it can.
     */
    public function turbocovProblem(): ?string;

    /**
     * The value of an ini setting, or '' when it has none.
     */
    public function ini(string $name): string;
}
