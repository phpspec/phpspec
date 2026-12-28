<?php

use PhpSpec\CodeGeneration\ClassGenerator;
use PhpSpec\CodeGeneration\SourceLayout;
use PhpSpec\CodeGeneration\SpecGenerator;
use PhpSpec\Configuration;
use PhpSpec\Console\Command\Pair;
use PhpSpec\Filesystem;
use Symfony\Component\Console\Tester\CommandTester;

describe(Pair::class, function () {

    beforeEach(function (Filesystem $fs) {
        allow($fs->exists(any()))->toReturn(false);
        allow($fs->isFile(any()))->toReturn(false);
        allow($fs->isDir(any()))->toReturn(false);
    });

    it('instantiates', function (Filesystem $fs) {
        $config = new Configuration();
        $cmd = new Pair(
            new SpecGenerator('spec', $fs),
            new ClassGenerator(SourceLayout::under('src'), $fs),
            $config,
        );
        expect($cmd)->toBeAnInstanceOf(Pair::class);
    });

    it('rejects non-interactive terminal', function (Filesystem $fs) {
        $config = new Configuration();
        $cmd = new Pair(
            new SpecGenerator('spec', $fs),
            new ClassGenerator(SourceLayout::under('src'), $fs),
            $config,
        );

        $tester = new CommandTester($cmd);
        $exitCode = $tester->execute([], ['interactive' => false]);
        expect($exitCode)->toBe(1)
            ->and($tester->getDisplay())->toContain('interactive terminal');
    });
});
