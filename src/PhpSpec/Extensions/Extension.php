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
 * An extension that takes settings, or brings several parts at once: it claims
 * a key under extensions: in phpspec.yml and registers its parts from what the
 * user wrote there. Loaded in every process of a run, workers included.
 */
interface Extension
{
    /**
     * The key under extensions: whose settings load() is handed.
     */
    public function name(): string;

    /**
     * @param array<mixed> $settings what phpspec.yml holds under the extension's key, [] when nothing
     */
    public function load(array $settings, Registrar $phpspec): void;
}
