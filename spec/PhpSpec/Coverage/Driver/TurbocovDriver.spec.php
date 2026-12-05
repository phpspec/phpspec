<?php

use PhpSpec\Coverage\CoverageAdapter;
use PhpSpec\Coverage\CoverageData;
use PhpSpec\Coverage\CoverageDriver;
use PhpSpec\Coverage\CoverageRegistry;
use PhpSpec\Coverage\Driver\TurbocovDriver;
use PhpSpec\Coverage\LivePhpRuntime;

describe(TurbocovDriver::class, function () {

    it('is a coverage driver', function () {
        expect(new TurbocovDriver())->toBeAnInstanceOf(CoverageDriver::class);
    });

    $probe = (string) realpath(__DIR__ . '/../../../../src/PhpSpec/Coverage/CoverageData.php');
    $php = new LivePhpRuntime();
    $collectsTheProbe = $php->enabled(CoverageAdapter::Turbocov) && $php->turbocovProblem() === null && $php->turbocovCollects(dirname($probe));

    // A cycle takes what turbocov recorded, which would empty a live
    // collection, so these run only when none is in progress.
    if ($collectsTheProbe && CoverageRegistry::collector() === null) {

        it('reports the lines a cycle executed as 1 and the executable lines it did not reach as -1', function () use ($probe) {
            $driver = new TurbocovDriver();

            $driver->start();
            CoverageData::countLines([1 => 1, 2 => -2]);
            $data = $driver->stop();

            expect($data)->toHaveKey($probe);
            expect($data[$probe])->toContain(1);
            expect($data[$probe])->toContain(-1);
            $values = array_values(array_unique(array_merge(...array_values($data))));
            sort($values);
            expect($values)->toBe([-1, 1]);
        });

        it('starts each cycle from nothing', function () use ($probe) {
            $driver = new TurbocovDriver();

            $driver->start();
            CoverageData::countLines([1 => 1]);
            $driver->stop();
            $driver->start();
            $data = $driver->stop();

            expect(array_filter($data[$probe] ?? [], fn (int $hit) => $hit > 0))->toBe([]);
        });

        it('reports the executable lines a file did not reach once, in the first cycle to end with it loaded', function () use ($probe) {
            $driver = new TurbocovDriver();

            $driver->start();
            CoverageData::countLines([1 => 1]);
            $first = $driver->stop();
            $driver->start();
            CoverageData::countLines([1 => 1]);
            $second = $driver->stop();

            expect($first[$probe])->toContain(-1);
            expect(array_values(array_unique($second[$probe])))->toBe([1]);
        });

        it('keeps what it recorded across a pause, for the next stop', function () use ($probe) {
            $driver = new TurbocovDriver();

            $driver->start();
            CoverageData::countLines([1 => 1]);
            $driver->pause();
            $data = $driver->stop();

            expect($data[$probe])->toContain(1);
        });

        it('records nothing while paused', function () use ($probe) {
            $driver = new TurbocovDriver();

            $driver->start();
            $driver->pause();
            CoverageData::countLines([1 => 1]);
            $data = $driver->stop();

            expect(array_filter($data[$probe] ?? [], fn (int $hit) => $hit > 0))->toBe([]);
        });

        it('adds what it records after a pause to what it recorded before it', function () use ($probe) {
            $ranBy = function (array ...$calls) use ($probe): array {
                $driver = new TurbocovDriver();

                foreach ($calls as $lines) {
                    $driver->start();
                    CoverageData::countLines($lines);
                    $driver->pause();
                }

                $ran = array_keys($driver->stop()[$probe], 1, true);
                sort($ran);

                return $ran;
            };
            $skipping = $ranBy([1 => -2]);
            $counting = $ranBy([1 => 1]);
            $both = array_values(array_unique([...$skipping, ...$counting]));
            sort($both);

            expect(array_diff($skipping, $counting))->not()->toBe([]);
            expect(array_diff($counting, $skipping))->not()->toBe([]);
            expect($ranBy([1 => -2], [1 => 1]))->toBe($both);
        });

    }

});
