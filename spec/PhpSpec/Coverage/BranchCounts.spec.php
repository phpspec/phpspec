<?php

use PhpSpec\Coverage\BranchCounts;

describe(BranchCounts::class, function () {

    $counts = new BranchCounts(['App/Gate.php' => [9 => [3, 4], 12 => [0, 1]], 'App/Bell.php' => [5 => [1, 1]]]);

    it('tells the share of a file\'s branches that ran, and has none to tell for a file without branches', function () use ($counts) {
        expect([$counts->of('App/Gate.php')?->covered, $counts->of('App/Gate.php')?->executable])->toBe([3, 5])
            ->and($counts->of('App/Gate.php')?->cut())->toBe('60.0')
            ->and($counts->of('App/Other.php'))->toBeNull();
    });

    it('tells the share of all the branches that ran', function () use ($counts) {
        expect([$counts->total()->covered, $counts->total()->executable])->toBe([4, 6])
            ->and((new BranchCounts([]))->total()->executable)->toBe(0);
    });

    it('tells how many branches did not run, of how many, on each line of a file that holds one', function () use ($counts) {
        expect($counts->missedOn('App/Gate.php'))->toBe([9 => [1, 4], 12 => [1, 1]])
            ->and($counts->missedOn('App/Bell.php'))->toBe([])
            ->and($counts->missedOn('App/Other.php'))->toBe([]);
    });

});
