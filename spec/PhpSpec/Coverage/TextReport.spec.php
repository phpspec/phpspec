<?php

use PhpSpec\Coverage\BranchCounts;
use PhpSpec\Coverage\TextReport;
use Symfony\Component\Console\Output\BufferedOutput;

describe(TextReport::class, function () {

    $lines = ['App/Gate.php' => [9 => 1], 'App/Bell.php' => [5 => 1, 6 => -1]];

    it('lists each file with the lines that ran, of those there are to run, and their total', function () use ($lines) {
        $output = new BufferedOutput();

        (new TextReport())->render($lines, $output);
        $text = $output->fetch();

        expect($text)->toContain('App/Gate.php ... 100.0% (1/1)' . PHP_EOL)
            ->and($text)->toContain('App/Bell.php ...  50.0% (1/2)' . PHP_EOL)
            ->and($text)->toContain('Total: 66.6% (2/3)')
            ->and($text)->not()->toContain('ranches');
    });

    it('adds the branches of each file that ran, and their total, when it is given them', function () use ($lines) {
        $output = new BufferedOutput();

        (new TextReport())->render($lines, $output, new BranchCounts(['App/Gate.php' => [9 => [4, 5]], 'App/Bell.php' => [5 => [1, 1]]]));
        $text = $output->fetch();

        expect($text)->toContain('App/Gate.php ... 100.0% (1/1), branches  80.0% (4/5)' . PHP_EOL)
            ->and($text)->toContain('App/Bell.php ...  50.0% (1/2), branches 100.0% (1/1)' . PHP_EOL)
            ->and($text)->toContain('Total: 66.6% (2/3)' . PHP_EOL . '  Branches: 83.3% (5/6)');
    });

    it('says so when it was asked for branches and no file has any', function () use ($lines) {
        $output = new BufferedOutput();

        (new TextReport())->render($lines, $output, new BranchCounts([]));
        $text = $output->fetch();

        expect($text)->toContain('App/Gate.php ... 100.0% (1/1)' . PHP_EOL)
            ->and($text)->toContain('Branches: No branches found');
    });

});
