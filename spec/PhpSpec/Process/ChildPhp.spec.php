<?php

use PhpSpec\Process\ChildPhp;

describe(ChildPhp::class, function () {

    it('reports the fatal error a piece of code ends on, in its own words', function () {
        expect((new ChildPhp())->fatalOf('class Probed implements \UnitEnum {}'))->toBe('Non-enum class Probed cannot implement interface UnitEnum');
        expect((new ChildPhp())->fatalOf('class Probed implements \Traversable {}'))->toBe('Class Probed must implement interface Traversable as part of either Iterator or IteratorAggregate');
    });

    it('gives what a piece of code prints, given the input it reads', function () {
        expect((new ChildPhp())->printedBy('echo strtoupper((string) stream_get_contents(STDIN));', 'quiet'))->toBe('QUIET');
    });

    it('gives what the code printed before a fatal error, and none of the error', function () {
        expect((new ChildPhp())->printedBy('echo "before"; undefined_function();'))->toBe('before');
    });

    it('reports nothing for code that ends without one', function () {
        expect((new ChildPhp())->fatalOf('trigger_error("only a warning", E_USER_WARNING);'))->toBeNull();
    });
});
