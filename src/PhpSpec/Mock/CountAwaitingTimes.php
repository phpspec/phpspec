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

namespace PhpSpec\Mock;

use PhpSpec\EventDispatcher\DispatcherRegistry;
use PhpSpec\EventDispatcher\Event\MatchCreated;
use PhpSpec\Result\MatchResult;

/**
 * @internal
 * A count that reads exactly(N), atLeast(N) or atMost(N) and is not one
 * until times() follows it. Left without, it judges nothing, so it fails the
 * example where it was written, when the example ends.
 */
final class CountAwaitingTimes
{
    private bool $followed = false;

    /**
     * @param string $count the count as it was written, "exactly(5)" for one
     * @param string $matcher the call check it counts for
     */
    public function __construct(string $count, string $matcher, string $file, int $line)
    {
        DispatcherRegistry::dispatcher()->dispatch(new MatchCreated(fn(): MatchResult => $this->followed
            ? MatchResult::passed()
            : MatchResult::failed($count, $count . '->times()', sprintf('%s was left without times().', $count), $file, $line, matcher: $matcher)), MatchCreated::NAME);
    }

    public function followed(): void
    {
        $this->followed = true;
    }
}
