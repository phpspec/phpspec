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
 * Runs around every example, in the process that runs it: before its
 * beforeEach() hooks and after its afterEach() hooks, even when one of them or
 * the example threw. An exception from either errors that example.
 */
abstract class ExampleHooks
{
    public function beforeExample(RunningExample $example): void {}

    public function afterExample(RunningExample $example): void {}
}
