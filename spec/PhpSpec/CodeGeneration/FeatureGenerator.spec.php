<?php

use PhpSpec\CodeGeneration\FeatureGenerator;

describe(FeatureGenerator::class, function () {

    it('produces valid Gherkin with a Feature and a Scenario', function () {
        $content = (new FeatureGenerator())->skeleton('User adds tasks');

        expect($content)->toContain('Feature: User adds tasks')
            ->and($content)->toContain('Scenario:')
            ->and($content)->toContain('Given ')
            ->and($content)->toContain('Then ');
    });

    it('ends every line with a line feed alone, whatever line ending its own source was checked out with', function () {
        $content = (new FeatureGenerator())->skeleton('User adds tasks');

        expect($content)->toContain("\n")
            ->and($content)->not()->toContain("\r");
    });

    it('derives a human title from a feature file path', function () {
        expect(FeatureGenerator::titleFromPath('features/user_adds_tasks.feature'))->toBe('User adds tasks');
    });

});
