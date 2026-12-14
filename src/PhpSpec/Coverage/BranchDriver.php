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
 * A coverage driver whose engine can also tell which branches ran.
 */
interface BranchDriver extends CoverageDriver
{
    /**
     * The branches of the files loaded so far, and those of them that ran
     * while it recorded, or null when its engine is not recording branches.
     */
    public function branches(): ?Branches;
}
