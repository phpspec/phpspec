<?php

use PhpSpec\CodeGeneration\SpecGenerator;
use PhpSpec\Filesystem;

describe(SpecGenerator::class, function () {

    this('generator', fn(Filesystem $fs) => new SpecGenerator('spec', $fs));

    it("instantiates", function () {
        expect($this->generator)->toBeAnInstanceOf(SpecGenerator::class);
    });

    it("exposes its spec path", function (Filesystem $fs) {
        $generator = new SpecGenerator('custom-specs', $fs);
        expect($generator->getSpecPath())->toBe('custom-specs');
    });

    it("writes spec file when it does not exist", function (Filesystem $fs) {
        allow($fs->exists(any()))->toReturnUsing(fn(string $path) => match (true) {
            str_ends_with($path, '.spec.php') => false,
            default => true,
        });
        expect($fs->write(cetera()))->toBeCalled();

        $this->generator->generate('Calculator');
    });

    it("creates directory when it does not exist", function (Filesystem $fs) {
        allow($fs->exists(any()))->toReturn(false);
        expect($fs->mkdir(any()))->toBeCalled()
            ->and($fs->write(cetera()))->toBeCalled();

        $this->generator->generate('App/Service');
    });

    it("ends the spec file with a newline", function (Filesystem $fs) {
        allow($fs->mkdir(any()));
        allow($fs->exists(any()))->toReturn(false);
        expect($fs->write(any(), satisfy(fn (string $content) => str_ends_with($content, "\n"))))->toBeCalled();

        $this->generator->generate('Calculator');
    });

    it("ends every line with a line feed alone, whatever line ending its own source was checked out with", function () {
        $skeleton = $this->generator->skeleton('Calculator');

        expect($skeleton)->toContain("\n")
            ->and($skeleton)->not()->toContain("\r");
    });

    it("keeps the newline at the end of a spec it grows by an example", function () {
        $grown = $this->generator->withExample($this->generator->skeleton('Calculator'), 'Calculator', 'add');

        expect($grown)->toEndWith("\n")
            ->and($grown)->toContain("it(\"should add\"");
    });

    it("returns true when it creates the spec file", function (Filesystem $fs) {
        allow($fs->write(cetera()));
        allow($fs->mkdir(any()));
        allow($fs->exists(any()))->toReturn(false);

        expect($this->generator->generate('Calculator'))->toBe(true);
    });

    it("returns false when the spec file already exists", function (Filesystem $fs) {
        allow($fs->exists(any()))->toReturn(true);

        expect($this->generator->generate('Existing'))->toBe(false);
    });

    it("adds example for a method to existing spec", function (Filesystem $fs) {
        $specPath = getcwd() . DIRECTORY_SEPARATOR . 'spec' . DIRECTORY_SEPARATOR . 'Calculator.spec.php';

        allow($fs->exists($specPath))->toReturn(true);
        allow($fs->read($specPath))->toReturn(<<<'PHP'
        <?php

        describe(Calculator::class, function() {
            this("calculator", fn() => new Calculator());
            it("instantiates", fn() => expect($this->calculator)->toBeAnInstanceOf(Calculator::class));
        });
        PHP);
        expect($fs->write($specPath, any()))->toBeCalled();

        $this->generator->addExample('Calculator', 'add');
    });

    it("includes method name in added example", function (Filesystem $fs) {
        $specPath = getcwd() . DIRECTORY_SEPARATOR . 'spec' . DIRECTORY_SEPARATOR . 'Calculator.spec.php';
        $written = null;

        allow($fs->exists($specPath))->toReturn(true);
        allow($fs->read($specPath))->toReturn(<<<'PHP'
        <?php

        describe(Calculator::class, function() {
            this("calculator", fn() => new Calculator());
            it("instantiates", fn() => expect($this->calculator)->toBeAnInstanceOf(Calculator::class));
        });
        PHP);

        allow($fs->write(cetera()))->toReturnUsing(function () use (&$written) {
            $written = func_get_args()[1] ?? null;
        });

        $this->generator->addExample('Calculator', 'add');

        expect($written)->toContain('should add')
            ->and($written)->toContain('$this->calculator->add()');
    });

    it("returns true when an example is added", function (Filesystem $fs) {
        allow($fs->write(cetera()));
        $specPath = getcwd() . DIRECTORY_SEPARATOR . 'spec' . DIRECTORY_SEPARATOR . 'Calculator.spec.php';

        allow($fs->exists($specPath))->toReturn(true);
        allow($fs->read($specPath))->toReturn(<<<'PHP'
        <?php

        describe(Calculator::class, function() {
            this("calculator", fn() => new Calculator());
            it("instantiates", fn() => expect($this->calculator)->toBeAnInstanceOf(Calculator::class));
        });
        PHP);

        expect($this->generator->addExample('Calculator', 'add'))->toBe(true);
    });

    it("does not add a duplicate example for the same method", function (Filesystem $fs) {
        $specPath = getcwd() . DIRECTORY_SEPARATOR . 'spec' . DIRECTORY_SEPARATOR . 'Calculator.spec.php';

        allow($fs->exists($specPath))->toReturn(true);
        allow($fs->read($specPath))->toReturn(<<<'PHP'
        <?php

        describe(Calculator::class, function() {
            this("calculator", fn() => new Calculator());
            it("instantiates", fn() => expect($this->calculator)->toBeAnInstanceOf(Calculator::class));

            it("should add", fn() => expect($this->calculator->add())->toBe(null));
        });
        PHP);

        expect($this->generator->addExample('Calculator', 'add'))->toBe(false)
            ->and($fs->write($specPath, ''))->not()->toBeCalled();
    });

    it("does not add example when spec file does not exist", function (Filesystem $fs) {
        allow($fs->exists(any()))->toReturn(false);

        expect($this->generator->addExample('Missing', 'foo'))->toBe(false);

        expect($fs->write('', ''))->not()->toBeCalled();
    });

    it("does nothing when spec file has no closing marker", function (Filesystem $fs) {
        $specPath = getcwd() . DIRECTORY_SEPARATOR . 'spec' . DIRECTORY_SEPARATOR . 'Broken.spec.php';

        allow($fs->exists($specPath))->toReturn(true);
        allow($fs->read($specPath))->toReturn('<?php // no closing marker');

        expect($this->generator->addExample('Broken', 'foo'))->toBe(false);

        expect($fs->write($specPath, ''))->not()->toBeCalled();
    });

    it("does nothing when spec file already exists", function (Filesystem $fs) {
        $expectedPath = getcwd() . DIRECTORY_SEPARATOR . 'spec' . DIRECTORY_SEPARATOR . 'Existing.spec.php';

        allow($fs->exists($expectedPath))->toReturn(true);

        $this->generator->generate('Existing');

        expect($fs->write($expectedPath, ''))->not()->toBeCalled();
    });

    it('drafts a spec skeleton without touching disk', function () {
        $content = $this->generator->skeleton('App/Basket');

        expect($content)->toContain('use App\\Basket;')
            ->and($content)->toContain('describe(Basket::class')
            ->and($content)->toContain('this("basket"')
            ->and($content)->toContain('it("instantiates"');
    });

    it('drafts an added example into given content without touching disk', function () {
        $content = $this->generator->skeleton('App/Basket');

        $grown = $this->generator->withExample($content, 'App/Basket', 'total');

        expect($grown)->toContain('it("should total"')
            ->and($grown)->toContain('$this->basket->total()');
    });

    it('drafts nothing when the method is already exemplified', function () {
        $content = $this->generator->skeleton('App/Basket');
        $grown = $this->generator->withExample($content, 'App/Basket', 'total');

        expect($this->generator->withExample((string) $grown, 'App/Basket', 'total'))->toBeNull();
    });

});
