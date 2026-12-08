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

namespace PhpSpec\Extensions;

/**
 * The example example hooks run around.
 */
final readonly class RunningExample
{
    /**
     * @param string $file the spec file's absolute path
     * @param list<string> $titles the titles that lead to the example, its own last
     */
    public function __construct(
        public string $file,
        public array $titles,
    ) {}
}
