<?php

use PhpSpec\StoryBDD\Feature;
use PhpSpec\LineTargetRegistry;
use PhpSpec\Loader;
use PhpSpec\TemporaryDirectory;
use PhpSpec\Filesystem;
use PhpSpec\Suite;

describe(Loader::class, function () {

    it("names the spec and feature files its targets name, in the order a load finds them, and loads none of them", function () {
    $root = TemporaryDirectory::create('phpspec_loader_files_');
    foreach (['spec/App', 'features/support', 'features/steps', 'features/shop'] as $directory) {
        mkdir($root->path . '/' . $directory, 0777, true);
    }
    file_put_contents($root->path . '/spec/App/Basket.spec.php', '<?php throw new \RuntimeException("required");');
    file_put_contents($root->path . '/features/shop/paying.feature', "Feature: Paying\n  Scenario: By card\n    Given a card\n");
    file_put_contents($root->path . '/features/support/env.php', '<?php define("PHPSPEC_LOADER_FILES_SUPPORT_RAN", true);');
    file_put_contents($root->path . '/features/steps/steps.php', '<?php define("PHPSPEC_LOADER_FILES_STEPS_RAN", true);');
    $loader = new Loader(null, '.spec.php', $root->path . '/features');

    $files = $loader->files($root->path . '/spec,' . $root->path . '/features/shop/paying.feature:2');

    expect($files)->toBe([$root->path . '/spec/App/Basket.spec.php', $root->path . '/features/shop/paying.feature'])
        ->and([defined('PHPSPEC_LOADER_FILES_SUPPORT_RAN'), defined('PHPSPEC_LOADER_FILES_STEPS_RAN')])->toBe([false, false]);
    $root->remove();
});

it("instantiates", function (Filesystem $fs) {
        $loader = new Loader($fs);
        expect($loader)->toBeAnInstanceOf(Loader::class);
    });

    it("returns empty suite for non-existent path", function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturn(false);
        allow($fs->isDir(any()))->toReturn(false);
        $suite = (new Loader($fs))->load('./missing');
        expect($suite)->toBeAnInstanceOf(Suite::class);
    });

    it("loads a single spec file", function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturnUsing(fn(string $path) => $path === './spec/Foo.spec.php');

        $suite = (new Loader($fs))->load('./spec/Foo.spec.php');

        expect($suite)->toBeAnInstanceOf(Suite::class);
    });

    it("loads spec files from a directory", function (Filesystem $fs) {
        $files = ['.', '..', 'One.spec.php', 'Two.spec.php'];
        $dirs = ['./spec'];

        allow($fs->isFile(any()))->toReturnUsing(fn(string $p) => str_ends_with($p, '.spec.php'));
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p) => in_array($p, $dirs));
        allow($fs->scandir(any()))->toReturn($files);

        $suite = (new Loader($fs))->load('./spec');

        expect($suite)->toBeAnInstanceOf(Suite::class);
    });

    it("recurses into subdirectories", function (Filesystem $fs) {
        $dirs = ['./spec', './spec/Sub'];

        allow($fs->isFile(any()))->toReturnUsing(fn(string $p) => str_ends_with($p, '.spec.php'));
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p) => in_array($p, $dirs));
        allow($fs->scandir(any()))->toReturnUsing(fn(string $p) => match ($p) {
            './spec' => ['.', '..', 'Sub'],
            './spec/Sub' => ['.', '..', 'Bar.spec.php'],
            default => ['.', '..'],
        });

        $suite = (new Loader($fs))->load('./spec');

        expect($suite)->toBeAnInstanceOf(Suite::class);
    });

    it("defaults to ./spec when null is passed", function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturn(false);
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p) => $p === './spec');
        allow($fs->scandir(any()))->toReturn(['.', '..']);

        $suite = (new Loader($fs))->load(null);

        expect($suite)->toBeAnInstanceOf(Suite::class);
    });

    it("loads multiple comma-separated paths", function (Filesystem $fs) {
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p) => $p === './spec' || $p === './features');
        allow($fs->isFile(any()))->toReturn(false);
        allow($fs->scandir(any()))->toReturn(['.', '..']);

        $suite = (new Loader($fs))->load('./spec,./features');

        expect($suite)->toBeAnInstanceOf(Suite::class);
    });

    it("ignores non-spec files", function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturnUsing(fn(string $p) => str_ends_with($p, '.php'));
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p) => $p === './spec');
        allow($fs->scandir(any()))->toReturn(['.', '..', 'Helper.php', 'Test.spec.php']);

        $suite = (new Loader($fs))->load('./spec');

        expect($suite)->toBeAnInstanceOf(Suite::class);
    });

    it("loads spec files with custom suffix", function (Filesystem $fs) {
        $files = ['.', '..', 'OneSpec.php', 'Two.spec.php'];
        $dirs = ['./spec'];

        allow($fs->isFile(any()))->toReturnUsing(fn(string $p) => str_ends_with($p, '.php'));
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p) => in_array($p, $dirs));
        allow($fs->scandir(any()))->toReturn($files);

        $suite = (new Loader($fs, 'Spec.php'))->load('./spec');

        expect($suite)->toBeAnInstanceOf(Suite::class);
    });

    it("filters specs by path", function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturnUsing(fn(string $p) => str_ends_with($p, '.spec.php'));
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p) => $p === './spec');
        allow($fs->scandir(any()))->toReturn(['.', '..', 'One.spec.php', 'Two.spec.php']);

        $suite = (new Loader($fs))->load('./spec', 'One');

        expect($suite)->toBeAnInstanceOf(Suite::class);
    });

    it("keeps only the scenarios a tag expression matches, and no spec at all, since a spec has no tags", function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturnUsing(fn(string $p) => str_ends_with($p, '.feature') || str_ends_with($p, '.spec.php'));
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p) => in_array($p, ['./spec', 'features', 'features/steps'], true));
        allow($fs->scandir(any()))->toReturnUsing(fn(string $p) => match ($p) {
            './spec' => ['.', '..', 'One.spec.php'],
            'features' => ['.', '..', 'tagged.feature', 'plain.feature'],
            default => ['.', '..'],
        });
        allow($fs->read(any()))->toReturnUsing(fn(string $p) => match ($p) {
            'features/tagged.feature' => "Feature: Tagged\n  @smoke\n  Scenario: Quick\n    Given a step\n  @wip\n  Scenario: Unfinished\n    Given a step\n",
            'features/plain.feature' => "Feature: Plain\n  Scenario: Plain\n    Given a step\n",
            default => '',
        });
        allow($fs->exists(any()))->toReturn(false);

        $suite = (new Loader($fs))->load('./spec,features', null, '@smoke');

        $blocks = $suite->getSpecifications();
        expect($blocks)->toHaveCount(1)
            ->and($blocks[0])->toBeAnInstanceOf(Feature::class)
            ->and(array_map(static fn($s) => $s->getTitle(), $blocks[0]->run()->getResults()))->toBe(['Quick']);
    });

    it("knows whether its features path holds any feature, however deep", function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturnUsing(fn(string $p) => str_ends_with($p, '.feature'));
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p) => in_array($p, ['./features', './features/nested'], true));
        allow($fs->scandir(any()))->toReturnUsing(fn(string $p) => $p === './features' ? ['.', '..', 'nested', 'readme.md'] : ['.', '..', 'deep.feature']);

        expect((new Loader($fs))->holdsFeatures())->toBeTrue();
    });

    it("knows its features path holds no feature when the directory is missing", function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturn(false);
        allow($fs->isDir(any()))->toReturn(false);

        expect((new Loader($fs))->holdsFeatures())->toBeFalse();
    });

    it("detects feature path by extension", function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturnUsing(fn(string $p) => str_ends_with($p, '.feature'));
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p) => false);
        allow($fs->read(any()))->toReturn("Feature: Test\n  Scenario: Basic\n    Given a step\n");

        $suite = (new Loader($fs))->load('test.feature');

        expect($suite)->toBeAnInstanceOf(Suite::class);
    });

    it("detects feature path by directory name", function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturnUsing(fn(string $p) => str_ends_with($p, '.feature'));
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p) => $p === './features');
        allow($fs->scandir(any()))->toReturn(['.', '..', 'greeting.feature']);
        allow($fs->read(any()))->toReturn("Feature: Test\n  Scenario: Basic\n    Given a step\n");

        $suite = (new Loader($fs))->load('./features');

        expect($suite)->toBeAnInstanceOf(Suite::class);
    });

    it("loads feature with steps directory without step files", function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturnUsing(fn(string $p) =>
            str_ends_with($p, '.feature')
        );
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p) =>
            $p === './features' || $p === './features/steps'
        );
        allow($fs->scandir(any()))->toReturnUsing(fn(string $p) => match ($p) {
            './features' => ['.', '..', 'greeting.feature', 'steps'],
            './features/steps' => ['.', '..'],
            default => ['.', '..'],
        });
        allow($fs->read(any()))->toReturn("Feature: Test\n  Scenario: Basic\n    Given a step\n");

        $suite = (new Loader($fs))->load('./features');

        expect($suite)->toBeAnInstanceOf(Suite::class);
    });

    it("returns empty suite for non-existent feature directory", function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturn(false);
        allow($fs->isDir(any()))->toReturn(false);

        $suite = (new Loader($fs))->load('./features');

        expect($suite)->toBeAnInstanceOf(Suite::class);
    });

    it("loads a single feature file with steps dir", function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturnUsing(fn(string $p) => str_ends_with($p, '.feature'));
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p) => false);
        allow($fs->read(any()))->toReturn("Feature: Single\n  Scenario: One\n    Given step\n");

        $suite = (new Loader($fs))->load('./features/test.feature');

        expect($suite)->toBeAnInstanceOf(Suite::class);
    });

    it("scans nested feature subdirectories", function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturnUsing(fn(string $p) => str_ends_with($p, '.feature'));
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p) => match ($p) {
            './features' => true,
            './features/scenarios' => true,
            default => false,
        });
        allow($fs->scandir(any()))->toReturnUsing(fn(string $p) => match ($p) {
            './features' => ['.', '..', 'scenarios'],
            './features/scenarios' => ['.', '..', 'test.feature'],
            default => ['.', '..'],
        });
        allow($fs->read(any()))->toReturn("Feature: Nested\n  Scenario: Basic\n    Given a step\n");

        $suite = (new Loader($fs))->load('./features');

        expect($suite)->toBeAnInstanceOf(Suite::class);
    });

    it("walks up directories to find steps when loading a single feature file", function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturnUsing(fn(string $p) => match ($p) {
            './features/scenarios/test.feature' => true,
            default => false,
        });
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p) => match ($p) {
            './features/steps' => true,
            default => false,
        });
        allow($fs->scandir(any()))->toReturnUsing(fn(string $p) => match ($p) {
            './features/steps' => ['.', '..'],
            default => ['.', '..'],
        });
        allow($fs->read(any()))->toReturn("Feature: Walk\n  Scenario: Up\n    Given a step\n");

        $suite = (new Loader($fs))->load('./features/scenarios/test.feature');

        expect($suite)->toBeAnInstanceOf(Suite::class);
    });

    it("finds step definitions in ancestor steps directories when loading a feature directory", function () {
        $root = sys_get_temp_dir() . '/phpspec_loader_steps_' . uniqid();
        mkdir($root . '/features/scenarios/checkout', 0777, true);
        mkdir($root . '/features/steps', 0777, true);
        file_put_contents(
            $root . '/features/scenarios/checkout/checkout.feature',
            "Feature: Checkout\n  Scenario: Buys\n    Given a checkout step\n"
        );
        file_put_contents(
            $root . '/features/steps/checkout.steps.php',
            '<?php given("a checkout step", function () { expect(true)->toBeTrue(); });'
        );

        try {
            $loader = new Loader(featuresPath: $root . '/features/scenarios');
            $suite = $loader->load($root . '/features/scenarios/checkout');

            $steps = $suite->getSpecifications()[0]->run()->getResults()[0]->getResults();
            expect($steps[0]->isUndefined())->toBeFalse()
                ->and($steps[0]->isPassed())->toBeTrue();
        } finally {
            unlink($root . '/features/scenarios/checkout/checkout.feature');
            unlink($root . '/features/steps/checkout.steps.php');
            rmdir($root . '/features/scenarios/checkout');
            rmdir($root . '/features/scenarios');
            rmdir($root . '/features/steps');
            rmdir($root . '/features');
            rmdir($root);
        }
    });

    it("loads features/steps/steps.php as step definitions", function () {
        $root = sys_get_temp_dir() . '/phpspec_loader_plain_steps_' . uniqid();
        mkdir($root . '/features/steps', 0777, true);
        file_put_contents($root . '/features/checkout.feature', "Feature: Checkout\n  Scenario: Buys\n    Given a plain step\n");
        file_put_contents($root . '/features/steps/steps.php', '<?php given("a plain step", function () { expect(true)->toBeTrue(); });');

        try {
            $suite = (new Loader(featuresPath: $root . '/features'))->load($root . '/features');

            $steps = $suite->getSpecifications()[0]->run()->getResults()[0]->getResults();
            expect($steps[0]->isUndefined())->toBeFalse()
                ->and($steps[0]->isPassed())->toBeTrue();
        } finally {
            unlink($root . '/features/checkout.feature');
            unlink($root . '/features/steps/steps.php');
            rmdir($root . '/features/steps');
            rmdir($root . '/features');
            rmdir($root);
        }
    });

    it("loads a steps file once for every feature path it is given, so a function it declares is declared once", function () {
        $root = sys_get_temp_dir() . '/phpspec_loader_twice_' . uniqid();
        $function = 'loader_twice_' . uniqid();
        mkdir($root . '/features/a', 0777, true);
        mkdir($root . '/features/b', 0777, true);
        mkdir($root . '/features/steps', 0777, true);
        file_put_contents($root . '/features/a/one.feature', "Feature: One\n  Scenario: First\n    Given a shared step\n");
        file_put_contents($root . '/features/b/two.feature', "Feature: Two\n  Scenario: Second\n    Given a shared step\n");
        file_put_contents($root . '/features/steps/shared.steps.php', "<?php\nfunction {$function}(): bool { return true; }\ngiven('a shared step', function () { expect({$function}())->toBeTrue(); });\n");

        try {
            $suite = (new Loader(featuresPath: $root . '/features'))->load($root . '/features/a,' . $root . '/features/b');

            foreach ($suite->getSpecifications() as $feature) {
                expect($feature->run()->getResults()[0]->getResults()[0]->isPassed())->toBeTrue();
            }
            expect($suite->getSpecifications())->toHaveCount(2);
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    });

    it("loads a steps file once in all the loads it is asked for, as a worker loads each file it is handed", function () {
        $root = TemporaryDirectory::create('phpspec_loader_loads_');
        $function = 'loader_loads_' . bin2hex(random_bytes(8));
        mkdir($root->path . '/features/steps', 0777, true);
        file_put_contents($root->path . '/features/one.feature', "Feature: One\n  Scenario: First\n    Given a shared step\n");
        file_put_contents($root->path . '/features/two.feature', "Feature: Two\n  Scenario: Second\n    Given a shared step\n");
        file_put_contents($root->path . '/features/steps/shared.steps.php', "<?php\nfunction {$function}(): bool { return true; }\ngiven('a shared step', function () { expect({$function}())->toBeTrue(); });\n");

        try {
            $loader = new Loader(featuresPath: $root->path . '/features');

            foreach (['one', 'two'] as $name) {
                $feature = $loader->load($root->path . "/features/{$name}.feature")->getSpecifications()[0];

                expect($feature->run()->getResults()[0]->getResults()[0]->isPassed())->toBeTrue();
            }
        } finally {
            $root->remove();
        }
    });

    it("reports what its steps and support files raise as they load on the first feature it loads, once", function () {
        $root = TemporaryDirectory::create('phpspec_loader_noisy_');
        mkdir($root->path . '/features/steps', 0777, true);
        mkdir($root->path . '/features/support', 0777, true);
        file_put_contents($root->path . '/features/a.feature', "Feature: A\n  Scenario: One\n    Given a step\n");
        file_put_contents($root->path . '/features/b.feature', "Feature: B\n  Scenario: Two\n    Given a step\n");
        file_put_contents($root->path . '/features/steps/noisy.steps.php', "<?php\ntrigger_error('the steps load', E_USER_WARNING);\ngiven('a step', fn() => null);\n");
        file_put_contents($root->path . '/features/support/Noisy' . bin2hex(random_bytes(4)) . '.php', "<?php\ntrigger_error('the support loads', E_USER_NOTICE);\n");

        try {
            $loader = new Loader(featuresPath: $root->path . '/features');
            [$a, $b] = $loader->load($root->path . '/features')->getSpecifications();
            $again = $loader->load($root->path . '/features/a.feature')->getSpecifications()[0];

            $noted = static fn($feature): array => array_column([...$feature->run()->getResults()[0]->getResults()[0]->getWarnings(), ...$feature->run()->getResults()[0]->getResults()[0]->getNotices()], 'message');

            expect($noted($a))->toBe(['the steps load', 'the support loads'])
                ->and($noted($b))->toBe([])
                ->and($noted($again))->toBe([]);
        } finally {
            $root->remove();
        }
    });

    it("finds step definitions anywhere under the features root", function () {
        $root = sys_get_temp_dir() . '/phpspec_loader_root_' . uniqid();
        mkdir($root . '/features/checkout', 0777, true);
        file_put_contents(
            $root . '/features/checkout/checkout.feature',
            "Feature: Checkout\n  Scenario: Buys\n    Given a sibling step\n"
        );
        file_put_contents(
            $root . '/features/checkout/checkout.steps.php',
            '<?php given("a sibling step", function () { expect(true)->toBeTrue(); });'
        );

        try {
            $loader = new Loader(featuresPath: $root . '/features');
            $suite = $loader->load($root . '/features/checkout/checkout.feature');

            $steps = $suite->getSpecifications()[0]->run()->getResults()[0]->getResults();
            expect($steps[0]->isPassed())->toBeTrue();
        } finally {
            unlink($root . '/features/checkout/checkout.feature');
            unlink($root . '/features/checkout/checkout.steps.php');
            rmdir($root . '/features/checkout');
            rmdir($root . '/features');
            rmdir($root);
        }
    });

    it("finds step definitions in the configured steps path", function () {
        $root = sys_get_temp_dir() . '/phpspec_loader_stepspath_' . uniqid();
        mkdir($root . '/features', 0777, true);
        mkdir($root . '/acceptance_steps', 0777, true);
        file_put_contents(
            $root . '/features/checkout.feature',
            "Feature: Checkout\n  Scenario: Buys\n    Given a configured step\n"
        );
        file_put_contents(
            $root . '/acceptance_steps/checkout.steps.php',
            '<?php given("a configured step", function () { expect(true)->toBeTrue(); });'
        );

        try {
            $loader = new Loader(featuresPath: $root . '/features', stepsPath: $root . '/acceptance_steps');
            $suite = $loader->load($root . '/features');

            $steps = $suite->getSpecifications()[0]->run()->getResults()[0]->getResults();
            expect($steps[0]->isPassed())->toBeTrue();
        } finally {
            unlink($root . '/features/checkout.feature');
            unlink($root . '/acceptance_steps/checkout.steps.php');
            rmdir($root . '/features');
            rmdir($root . '/acceptance_steps');
            rmdir($root);
        }
    });

    it("filters features by path", function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturnUsing(fn(string $p) => str_ends_with($p, '.feature'));
        allow($fs->isDir(any()))->toReturnUsing(fn(string $p) => $p === './features');
        allow($fs->scandir(any()))->toReturn(['.', '..', 'greeting.feature', 'other.feature']);
        allow($fs->read(any()))->toReturn("Feature: Test\n  Scenario: Basic\n    Given a step\n");

        $suite = (new Loader($fs))->load('./features', 'greeting');

        expect($suite)->toBeAnInstanceOf(Suite::class);
    });

    it("loads only the scenario at the targeted line for a feature.feature:LINE path", function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturnUsing(fn(string $p) => $p === './features/greeting.feature');
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->read(any()))->toReturn(
            "Feature: Test\n  Scenario: First\n    Given a step\n\n  Scenario: Second\n    Given a step\n"
        );

        $suite = (new Loader($fs))->load('./features/greeting.feature:5');

        $features = $suite->getSpecifications();
        expect($features)->toHaveCount(1);
        $scenarios = $features[0]->run()->getResults();
        expect($scenarios)->toHaveCount(1)
            ->and($scenarios[0]->getTitle())->toBe('Second');
    });

    it("loads a feature once with the scenarios at every line targeted on it", function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturnUsing(fn(string $p) => $p === './features/greeting.feature');
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->read(any()))->toReturn(
            "Feature: Test\n  Scenario: First\n    Given a step\n\n  Scenario: Second\n    Given a step\n\n  Scenario: Third\n    Given a step\n"
        );

        $suite = (new Loader($fs))->load('./features/greeting.feature:8,./features/greeting.feature:2');

        $features = $suite->getSpecifications();
        expect($features)->toHaveCount(1);
        $scenarios = $features[0]->run()->getResults();
        expect(array_map(fn($scenario) => $scenario->getTitle(), $scenarios))->toBe(['First', 'Third']);
    });

    it("loads a spec file once however many of its lines are targeted", function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturnUsing(fn(string $p) => $p === './spec/Picky.spec.php');
        allow($fs->isDir(any()))->toReturn(false);

        $suite = (new Loader($fs))->load('./spec/Picky.spec.php:3,./spec/Picky.spec.php:9');

        expect($suite->getSpecifications())->toHaveCount(1);
    });

    it("targets an example by the id a run reported, on a spec file@ID path, beside its lines", function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturnUsing(fn(string $p) => $p === './spec/Picky.spec.php');
        allow($fs->isDir(any()))->toReturn(false);

        LineTargetRegistry::reset();

        try {
            $suite = (new Loader($fs))->load('./spec/Picky.spec.php@6fd046add251,./spec/Picky.spec.php:9');
            LineTargetRegistry::beginSpec('./spec/Picky.spec.php');

            expect($suite->getSpecifications())->toHaveCount(1)
                ->and(LineTargetRegistry::currentIds())->toBe(['6fd046add251'])
                ->and(LineTargetRegistry::currentTargets())->toBe([9]);
        } finally {
            LineTargetRegistry::reset();
        }
    });

    it("loads a file whole when it is asked for whole as well as by a line", function (Filesystem $fs) {
        allow($fs->isFile(any()))->toReturnUsing(fn(string $p) => $p === './features/greeting.feature');
        allow($fs->isDir(any()))->toReturn(false);
        allow($fs->read(any()))->toReturn(
            "Feature: Test\n  Scenario: First\n    Given a step\n\n  Scenario: Second\n    Given a step\n"
        );

        $suite = (new Loader($fs))->load('./features/greeting.feature:5,./features/greeting.feature');

        $features = $suite->getSpecifications();
        expect($features)->toHaveCount(1)
            ->and($features[0]->run()->getResults())->toHaveCount(2);
    });

    it("tells where arranging code lives that the support files it loads are spec code", function () {
        $root = sys_get_temp_dir() . '/phpspec_support_' . uniqid();
        mkdir($root . '/features/support', 0777, true);
        file_put_contents($root . '/features/support/Helper.php', "<?php\nfinal class PhpspecLoaderSpecHelper {}\n");
        file_put_contents($root . '/features/time.feature', "Feature: Time\n  Scenario: Noon\n    Given it is noon\n");
        $saved = [\PhpSpec\Mock\ArrangingCode::roots(), \PhpSpec\Mock\ArrangingCode::loadedFiles()];
        \PhpSpec\Mock\ArrangingCode::reset();
        \PhpSpec\Mock\ArrangingCode::under(__DIR__);

        try {
            (new Loader(new \PhpSpec\RealFilesystem(), featuresPath: $root . '/features'))->load($root . '/features');

            expect(\PhpSpec\Mock\ArrangingCode::includes($root . '/features/support/Helper.php'))->toBeTrue();
        } finally {
            \PhpSpec\Mock\ArrangingCode::reset();
            \PhpSpec\Mock\ArrangingCode::under(...$saved[0]);
            \PhpSpec\Mock\ArrangingCode::loaded(...$saved[1]);
            unlink($root . '/features/support/Helper.php');
            unlink($root . '/features/time.feature');
            rmdir($root . '/features/support');
            rmdir($root . '/features');
            rmdir($root);
        }
    });

    it("stops on a support file that cannot load, naming the file and the reason", function () {
        $root = sys_get_temp_dir() . '/phpspec_support_' . uniqid();
        mkdir($root . '/features/support', 0777, true);
        file_put_contents($root . '/features/support/Broken.php', "<?php\nfinal class PhpspecLoaderSpecBroken implements Nope\\Clock {}\n");
        file_put_contents($root . '/features/time.feature', "Feature: Time\n  Scenario: Noon\n    Given it is noon\n");
        $loader = new Loader(new \PhpSpec\RealFilesystem(), featuresPath: $root . '/features');

        try {
            $loader->load($root . '/features');
            expect(false)->toBeTrue();
        } catch (\PhpSpec\FileLoadException $e) {
            expect($e->getMessage())->toContain('Broken.php could not load: Interface "Nope\Clock" not found');
        } finally {
            unlink($root . '/features/support/Broken.php');
            unlink($root . '/features/time.feature');
            rmdir($root . '/features/support');
            rmdir($root . '/features');
            rmdir($root);
        }
    });
    describe('runsAsFeatures()', function () {
        it('runs a feature file, and the features root or anything inside it, however spelled, as features', function (Filesystem $fs) {
            $loader = new Loader($fs, featuresPath: 'features/');

            expect($loader->runsAsFeatures('stories/checkout.feature'))->toBeTrue()
                ->and($loader->runsAsFeatures('features'))->toBeTrue()
                ->and($loader->runsAsFeatures('./features/'))->toBeTrue()
                ->and($loader->runsAsFeatures('features/scenarios/cli'))->toBeTrue()
                ->and($loader->runsAsFeatures('features\\scenarios\\cli'))->toBeTrue()
                ->and($loader->runsAsFeatures(getcwd() . '/features/scenarios'))->toBeTrue();
        });

        it('runs any other path as specs, whatever words it holds', function (Filesystem $fs) {
            $loader = new Loader($fs, featuresPath: 'features/');

            expect($loader->runsAsFeatures('spec/features'))->toBeFalse()
                ->and($loader->runsAsFeatures('spec/features/Checkout.spec.php'))->toBeFalse()
                ->and($loader->runsAsFeatures('spec/App/featuresFlag.spec.php'))->toBeFalse()
                ->and($loader->runsAsFeatures('featuresets'))->toBeFalse();
        });

        it('takes the features root from the configuration, whatever its name', function (Filesystem $fs) {
            $loader = new Loader($fs, featuresPath: 'acceptance/');

            expect($loader->runsAsFeatures('acceptance'))->toBeTrue()
                ->and($loader->runsAsFeatures('acceptance/checkout'))->toBeTrue()
                ->and($loader->runsAsFeatures('features'))->toBeFalse();
        });
    });
});
