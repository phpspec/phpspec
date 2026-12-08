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

namespace PhpSpec\Parallel;

/**
 * @internal
 * The variables set to the empty string, which proc_open() leaves out of a
 * worker's environment: the run names them in one variable, and the worker
 * sets them again before anything reads them.
 */
final class EmptyEnvironment
{
    public const VARIABLE = 'PHPSPEC_EMPTY_ENV';

    /**
     * The environment to start a worker with: the one given, with the names of
     * its empty variables under PHPSPEC_EMPTY_ENV.
     *
     * @param array<string, string> $environment
     * @return array<string, string>
     */
    public static function handedOver(array $environment): array
    {
        $empty = array_keys(array_filter($environment, static fn(string $value): bool => $value === ''));

        return $empty === [] ? $environment : [...$environment, self::VARIABLE => implode(',', $empty)];
    }

    /**
     * Sets again, in this process, each variable the run named as empty.
     */
    public static function restore(): void
    {
        $names = getenv(self::VARIABLE);

        if (!is_string($names) || $names === '') {
            return;
        }

        foreach (explode(',', $names) as $name) {
            putenv($name . '=');
            $_ENV[$name] = '';
            $_SERVER[$name] = '';
        }

        putenv(self::VARIABLE);
        unset($_ENV[self::VARIABLE], $_SERVER[self::VARIABLE]);
    }
}
