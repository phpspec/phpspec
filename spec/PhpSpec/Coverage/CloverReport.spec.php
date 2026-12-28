<?php

use PhpSpec\Coverage\BranchCounts;
use PhpSpec\Coverage\CloverReport;

describe(CloverReport::class, function () {

    beforeEach(function () {
        $this->path = sys_get_temp_dir() . '/phpspec_clover_' . bin2hex(random_bytes(8)) . '.xml';
    });

    afterEach(function () {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    });

    $lines = ['App/Gate.php' => [9 => 1], 'App/Bell.php' => [5 => 1, 6 => -1]];

    it('counts the statements of each file that ran, and of all', function () use ($lines) {
        (new CloverReport())->render($lines, $this->path);

        $xml = (string) file_get_contents($this->path);
        expect($xml)->toContain('<line num="6" type="stmt" count="0"/>')
            ->and($xml)->toContain('<metrics statements="2" coveredstatements="1"/>')
            ->and($xml)->toContain('<metrics statements="3" coveredstatements="2"/>')
            ->and($xml)->not()->toContain('conditionals');
    });

    it('counts the branches too when it is given them, none for a file without any', function () use ($lines) {
        (new CloverReport())->render($lines, $this->path, new BranchCounts(['App/Gate.php' => [9 => [3, 4]]]));

        $xml = (string) file_get_contents($this->path);
        expect($xml)->toContain('<metrics statements="1" coveredstatements="1" conditionals="4" coveredconditionals="3"/>')
            ->and($xml)->toContain('<metrics statements="2" coveredstatements="1" conditionals="0" coveredconditionals="0"/>')
            ->and($xml)->toContain('<metrics statements="3" coveredstatements="2" conditionals="4" coveredconditionals="3"/>');
    });

});
