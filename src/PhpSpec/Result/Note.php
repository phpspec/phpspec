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

namespace PhpSpec\Result;

/**
 * A warning, deprecation or notice PHP raised while an example or a step ran,
 * said once for every report: what it said, where, named from the project
 * root, and the step that raised it in a scenario.
 */
final readonly class Note
{
    public function __construct(
        public NoteKind $kind,
        public string $message,
        public ?Location $at,
        public ?string $step = null,
    ) {}
}
