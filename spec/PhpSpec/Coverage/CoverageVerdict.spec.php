<?php

use PhpSpec\Coverage\CoverageVerdict;
use PhpSpec\Coverage\Percentage;

describe(CoverageVerdict::class, function () {
    it('is met with no threshold to fall short of', function () {
        expect((new CoverageVerdict(new Percentage(1, 10)))->met())->toBeTrue();
    });

    it('is met when the covered lines reach the threshold, and only then', function () {
        expect((new CoverageVerdict(new Percentage(29, 100), 29.0))->met())->toBeTrue()
            ->and((new CoverageVerdict(new Percentage(2502, 2503), 100.0))->met())->toBeFalse();
    });

    it('cannot be met while a source file with no coverage recorded is missing from the count', function () {
        $verdict = new CoverageVerdict(new Percentage(1, 1), 100.0, ['src/Untested.php']);

        expect($verdict->met())->toBeFalse()
            ->and($verdict->exitCode())->toBe(1);
    });

    it('is met only when the branches that ran reach their threshold too, when it was given one', function () {
        $lines = new Percentage(95, 100);

        expect((new CoverageVerdict($lines, 90.0, branches: new Percentage(8, 10), requiredBranches: 80.0))->met())->toBeTrue()
            ->and((new CoverageVerdict($lines, 90.0, branches: new Percentage(7, 10), requiredBranches: 80.0))->met())->toBeFalse()
            ->and((new CoverageVerdict($lines, branches: new Percentage(7, 10), requiredBranches: 80.0))->exitCode())->toBe(1)
            ->and((new CoverageVerdict($lines, 90.0, branches: new Percentage(1, 10)))->met())->toBeTrue()
            ->and((new CoverageVerdict(new Percentage(1, 100), 90.0, branches: new Percentage(10, 10), requiredBranches: 80.0))->met())->toBeFalse();
    });

    it('cannot meet a threshold for branches either while a source file is missing from the count', function () {
        $verdict = new CoverageVerdict(new Percentage(95, 100), unrecorded: ['src/Broken.php'], branches: new Percentage(10, 10), requiredBranches: 80.0);

        expect($verdict->branchesMet())->toBeFalse()
            ->and($verdict->exitCode())->toBe(1);
    });

    it('cannot meet a threshold for branches when none were recorded', function () {
        $verdict = new CoverageVerdict(new Percentage(95, 100), requiredBranches: 80.0);

        expect($verdict->met())->toBeFalse()
            ->and($verdict->branchesMet())->toBeFalse()
            ->and($verdict->shownBranches())->toBeNull();
    });

    it('shows the branches cut to the places their threshold is written to', function () {
        $verdict = new CoverageVerdict(new Percentage(95, 100), branches: new Percentage(2502, 2503), requiredBranches: 99.95);

        expect([$verdict->shownBranches(), $verdict->shownRequiredBranches(), $verdict->branchesMet()])->toBe(['99.96', '99.95', true])
            ->and((new CoverageVerdict(new Percentage(95, 100), branches: new Percentage(2, 3)))->shownBranches())->toBe('66.6')
            ->and((new CoverageVerdict(new Percentage(95, 100), branches: new Percentage(2, 3)))->shownRequiredBranches())->toBeNull();
    });

    it('shows the percentage cut to the places the threshold is written to, so it reads below it exactly when it is', function () {
        $short = new CoverageVerdict(new Percentage(2502, 2503), 100.0);
        $fine = new CoverageVerdict(new Percentage(2502, 2503), 99.95);

        expect([$short->shown(), $short->shownRequired()])->toBe(['99.9', '100.0'])
            ->and([$fine->shown(), $fine->shownRequired()])->toBe(['99.96', '99.95'])
            ->and((new CoverageVerdict(new Percentage(2, 3)))->shown())->toBe('66.6');
    });
});
