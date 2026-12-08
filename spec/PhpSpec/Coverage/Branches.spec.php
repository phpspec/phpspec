<?php

use PhpSpec\Coverage\Branches;

describe(Branches::class, function () {

    it('counts the branches that ran, of those it was told of, by the line of each file they start on', function () {
        $branches = new Branches();
        $branches->saw('/app/src/Gate.php', 'App\Gate::answer', [[9, 9], [9, 9], [9, 9], [9, 9]], [0, 1, 3]);
        $branches->saw('/app/src/Gate.php', '{main}', [[12, 12]], []);
        $branches->saw('/app/src/Bell.php', 'App\Bell::ring', [[5, 6]], [0]);

        expect($branches->byLine())->toBe([
            '/app/src/Gate.php' => [9 => [3, 4], 12 => [0, 1]],
            '/app/src/Bell.php' => [5 => [1, 1]],
        ]);
    });

    it('is empty until it is told of a branch', function () {
        $branches = new Branches();

        expect($branches->isEmpty())->toBeTrue();

        $branches->saw('/app/src/Gate.php', '{main}', [[12, 12]], []);

        expect($branches->isEmpty())->toBeFalse();
    });

    it('counts a branch as run when it ran in any recording merged into it', function () {
        $one = new Branches();
        $one->saw('/app/src/Gate.php', 'App\Gate::answer', [[9, 9], [9, 9], [9, 9], [9, 9]], [0, 1, 3]);
        $other = new Branches();
        $other->saw('/app/src/Gate.php', 'App\Gate::answer', [[9, 9], [9, 9], [9, 9], [9, 9]], [0, 2, 3]);
        $other->saw('/app/src/Bell.php', 'App\Bell::ring', [[5, 6]], []);

        $one->merge($other);

        expect($one->byLine())->toBe([
            '/app/src/Gate.php' => [9 => [4, 4]],
            '/app/src/Bell.php' => [5 => [0, 1]],
        ]);
    });

    it('tells a function compiled two ways apart by the lines of its branches, each counted once', function () {
        $one = new Branches();
        $one->saw('/app/src/Gate.php', 'App\Gate::answer', [[9, 9], [10, 10], [10, 10], [12, 12]], [0, 2]);
        $other = new Branches();
        $other->saw('/app/src/Gate.php', 'App\Gate::answer', [[9, 9], [10, 10], [12, 12]], [0, 1, 2]);

        $one->merge($other);

        expect($one->byLine())->toBe(['/app/src/Gate.php' => [9 => [1, 1], 10 => [2, 2], 12 => [1, 1]]]);
    });

    it('takes up what another process recorded, handed over as plain values', function () {
        $worker = new Branches();
        $worker->saw('/app/src/Gate.php', 'App\Gate::answer', [[9, 9], [9, 9], [9, 9], [9, 9]], [0, 2, 3]);
        $state = json_decode((string) json_encode($worker->toArray()), true);
        $parent = new Branches();
        $parent->saw('/app/src/Gate.php', 'App\Gate::answer', [[9, 9], [9, 9], [9, 9], [9, 9]], [1]);

        $parent->apply($state);

        expect($parent->byLine())->toBe(['/app/src/Gate.php' => [9 => [4, 4]]]);
    });

    it('ignores state that is not what it hands over', function () {
        $branches = new Branches();

        $branches->apply(['/app/src/Gate.php' => ['App\Gate::answer' => 'nonsense'], 7 => null]);

        expect($branches->byLine())->toBe([]);
    });

});
