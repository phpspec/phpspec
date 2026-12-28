<?php

use PhpSpec\Coverage\BranchDriver;
use PhpSpec\Coverage\CoverageAdapter;
use PhpSpec\Coverage\CoverageData;
use PhpSpec\Coverage\CoverageDriver;
use PhpSpec\Coverage\CoverageRegistry;
use PhpSpec\Coverage\Driver\TurbocovDriver;
use PhpSpec\Coverage\LivePhpRuntime;

describe(TurbocovDriver::class, function () {

    it('is a coverage driver, one that can tell of branches', function () {
        expect(new TurbocovDriver())->toBeAnInstanceOf(CoverageDriver::class)
            ->and(new TurbocovDriver())->toBeAnInstanceOf(BranchDriver::class);
    });

    if (!filter_var(ini_get('turbocov.branches'), FILTER_VALIDATE_BOOL)) {

        it('has no branches to tell of while turbocov is not recording them', function () {
            expect((new TurbocovDriver())->branches())->toBeNull();
        });

    }

    $probe = (string) realpath(__DIR__ . '/../../../../src/PhpSpec/Coverage/CoverageData.php');
    $php = new LivePhpRuntime();
    $collectsTheProbe = $php->enabled(CoverageAdapter::Turbocov) && $php->turbocovProblem() === null && $php->turbocovCollects(dirname($probe));

    // A cycle takes what turbocov recorded, which would empty a live
    // collection, so these run only when none is in progress.
    if ($collectsTheProbe && CoverageRegistry::collector() === null && filter_var(ini_get('turbocov.branches'), FILTER_VALIDATE_BOOL)) {

        it('tells the branches that ran, across its cycles and its pauses, of all those of the files loaded', function () use ($probe) {
            $ranOf = static fn(TurbocovDriver $driver): array => array_map(array_sum(...), [array_column($driver->branches()?->byLine()[$probe] ?? [], 0), array_column($driver->branches()?->byLine()[$probe] ?? [], 1)]);
            $driver = new TurbocovDriver();

            $driver->start();
            CoverageData::countLines([1 => -2]);
            $driver->pause();
            $afterOne = $ranOf($driver);
            $driver->start();
            CoverageData::countLines([1 => 1]);
            $driver->stop();
            $afterBoth = $ranOf($driver);

            expect($afterOne[0])->toBeGreaterThan(0)
                ->and($afterBoth[0])->toBeGreaterThan($afterOne[0])
                ->and($afterBoth[1])->toBe($afterOne[1])
                ->and($afterBoth[1])->toBeGreaterThan($afterBoth[0]);
        });

    }

    if ($collectsTheProbe && CoverageRegistry::collector() === null) {

        it('reports the lines a cycle executed as 1 and the executable lines it did not reach as -1', function () use ($probe) {
            $driver = new TurbocovDriver();

            $driver->start();
            CoverageData::countLines([1 => 1, 2 => -2]);
            $data = $driver->stop();

            expect($data)->toHaveKey($probe)
                ->and($data[$probe])->toContain(1)
                ->and($data[$probe])->toContain(-1);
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

            expect($first[$probe])->toContain(-1)
                ->and(array_values(array_unique($second[$probe])))->toBe([1]);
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

            expect(array_diff($skipping, $counting))->not()->toBe([])
                ->and(array_diff($counting, $skipping))->not()->toBe([])
                ->and($ranBy([1 => -2], [1 => 1]))->toBe($both);
        });

    }

});
