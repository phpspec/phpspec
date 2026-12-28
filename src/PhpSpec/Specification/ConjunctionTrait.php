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

namespace PhpSpec\Specification;

/**
 * @internal
 * The and() of everything a complete expectation hands back: a matcher, a
 * call check, or the count that follows one.
 */
trait ConjunctionTrait
{
    /**
     * Joins another expectation to this one, about a subject of its own: the next matcher judges that subject, as one after expect() would.
     *
     * @param mixed $subject value or doubled call the next expectation is about
     */
    public function and(mixed $subject): Expectation
    {
        $stated = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0];

        return Expectation::about($subject, $stated['file'] ?? '', $stated['line'] ?? 0);
    }
}
