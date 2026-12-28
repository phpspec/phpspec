<?php

use PhpSpec\Parallel\EmptyEnvironment;

describe(EmptyEnvironment::class, function () {
    it('names the empty variables for the worker, which proc_open() would leave out', function () {
        expect(EmptyEnvironment::handedOver(['A' => '', 'B' => 'b', 'C' => '']))
            ->toBe(['A' => '', 'B' => 'b', 'C' => '', 'PHPSPEC_EMPTY_ENV' => 'A,C']);
    });

    it('adds nothing when no variable is empty', function () {
        expect(EmptyEnvironment::handedOver(['B' => 'b']))->toBe(['B' => 'b']);
    });

    it('sets the named variables again, empty, and forgets the list', function () {
        putenv('PHPSPEC_EMPTY_ENV=EMPTY_ENV_SPEC_ONE,EMPTY_ENV_SPEC_TWO');

        try {
            EmptyEnvironment::restore();

            expect(getenv('EMPTY_ENV_SPEC_ONE'))->toBe('')
                ->and(getenv('EMPTY_ENV_SPEC_TWO'))->toBe('')
                ->and($_ENV['EMPTY_ENV_SPEC_ONE'])->toBe('')
                ->and($_SERVER['EMPTY_ENV_SPEC_TWO'])->toBe('')
                ->and(getenv('PHPSPEC_EMPTY_ENV'))->toBeFalse();
        } finally {
            putenv('EMPTY_ENV_SPEC_ONE');
            putenv('EMPTY_ENV_SPEC_TWO');
            unset($_ENV['EMPTY_ENV_SPEC_ONE'], $_ENV['EMPTY_ENV_SPEC_TWO'], $_SERVER['EMPTY_ENV_SPEC_ONE'], $_SERVER['EMPTY_ENV_SPEC_TWO']);
        }
    });

    it('does nothing in a process no run named variables for', function () {
        $before = getenv();

        EmptyEnvironment::restore();

        expect(getenv())->toBe($before);
    });
});
