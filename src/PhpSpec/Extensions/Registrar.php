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

use PhpSpec\Browser\Browser;

/**
 * Where an extension with settings registers its parts, each an instance it
 * built.
 */
interface Registrar
{
    public function browser(Browser $browser): void;

    public function formatter(FormatterExtension $formatter): void;

    public function matcher(MatcherExtension $matcher): void;

    public function command(CommandExtension $command): void;

    public function listener(ListenerExtension $listener): void;

    public function resolver(ParameterResolver $resolver): void;

    public function hooks(ExampleHooks $hooks): void;
}
