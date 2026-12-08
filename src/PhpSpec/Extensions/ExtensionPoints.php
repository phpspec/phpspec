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
 * @internal
 * The parameter resolvers and example hooks the run's extensions registered,
 * where the examples find them. Empty unless an extension registered one, so
 * a run without any spends nothing on them.
 */
final class ExtensionPoints
{
    /** @var list<ParameterResolver> */
    private static array $resolvers = [];

    /** @var list<ExampleHooks> */
    private static array $hooks = [];

    /**
     * @param list<ParameterResolver> $resolvers
     * @param list<ExampleHooks> $hooks
     */
    public static function use(array $resolvers, array $hooks): void
    {
        self::$resolvers = $resolvers;
        self::$hooks = $hooks;
    }

    /**
     * @return list<ParameterResolver>
     */
    public static function resolvers(): array
    {
        return self::$resolvers;
    }

    /**
     * @return list<ExampleHooks>
     */
    public static function hooks(): array
    {
        return self::$hooks;
    }

    /**
     * @return array{list<ParameterResolver>, list<ExampleHooks>}
     */
    public static function save(): array
    {
        return [self::$resolvers, self::$hooks];
    }

    /**
     * @param array{list<ParameterResolver>, list<ExampleHooks>} $state
     */
    public static function restore(array $state): void
    {
        [self::$resolvers, self::$hooks] = $state;
    }
}
