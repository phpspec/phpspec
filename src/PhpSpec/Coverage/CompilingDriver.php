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
 * A coverage driver whose engine can tell what there is to run in a file no
 * test loaded, by compiling the file and not running it.
 */
interface CompilingDriver extends CoverageDriver
{
    /**
     * Takes in files it never loaded. Their lines come back as stop() gives
     * the code that did not run, and a driver that tells of branches tells of
     * theirs from then on. A file that does not compile is left out, and so
     * is every file when the engine cannot compile one.
     *
     * @param list<string> $files
     * @return array<string, array<int, int>> file => line => -1
     */
    public function compile(array $files): array;
}
