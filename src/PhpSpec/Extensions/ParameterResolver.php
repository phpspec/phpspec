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

use ReflectionParameter;

/**
 * Hands a parameter of an it(), this(), beforeEach() or afterEach() closure
 * something other than a double: asked before phpspec doubles it.
 */
interface ParameterResolver
{
    /**
     * @return object|null the value for the parameter, or null to leave it to the next resolver, and then to a double
     */
    public function resolve(ReflectionParameter $parameter): ?object;
}
