<?php

use PhpSpec\Coverage\CoverageAdapter;
use PhpSpec\Coverage\Driver\PcovDriver;
use PhpSpec\Coverage\Driver\TurbocovDriver;
use PhpSpec\Coverage\Driver\XdebugDriver;

describe(CoverageAdapter::class, function () {

    it('makes the driver of its engine', function () {
        expect(CoverageAdapter::Pcov->driver())->toBeAnInstanceOf(PcovDriver::class)
            ->and(CoverageAdapter::Xdebug->driver())->toBeAnInstanceOf(XdebugDriver::class)
            ->and(CoverageAdapter::Turbocov->driver())->toBeAnInstanceOf(TurbocovDriver::class);
    });

    it('switches its engine on for a child process, and off the other it could be loaded beside', function () {
        expect(CoverageAdapter::Pcov->ini())->toBe(['pcov.enabled=1', 'xdebug.mode=off'])
            ->and(CoverageAdapter::Xdebug->ini())->toBe(['xdebug.mode=coverage', 'pcov.enabled=0'])
            ->and(CoverageAdapter::Turbocov->ini())->toBe(['turbocov.enabled=1']);
    });

    it('names the settings that say what its engine records, which a child takes from the process starting it', function () {
        expect(CoverageAdapter::Pcov->inherited())->toBe(['pcov.directory', 'pcov.exclude'])
            ->and(CoverageAdapter::Xdebug->inherited())->toBe([])
            ->and(CoverageAdapter::Turbocov->inherited())->toBe(['turbocov.collect_paths', 'turbocov.exclude_paths', 'turbocov.exclude_pattern', 'turbocov.branches']);
    });

    it('says what a run that wanted coverage needs when its engine cannot collect', function () {
        expect(CoverageAdapter::Pcov->refusal())->toBe('Code coverage requires PCOV enabled')
            ->and(CoverageAdapter::Xdebug->refusal())->toBe('Code coverage requires Xdebug with coverage mode enabled')
            ->and(CoverageAdapter::Turbocov->refusal())->toBe('Code coverage requires turbocov enabled');
    });

    it('names the same command under its engine as the remedy', function () {
        expect(CoverageAdapter::Pcov->remedy('vendor/bin/phpspec run --coverage'))->toBe('php -d pcov.enabled=1 vendor/bin/phpspec run --coverage')
            ->and(CoverageAdapter::Xdebug->remedy('vendor/bin/phpspec run --coverage'))->toBe('XDEBUG_MODE=coverage vendor/bin/phpspec run --coverage')
            ->and(CoverageAdapter::Turbocov->remedy('vendor/bin/phpspec run --coverage'))->toBe('php -d turbocov.enabled=1 vendor/bin/phpspec run --coverage');
    });

});
