<?php

use PhpSpec\Coverage\Percentage;

describe(Percentage::class, function () {
    it('is cut to the places asked, never rounded up to more than was covered', function () {
        expect((new Percentage(2502, 2503))->cut())->toBe('99.9')
            ->and((new Percentage(2502, 2503))->cut(2))->toBe('99.96')
            ->and((new Percentage(2, 3))->cut())->toBe('66.6')
            ->and((new Percentage(1, 1))->cut())->toBe('100.0')
            ->and((new Percentage(29, 100))->cut())->toBe('29.0');
    });

    it('is nothing of nothing, which reaches no threshold above zero', function () {
        expect((new Percentage(0, 0))->cut())->toBe('0.0')
            ->and((new Percentage(0, 0))->value())->toBe(0.0)
            ->and((new Percentage(0, 0))->reaches(100.0))->toBeFalse()
            ->and((new Percentage(0, 0))->reaches(0.0))->toBeTrue();
    });

    it('reaches a threshold by the counts, with no float in the way', function () {
        expect((new Percentage(29, 100))->reaches(29.0))->toBeTrue()
            ->and((new Percentage(9018, 10000))->reaches(90.18))->toBeTrue()
            ->and((new Percentage(161, 250))->reaches(64.4))->toBeTrue()
            ->and((new Percentage(9017, 10000))->reaches(90.18))->toBeFalse()
            ->and((new Percentage(2502, 2503))->reaches(99.95))->toBeTrue()
            ->and((new Percentage(2502, 2503))->reaches(100.0))->toBeFalse();
    });

    it('is complete only when every line is covered', function () {
        expect((new Percentage(3, 3))->complete())->toBeTrue()
            ->and((new Percentage(2502, 2503))->complete())->toBeFalse();
    });
});
