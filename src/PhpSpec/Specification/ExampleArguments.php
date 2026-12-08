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

use Closure;
use PhpSpec\Extensions\ExtensionPoints;
use PhpSpec\Extensions\ParameterResolver;
use PhpSpec\Mock\Double;
use PhpSpec\Report\DoubleLabels;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;

/**
 * @internal
 * What the closures of one example are handed for their parameters: what a
 * parameter resolver hands it, else, for one typed with a class or interface,
 * a double of the type; the same for every closure that names the parameter
 * alike. A this() puts what it takes on $this under the names too, unless a
 * this() has the name.
 */
final class ExampleArguments
{
    /** @var array<string, object> */
    private array $doubles = [];

    /** @var array<string, object> what the resolvers handed, by parameter name */
    private array $resolved = [];

    /** @var list<string> */
    private array $placed = [];

    /**
     * @param list<string> $bound the names of the example's this() values
     */
    public function __construct(
        private readonly Subject $world = new Subject(),
        private readonly array $bound = [],
    ) {}

    /**
     * @return list<object>
     */
    public function for(Closure $closure): array
    {
        return array_values($this->doublesFor($closure));
    }

    /**
     * @return list<object>
     */
    public function forThis(Closure $closure): array
    {
        $doubles = $this->doublesFor($closure);

        foreach (array_diff_key($doubles, array_flip($this->bound)) as $name => $double) {
            $this->world->$name = $double;
            $this->placed[] = $name;
        }

        return array_values($doubles);
    }

    /**
     * Takes off $this the doubles it put there, so no later example finds one
     * that carries this example's stubs.
     */
    public function forget(): void
    {
        foreach ($this->placed as $name) {
            unset($this->world->$name);
        }
    }

    /**
     * @return array<string, object>
     */
    private function doublesFor(Closure $closure): array
    {
        $doubles = [];

        $resolvers = ExtensionPoints::resolvers();

        foreach ((new ReflectionFunction($closure))->getParameters() as $parameter) {
            $type = $parameter->getType();

            $resolved = $resolvers === [] ? null : $this->resolved($parameter, $type, $resolvers);
            if ($resolved !== null) {
                $doubles[$parameter->getName()] = $resolved;
                continue;
            }

            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $doubles[$parameter->getName()] = $this->double($parameter->getName(), $type->getName());
            }
        }

        return $doubles;
    }

    /**
     * What the first resolver to answer hands the parameter, asked once per
     * name in the example unless what it handed no longer fits the type.
     *
     * @param list<ParameterResolver> $resolvers
     */
    private function resolved(ReflectionParameter $parameter, ?ReflectionType $type, array $resolvers): ?object
    {
        $name = $parameter->getName();
        $held = $this->resolved[$name] ?? null;

        if ($held !== null && (!$type instanceof ReflectionNamedType || $type->isBuiltin() || $held instanceof ($type->getName()))) {
            return $held;
        }

        foreach ($resolvers as $resolver) {
            $value = $resolver->resolve($parameter);

            if ($value !== null) {
                return $this->resolved[$name] = $value;
            }
        }

        return null;
    }

    private function double(string $name, string $type): object
    {
        if (!isset($this->doubles[$name]) || !$this->doubles[$name] instanceof $type) {
            $this->doubles[$name] = Double::getInstance($type);
            DoubleLabels::made($this->doubles[$name], $name);
        }

        return $this->doubles[$name];
    }
}
