Feature: CLI options
  As a developer
  I want control over how specs are run and reported
  So that I can adapt PhpSpec to my workflow

  Background:
    Given a PSR-4 project with "spec" and "src" directories

  Scenario: --version names the version Composer installed
    When I run phpspec command "--version" in a fresh process
    Then the output should name the phpspec version Composer installed

  Scenario: Stop on first failure
    Given a spec file "spec/App/AAFirstFail.spec.php":
      """
      <?php
      describe('AAFirstFail', function () {
          it('fails', function () {
              expect(1)->toBe(2);
          });
      });
      """
    And a spec file "spec/App/ZZSecond.spec.php":
      """
      <?php
      describe('ZZSecond', function () {
          it('should not run', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "--stop-on-failure"
    Then 1 example should fail
    And the output should not contain "ZZSecond"

  Scenario: Filter specs by file path
    Given a spec file "spec/App/Targeted.spec.php":
      """
      <?php
      describe('Targeted', function () {
          it('runs this spec', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    And a spec file "spec/App/Excluded.spec.php":
      """
      <?php
      describe('Excluded', function () {
          it('should not run', function () {
              expect(true)->toBe(false);
          });
      });
      """
    When I run phpspec run with option "--filter Targeted"
    Then all examples should pass
    And the output should not contain "Excluded"

  Scenario: Filter examples by title
    Given a spec file "spec/App/Alpha.spec.php":
      """
      <?php
      describe('Alpha', function () {
          it('does the wanted thing', function () {
              expect(true)->toBeTrue();
          });
          it('does another thing', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    And a spec file "spec/App/Beta.spec.php":
      """
      <?php
      describe('Beta', function () {
          it('does something else', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "--filter wanted"
    Then all examples should pass
    And the output should contain "does the wanted thing"
    And the output should not contain "another thing"
    And the output should not contain "Beta"
    And the output should contain "1 example"

  Scenario: Filter examples by a context title, or by a path of titles joined by >
    Given a spec file "spec/App/Basket.spec.php":
      """
      <?php
      describe('Basket', function () {
          context('when empty', function () {
              it('starts out at zero', fn () => expect(0)->toBe(0));
              it('refuses a coupon', fn () => expect(true)->toBeTrue());
          });
          context('with items', function () {
              it('starts out at their total', fn () => expect(true)->toBeTrue());
          });
      });
      """
    When I run phpspec run with option "--filter='when empty'"
    Then the output should contain "2 examples"
    And the output should contain "refuses a coupon"
    And the output should not contain "with items"
    When I run phpspec run with option "--filter='when empty > starts'"
    Then the output should contain "1 example"
    And the output should contain "starts out at zero"
    And the output should not contain "refuses a coupon"

  Scenario: A filter that matches nothing says so
    Given a spec file "spec/App/Kept.spec.php":
      """
      <?php
      describe('Kept', function () {
          it('passes', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    And a feature file "features/shop.feature":
      """
      Feature: Shop
        Scenario: Paying
          When I pay
      """
    When I run phpspec run with option "--filter zzz"
    Then the output should contain:
      """
      No example or scenario matches --filter "zzz".
      """
    And the output should not contain "run with --story"
    And the exit code should be 1

  Scenario: Filter scenarios by title
    Given a PSR-4 project with "spec", "src", and "features" directories
    And a feature file "features/paths.feature":
      """
      Feature: Paths
        Scenario: Wanted path
          Given a noted step

        Scenario: Other path
          Given another noted step
      """
    And a step file "features/steps/paths.steps.php":
      """
      <?php
      given("a noted step", function () {
          expect(true)->toBeTrue();
      });

      given("another noted step", function () {
          expect(true)->toBeTrue();
      });
      """
    When I run phpspec run with option "--story --filter Wanted"
    Then all steps should pass
    And the output should contain "Wanted path"
    And the output should not contain "Other path"
    And the output should contain "1 scenario"

  Scenario: Run a single example by its line number
    Given a spec file "spec/App/Picky.spec.php":
      """
      <?php
      describe('Picky', function () {
          it('first example', function () {
              expect(true)->toBeTrue();
          });
          it('second example', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run "spec/App/Picky.spec.php:6"
    Then all examples should pass
    And the output should contain "second example"
    And the output should not contain "first example"
    And the output should contain "1 example"

  Scenario: Run a single example by a line inside its body
    Given a spec file "spec/App/Inner.spec.php":
      """
      <?php
      describe('Inner', function () {
          it('first example', function () {
              expect(true)->toBeTrue();
          });
          it('second example', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run "spec/App/Inner.spec.php:4"
    Then all examples should pass
    And the output should contain "first example"
    And the output should not contain "second example"
    And the output should contain "1 example"

  Scenario: A line that selects no example stops the run and says so
    Given a spec file "spec/App/Calc.spec.php":
      """
      <?php
      describe('App\Calc', function () {
          it('adds', function () { expect(1)->toBe(1); });
      });
      """
    When I run phpspec run with option "spec/App/Calc.spec.php:9999"
    Then the output should contain "No example at spec/App/Calc.spec.php:9999"
    And the exit code should be 1

  Scenario: A line that is no example shows the code around it, so the line can be corrected
    Given a spec file "spec/App/Calc.spec.php":
      """
      <?php
      describe('App\Calc', function () {
          it('adds', function () { expect(1)->toBe(1); });
      });
      """
    When I run phpspec run with option "spec/App/Calc.spec.php:1"
    Then the output should contain "No example at spec/App/Calc.spec.php:1"
    And the output should contain " > 1  | <?php"
    And the output should contain "   2  | describe("
    And the output should contain "   3  |     it("
    And the exit code should be 1

  Scenario: Run several examples of one file by their line numbers
    Given a spec file "spec/App/Trio.spec.php":
      """
      <?php
      describe('Trio', function () {
          it('first example', function () {
              expect(true)->toBeTrue();
          });
          it('second example', function () {
              expect(true)->toBeTrue();
          });
          it('third example', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run "spec/App/Trio.spec.php:3 spec/App/Trio.spec.php:9"
    Then all examples should pass
    And the output should contain "first example" exactly 1 times
    And the output should contain "third example" exactly 1 times
    And the output should not contain "second example"
    And the output should contain "2 examples"

  Scenario: A whole file asked for alongside one of its lines runs whole
    Given a spec file "spec/App/Whole.spec.php":
      """
      <?php
      describe('Whole', function () {
          it('first example', function () {
              expect(true)->toBeTrue();
          });
          it('second example', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run "spec/App/Whole.spec.php:3 spec/App/Whole.spec.php"
    Then all examples should pass
    And the output should contain "first example" exactly 1 times
    And the output should contain "second example" exactly 1 times
    And the output should contain "2 examples"

  Scenario: A whole file asked for alongside one of its lines runs whole however the two are spelled
    Given a spec file "spec/App/Whole.spec.php":
      """
      <?php
      describe('Whole', function () {
          it('first example', function () {
              expect(true)->toBeTrue();
          });
          it('second example', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run "./spec/App/Whole.spec.php:3 spec/App/Whole.spec.php"
    Then all examples should pass
    And the output should contain "first example" exactly 1 times
    And the output should contain "second example" exactly 1 times

  Scenario: A directory asked for alongside a line of a file inside it runs the whole directory, each file once
    Given a spec file "spec/App/Whole.spec.php":
      """
      <?php
      describe('Whole', function () {
          it('first example', function () {
              expect(true)->toBeTrue();
          });
          it('second example', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run "spec/App spec/App/Whole.spec.php:3"
    Then all examples should pass
    And the output should contain "first example" exactly 1 times
    And the output should contain "second example" exactly 1 times

  Scenario: An id that selects no example stops the run without heading a spec it ran nothing of
    Given a spec file "spec/App/Calc.spec.php":
      """
      <?php
      describe('App\Calc', function () {
          it('adds', function () { expect(1)->toBe(1); });
      });
      """
    When I run phpspec run with option "spec/App/Calc.spec.php@deadbeef0000"
    Then the output should contain "No example at spec/App/Calc.spec.php@deadbeef0000"
    And the output should not contain "Spec:"
    And the exit code should be 1

  Scenario: A line in a describe but in none of its examples keeps the whole describe, whatever other lines are asked for
    Given a spec file "spec/App/Selection.spec.php":
      """
      <?php
      describe('Selection', function () {

          it('first example', function () {
              expect(true)->toBeTrue();
          });
          it('second example', function () {
              expect(true)->toBeTrue();
          });
          context('nested', function () {
              it('third example', fn () => expect(true)->toBeTrue());
          });
      });
      """
    When I run phpspec run "spec/App/Selection.spec.php:3 spec/App/Selection.spec.php:5"
    Then all examples should pass
    And the output should contain "3 examples"
    When I run phpspec run "spec/App/Selection.spec.php:3 spec/App/Selection.spec.php:11"
    Then all examples should pass
    And the output should contain "3 examples"

  Scenario: A describe kept whole keeps its nested contexts whole
    Given a spec file "spec/App/Deep.spec.php":
      """
      <?php
      describe('Deep', function () {

          context('nested', function () {
              it('third example', fn () => expect(true)->toBeTrue());
              it('fourth example', fn () => expect(true)->toBeTrue());
          });
      });
      """
    When I run phpspec run "spec/App/Deep.spec.php:3 spec/App/Deep.spec.php:5"
    Then all examples should pass
    And the output should contain "2 examples"

  Scenario: An example at the top of a file runs by its line
    Given a spec file "spec/App/Alone.spec.php":
      """
      <?php

      it('stands alone', fn () => expect(true)->toBeTrue());
      """
    When I run phpspec run "spec/App/Alone.spec.php:3"
    Then all examples should pass
    And the output should contain "stands alone"
    And the output should contain "1 example"

  Scenario: Run several scenarios of one feature by their line numbers
    Given a PSR-4 project with "spec", "src", and "features" directories
    And a feature file "features/trio.feature":
      """
      Feature: Trio
        Scenario: First
          Given a trio step
        Scenario: Second
          Given a trio step
        Scenario: Third
          Given a trio step
      """
    And a step file "features/steps/trio.steps.php":
      """
      <?php
      given('a trio step', function () {
          expect(true)->toBeTrue();
      });
      """
    When I run phpspec run "features/trio.feature:2 features/trio.feature:7"
    Then the output should contain "First" exactly 1 times
    And the output should contain "Third" exactly 1 times
    And the output should not contain "Second"
    And the output should contain "1 feature, 2 scenarios"

  Scenario: Run a single scenario by its line number
    Given a PSR-4 project with "spec", "src", and "features" directories
    And a feature file "features/numbers.feature":
      """
      Feature: Two scenarios
        Scenario: First
          Given a noted step

        Scenario: Second
          Given another noted step
      """
    And a step file "features/steps/numbers.steps.php":
      """
      <?php
      given("a noted step", function () {
          expect(true)->toBeTrue();
      });

      given("another noted step", function () {
          expect(true)->toBeTrue();
      });
      """
    When I run phpspec run "features/numbers.feature:5"
    Then all steps should pass
    And the output should contain "Second"
    And the output should not contain "First"
    And the output should contain "1 scenario"

  Scenario: Run a single scenario by a line inside its body
    Given a PSR-4 project with "spec", "src", and "features" directories
    And a feature file "features/inner.feature":
      """
      Feature: Two scenarios
        Scenario: First
          Given a noted step

        Scenario: Second
          Given another noted step
      """
    And a step file "features/steps/inner.steps.php":
      """
      <?php
      given("a noted step", function () {
          expect(true)->toBeTrue();
      });

      given("another noted step", function () {
          expect(true)->toBeTrue();
      });
      """
    When I run phpspec run "features/inner.feature:3"
    Then all steps should pass
    And the output should contain "First"
    And the output should not contain "Second"
    And the output should contain "1 scenario"

  Scenario: Dot formatter
    Given a spec file "spec/App/DotFormat.spec.php":
      """
      <?php
      describe('DotFormat', function () {
          it('passes', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "--format dot"
    Then the output should contain "."
    And all examples should pass

  Scenario: TAP formatter
    Given a spec file "spec/App/TapFormat.spec.php":
      """
      <?php
      describe('TapFormat', function () {
          it('passes', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "--format tap"
    Then the output should contain "TAP version 13"
    And the output should contain "ok 1"

  Scenario: JUnit XML formatter names each case after its spec and contexts, with its time
    Given a spec file "spec/App/JunitFormat.spec.php":
      """
      <?php
      describe('JunitFormat', function () {
          it('passes', function () {
              expect(true)->toBeTrue();
          });
          context('when nested', function () {
              it('passes', function () {
                  expect(true)->toBeTrue();
              });
          });
      });
      """
    When I run phpspec run with option "--format junit"
    Then the output should contain "<testsuites>"
    And the output should contain "<testcase"
    And the output should contain "JunitFormat &gt; when nested"
    And the output should contain "time="

  Scenario: Run features from a nested directory with steps defined at the features root
    Given a PSR-4 project with "spec", "src", and "features" directories
    And a feature file "features/scenarios/checkout/checkout.feature":
      """
      Feature: Checkout
        Scenario: Buys an item
          Given a checkout step
      """
    And a step file "features/steps/checkout.steps.php":
      """
      <?php
      given("a checkout step", function () {
          expect(true)->toBeTrue();
      });
      """
    When I run phpspec run "features/scenarios/checkout"
    Then all steps should pass
    And the output should not contain "undefined"

  Scenario: Steps are discoverable anywhere inside the features folder
    Given a PSR-4 project with "spec", "src", and "features" directories
    And a feature file "features/checkout/checkout.feature":
      """
      Feature: Checkout
        Scenario: Buys an item
          Given a sibling step
      """
    And a file "features/checkout/checkout.steps.php":
      """
      <?php
      given("a sibling step", function () {
          expect(true)->toBeTrue();
      });
      """
    When I run phpspec run "features/checkout/checkout.feature"
    Then all steps should pass
    And the output should not contain "undefined"

  Scenario: HTML formatter
    Given a spec file "spec/App/HtmlFormat.spec.php":
      """
      <?php
      describe('HtmlFormat', function () {
          it('renders a passing example', function () {
              expect(true)->toBeTrue();
          });
          it('renders a failing example', function () {
              expect(1)->toBe(2);
          });
      });
      """
    When I run phpspec run with option "--format html"
    Then the output should contain "<!DOCTYPE html>"
    And the output should contain "renders a passing example"
    And the output should contain "renders a failing example"
    And the output should contain "2 examples"
    And the exit code should not be 0

  Scenario: Write report files alongside the console format
    Given a spec file "spec/App/Reports.spec.php":
      """
      <?php
      describe('Reports', function () {
          it('passes', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "-f pretty -o std -f html -o reports/report.html -f junit -o reports/report.xml"
    Then all examples should pass
    And the output should contain "Reports"
    And a file "reports/report.html" should be generated
    And the file "reports/report.html" should contain "<!DOCTYPE html>"
    And a file "reports/report.xml" should be generated
    And the file "reports/report.xml" should contain "<testsuites>"
    And the output should contain "Report written to reports/report.html"
    And the output should contain "Report written to reports/report.xml"

  Scenario: File formats default the console to pretty
    Given a spec file "spec/App/FileOnly.spec.php":
      """
      <?php
      describe('FileOnly', function () {
          it('passes', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "-f html -o report.html"
    Then all examples should pass
    And the output should contain "FileOnly"
    And a file "report.html" should be generated
    And the file "report.html" should contain "<!DOCTYPE html>"

  Scenario: The HTML report counts the notes and unfolds the example that raised one
    Given a spec file "spec/App/Noisy.spec.php":
      """
      <?php
      describe('Noisy', function () {
          it('warns', function () {
              trigger_error('totals are rounded', E_USER_WARNING);
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "-f html -o report.html"
    Then the file "report.html" should contain "1 spec, 1 example (1 passed, 1 warning)"
    And the file "report.html" should contain:
      """
      <summary>warns <span class="reason">1 warning</span></summary>
      """
    And the file "report.html" should contain "⚠ totals are rounded"

  Scenario: The HTML report opens a feature red when a step has no definition, and says where an error broke
    Given a spec file "spec/App/Divide.spec.php":
      """
      <?php
      describe('Divide', function () {
          it('by zero', function () {
              throw new RuntimeException('division by zero');
          });
      });
      """
    And a feature file "features/shop.feature":
      """
      Feature: Shop
        Scenario: Paying
          Given a step nobody defined
      """
    When I run phpspec run with option "-f html -o report.html"
    Then the file "report.html" should contain:
      """
      <details class="example errored">
      """
    And the file "report.html" should contain:
      """
      <p class="message">RuntimeException: division by zero</p>
      """
    And the file "report.html" should contain:
      """
      <p class="where">at spec/App/Divide.spec.php:4</p>
      """
    When I run phpspec run with option "features/ -f html -o stories.html"
    Then the file "stories.html" should contain:
      """
      <details class="group failed" open>
      <summary>Shop <span class="count">1 step · 1 undefined</span></summary>
      """
    And the file "stories.html" should contain:
      """
      <p class="message">Undefined step: Given a step nobody defined</p>
      """

  Scenario: The HTML report tells an error from a failure in its header and group bars
    Given a spec file "spec/App/Ledger.spec.php":
      """
      <?php
      describe('Ledger', function () {
          it('balances', fn () => expect(1)->toBe(2));
          it('opens', function () {
              throw new RuntimeException('disk full');
          });
      });
      """
    And a feature file "features/a_ledger.feature":
      """
      Feature: Ledger
        Scenario: Balances
          Given a failing step
        Scenario: Opens
          Given a breaking step
      """
    And a step file "features/steps/steps.php":
      """
      <?php
      given("a failing step", fn () => expect(1)->toBe(2));
      given("a breaking step", function () {
          throw new RuntimeException('disk full');
      });
      """
    When I run phpspec run with option "-f html -o report.html"
    Then the file "report.html" should contain:
      """
      <p class="meta">2 examples · 1 failed · 1 errored</p>
      """
    And the file "report.html" should contain:
      """
      <span class="count">2 examples · 1 failed · 1 errored</span>
      """
    When I run phpspec run with option "features/ -f html -o stories.html"
    Then the file "stories.html" should contain:
      """
      <p class="meta">2 steps · 1 failed · 1 errored</p>
      """
    And the file "stories.html" should contain:
      """
      <span class="count">2 steps · 1 failed · 1 errored</span>
      """

  Scenario: Unknown formats are rejected instead of silently falling back
    Given a spec file "spec/App/BadFormat.spec.php":
      """
      <?php
      describe('BadFormat', function () {
          it('passes', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "--format nope"
    Then the exit code should not be 0
    And the output should contain "Unknown format: nope"

  Scenario: A path that does not exist stops the run instead of finding no specs
    Given a spec file "spec/App/Present.spec.php":
      """
      <?php
      describe('Present', function () {
          it('passes', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run "spec/App/Missing.spec.php"
    Then the exit code should not be 0
    And the output should contain "Path not found: spec/App/Missing.spec.php"

  Scenario: A file that is neither a spec nor a feature is refused, saying what run takes
    Given a class "src/App/Till.php":
      """
      <?php
      namespace App;

      class Till {}
      """
    When I run phpspec run with option "src/App/Till.php --format=agent"
    Then the exit code should be 1
    And the output should be valid JSON
    And the output should contain "Not a spec or a feature: src/App/Till.php"
    And the output should contain "Name a spec file (*.spec.php), a feature file or a directory of them."

  Scenario: A spec in a folder named features runs as a spec
    Given a spec file "spec/features/Checkout.spec.php":
      """
      <?php
      describe('Checkout', function () {
          it('totals the basket', fn() => expect(1 + 1)->toBe(2));
      });
      """
    When I run phpspec run with option "spec/features/Checkout.spec.php --format=agent"
    Then the output should contain:
      """
      "examples":1,"scenarios":0
      """

  Scenario: Specs whose path holds the word features run as specs, by folder or by name
    Given a spec file "spec/features/Checkout.spec.php":
      """
      <?php
      describe('Checkout', function () {
          it('totals the basket', fn() => expect(1 + 1)->toBe(2));
      });
      """
    And a spec file "spec/App/featuresFlag.spec.php":
      """
      <?php
      describe('Flag', function () {
          it('flags', fn() => expect(true)->toBeTrue());
      });
      """
    When I run phpspec run with option "spec/features spec/App/featuresFlag.spec.php --format=agent"
    Then the output should contain:
      """
      "examples":2,"scenarios":0
      """

  Scenario: The features under a features_path of another name run with --story, and by their path
    Given a phpspec.yaml config:
      """
      features_path: acceptance/
      """
    And a feature file "acceptance/checkout.feature":
      """
      Feature: Checkout
        Scenario: Paying
          When I pay
      """
    When I run phpspec run with option "--story --format=agent"
    Then the output should contain:
      """
      "examples":0,"scenarios":1
      """
    When I run phpspec run with option "acceptance --format=agent"
    Then the output should contain:
      """
      "examples":0,"scenarios":1
      """

  Scenario: --all runs the features under the configured features_path alongside the specs
    Given a phpspec.yaml config:
      """
      features_path: acceptance/
      """
    And a spec file "spec/App/Till.spec.php":
      """
      <?php
      describe('Till', function () {
          it('rings', fn() => expect(true)->toBeTrue());
      });
      """
    And a feature file "acceptance/checkout.feature":
      """
      Feature: Checkout
        Scenario: Paying
          When I pay
      """
    When I run phpspec run with option "--all --format=agent"
    Then the output should contain:
      """
      "examples":1,"scenarios":1
      """

  Scenario: Random execution order with seed
    Given a spec file "spec/App/Random.spec.php":
      """
      <?php
      describe('Random', function () {
          it('example one', function () { expect(true)->toBeTrue(); });
          it('example two', function () { expect(true)->toBeTrue(); });
          it('example three', function () { expect(true)->toBeTrue(); });
      });
      """
    When I run phpspec run with option "--order random --seed 42"
    Then all examples should pass
    And the output should contain "seed 42"

  Scenario: The help of run leaves out the option only its parallel workers use
    When I run phpspec run with option "--help"
    Then the output should contain "--coverage-min"
    And the output should contain "--parallel"
    And the output should not contain "coverage-partial"

  Scenario: Profile slowest examples
    Given a spec file "spec/App/Profile.spec.php":
      """
      <?php
      describe('Profile', function () {
          it('runs quickly', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "--profile"
    Then the output should contain "slowest examples"
    And the output should contain "s Profile > runs quickly"

  Scenario: Profile lists the slowest scenarios too
    Given a feature file "features/slow.feature":
      """
      Feature: Slow
        Scenario: Waits
          Given a slow step
      """
    And a step file "features/steps/steps.php":
      """
      <?php
      given('a slow step', fn () => usleep(20000));
      """
    When I run phpspec run with option "features/ --profile"
    Then the output should contain "slowest examples and scenarios"
    And the output should contain "s Slow > Waits"

  Scenario: Bootstrap file
    Given a file "bootstrap.php":
      """
      <?php
      define('BOOTSTRAPPED', true);
      """
    And a spec file "spec/App/Bootstrap.spec.php":
      """
      <?php
      describe('Bootstrap', function () {
          it('has access to bootstrapped constants', function () {
              expect(defined('BOOTSTRAPPED'))->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "--bootstrap bootstrap.php"
    Then all examples should pass

  Scenario: Skip examples with skip()
    Given a spec file "spec/App/Skippy.spec.php":
      """
      <?php
      describe('Skippy', function () {
          it('is skipped', function () {
              skip('Not relevant on this platform');
          });
          it('passes', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "--format dot"
    Then the output should contain "S"
    And the output should contain "1 skipped"
    And the exit code should be 0

  Scenario: Stop on problems stops on any non-pass result
    Given a spec file "spec/App/AAStopProblems.spec.php":
      """
      <?php
      describe('AAStopProblems', function () {
          it('is skipped', function () {
              skip('Irrelevant');
          });
      });
      """
    And a spec file "spec/App/ZZShouldNotRun.spec.php":
      """
      <?php
      describe('ZZShouldNotRun', function () {
          it('passes', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "--stop-on-problems"
    Then the output should not contain "ZZShouldNotRun"

  Scenario: Stop on first error
    Given a spec file "spec/App/AAStopError.spec.php":
      """
      <?php
      describe('AAStopError', function () {
          it('throws an error', function () {
              throw new \RuntimeException('boom');
          });
      });
      """
    And a spec file "spec/App/ZZAfterError.spec.php":
      """
      <?php
      describe('ZZAfterError', function () {
          it('should not run', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "--stop-on-error"
    Then the output should not contain "ZZAfterError"

  Scenario: Stop on the first error inside a file
    Given a spec file "spec/App/Halting.spec.php":
      """
      <?php
      describe('Halting', function () {
          it('errors', function () {
              throw new RuntimeException('boom');
          });
          it('later example in the same describe', function () {
              expect(true)->toBeTrue();
          });
      });
      describe('HaltingToo', function () {
          it('later describe in the same file', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "--stop-on-error"
    Then the output should contain "✘ errors"
    And the output should not contain "✓"
    And the output should not contain "HaltingToo"
    And the output should contain "1 example ("

  Scenario: Stop on the first failing scenario inside a feature
    Given a PSR-4 project with "spec", "src", and "features" directories
    And a feature file "features/halting.feature":
      """
      Feature: Halting
        Scenario: Fails
          Given a failing step
        Scenario: Should not run
          Given a later step
      """
    And a step file "features/steps/halting.steps.php":
      """
      <?php
      given('a failing step', function () {
          expect(1)->toBe(2);
      });
      given('a later step', function () {
          expect(true)->toBeTrue();
      });
      """
    When I run phpspec run with option "features/ --stop-on-failure"
    Then the output should not contain "Should not run"
    And the output should contain "1 scenario,"

  Scenario: Stop on first warning
    Given a spec file "spec/App/AAStopWarning.spec.php":
      """
      <?php
      describe('AAStopWarning', function () {
          it('triggers a warning', function () {
              trigger_error('something fishy', E_USER_WARNING);
              expect(true)->toBeTrue();
          });
      });
      """
    And a spec file "spec/App/ZZAfterWarning.spec.php":
      """
      <?php
      describe('ZZAfterWarning', function () {
          it('should not run', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "--stop-on-warning"
    Then the output should not contain "ZZAfterWarning"

  Scenario: Stop on the first warning a step raised
    Given a feature file "features/a_noisy.feature":
      """
      Feature: Noisy
        Scenario: Warns
          Given a noisy step
      """
    And a feature file "features/z_after.feature":
      """
      Feature: ZZAfterNoisy
        Scenario: Never runs
          Given a quiet step
      """
    And a step file "features/steps/steps.php":
      """
      <?php
      given("a noisy step", fn () => trigger_error('something fishy', E_USER_WARNING));
      given("a quiet step", function () {});
      """
    When I run phpspec run with option "features/ --stop-on-warning"
    Then the output should contain "Feature: Noisy"
    And the output should not contain "ZZAfterNoisy"

  Scenario: Stop on first deprecation
    Given a spec file "spec/App/AAStopDeprecation.spec.php":
      """
      <?php
      describe('AAStopDeprecation', function () {
          it('triggers a deprecation', function () {
              trigger_error('old API', E_USER_DEPRECATED);
              expect(true)->toBeTrue();
          });
      });
      """
    And a spec file "spec/App/ZZAfterDeprecation.spec.php":
      """
      <?php
      describe('ZZAfterDeprecation', function () {
          it('should not run', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "--stop-on-deprecation"
    Then the output should not contain "ZZAfterDeprecation"

  Scenario: Stop on first notice
    Given a spec file "spec/App/AAStopNotice.spec.php":
      """
      <?php
      describe('AAStopNotice', function () {
          it('triggers a notice', function () {
              trigger_error('FYI', E_USER_NOTICE);
              expect(true)->toBeTrue();
          });
      });
      """
    And a spec file "spec/App/ZZAfterNotice.spec.php":
      """
      <?php
      describe('ZZAfterNotice', function () {
          it('should not run', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "--stop-on-notice"
    Then the output should not contain "ZZAfterNotice"

  Scenario: Stop on first skipped example
    Given a spec file "spec/App/AAStopSkipped.spec.php":
      """
      <?php
      describe('AAStopSkipped', function () {
          it('is skipped', function () {
              skip('Not applicable');
          });
      });
      """
    And a spec file "spec/App/ZZAfterSkipped.spec.php":
      """
      <?php
      describe('ZZAfterSkipped', function () {
          it('should not run', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "--stop-on-skipped"
    Then the output should not contain "ZZAfterSkipped"

  Scenario: Quiet mode suppresses output
    Given a spec file "spec/App/Quiet.spec.php":
      """
      <?php
      describe('Quiet', function () {
          it('passes silently', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "-q"
    Then the exit code should be 0

  Scenario: Run all suites with --all flag
    Given a PSR-4 project with "spec", "src", and "features" directories
    And a spec file "spec/App/AllSpec.spec.php":
      """
      <?php
      describe('AllSpec', function () {
          it('passes', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    And a feature file "features/all.feature":
      """
      Feature: All suites
        Scenario: Basic
          Given something true
      """
    And a step file "features/steps/all.steps.php":
      """
      <?php
      given('something true', function () {
          expect(true)->toBeTrue();
      });
      """
    When I run phpspec run with option "--all"
    Then the exit code should be 0
    And the output should contain "1 example"
    And the output should contain "1 scenario"

  Scenario: A run with only features points at the flags that run them
    Given a PSR-4 project with "spec", "src", and "features" directories
    And a feature file "features/only.feature":
      """
      Feature: Only
        Scenario: One
          Given nothing
      """
    And a step file "features/steps/only.steps.php":
      """
      <?php
      given('nothing', function () {});
      """
    When I run phpspec run
    Then the output should contain "No specs found. The features under features/ run with --story, or with --all alongside the specs."

  Scenario: --story on a project without features says so
    When I run phpspec run with option "--story"
    Then the output should contain "No features found under features/."
    And the exit code should be 0

  Scenario: A plain run of a project with nothing to run yet passes, saying so
    When I run phpspec run
    Then the output should contain "No specs found."
    And the exit code should be 0
    When I run phpspec run with option "--format=agent"
    Then the output should be valid JSON
    And the summary should state "examples" as "0"
    And the summary should state "actionable" as "0"
    And the exit code should be 0

  Scenario: Run only features with --story flag
    Given a PSR-4 project with "spec", "src", and "features" directories
    And a spec file "spec/App/StoryOnly.spec.php":
      """
      <?php
      describe('StoryOnly', function () {
          it('passes', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    And a feature file "features/story.feature":
      """
      Feature: Story only
        Scenario: Basic
          Given something story
      """
    And a step file "features/steps/story.steps.php":
      """
      <?php
      given('something story', function () {
          expect(true)->toBeTrue();
      });
      """
    When I run phpspec run with option "--story"
    Then the exit code should be 0
    And the output should contain "1 scenario"
    And the output should not contain "example"

  Scenario: Run only the specs listed in a paths file
    Given a spec file "spec/App/Listed.spec.php":
      """
      <?php
      describe('Listed', function () {
          it('runs from the paths file', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    And a spec file "spec/App/AlsoListed.spec.php":
      """
      <?php
      describe('AlsoListed', function () {
          it('also runs from the paths file', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    And a spec file "spec/App/Unlisted.spec.php":
      """
      <?php
      describe('Unlisted', function () {
          it('must not run', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    And a file "paths.txt":
      """
      spec/App/Listed.spec.php
      spec/App/AlsoListed.spec.php
      """
    When I run phpspec run with option "--paths-from=paths.txt"
    Then the exit code should be 0
    And the output should contain "Listed"
    And the output should contain "AlsoListed"
    And the output should not contain "Unlisted"

  Scenario: Error when the paths file does not exist
    When I run phpspec run with option "--paths-from=missing.txt"
    Then the exit code should be 1
    And the output should contain "missing.txt"

  Scenario: --tags runs the scenarios a Cucumber tag expression matches, a feature's tags counting for every scenario in it
    Given a PSR-4 project with "spec", "src", and "features" directories
    And a feature file "features/tagged.feature":
      """
      @checkout
      Feature: Tagged
        @smoke
        Scenario: Quick
          Given a step
        @smoke @wip
        Scenario: Unfinished
          Given a step
        Scenario: Plain
          Given a step
      """
    And a step file "features/steps/tagged.steps.php":
      """
      <?php
      given("a step", function () {
          expect(true)->toBeTrue();
      });
      """
    And a spec file "spec/App/Untagged.spec.php":
      """
      <?php
      describe('Untagged', function () {
          it('is a spec, which no tag can select', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "--tags='@smoke and not @wip'"
    Then the output should contain "Quick"
    And the output should not contain "Unfinished"
    And the output should not contain "Plain"
    And the output should not contain "Untagged"
    And the output should contain "1 scenario"
    When I run phpspec run with option "--tags=@checkout"
    Then the output should contain "3 scenarios"

  Scenario: --tags refuses an expression it cannot read
    Given a PSR-4 project with "spec", "src", and "features" directories
    When I run phpspec run with option "--tags='@smoke and'"
    Then the output should contain "Tag expression"
    And the exit code should be 1

  Scenario: Stop on problems stops on a pending example
    Given a spec file "spec/App/AAStopPending.spec.php":
      """
      <?php
      describe('AAStopPending', function () {
          it('is pending', function () {
              pending('Later');
          });
      });
      """
    And a spec file "spec/App/ZZAfterPendingProblem.spec.php":
      """
      <?php
      describe('ZZAfterPendingProblem', function () {
          it('passes', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "--stop-on-problems"
    Then the output should not contain "ZZAfterPendingProblem"

  Scenario: Stop on first pending example
    Given a spec file "spec/App/AAStopOnPending.spec.php":
      """
      <?php
      describe('AAStopOnPending', function () {
          xit('is not written yet', function () {
          });
      });
      """
    And a spec file "spec/App/ZZAfterPending.spec.php":
      """
      <?php
      describe('ZZAfterPending', function () {
          it('should not run', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "--stop-on-pending"
    Then the output should contain "1 pending"
    And the output should not contain "ZZAfterPending"
    And the exit code should be 0

  Scenario: Stop on the first pending or undefined step
    Given a feature file "features/a_waiting.feature":
      """
      Feature: Waiting
        Scenario: Waits
          Given a step written later
      """
    And a feature file "features/z_after.feature":
      """
      Feature: ZZAfterWaiting
        Scenario: Never runs
          Given a done step
      """
    And a step file "features/steps/steps.php":
      """
      <?php
      given("a done step", function () {});
      """
    When I run phpspec run with option "features/ --stop-on-pending"
    Then the output should contain "Feature: Waiting"
    And the output should not contain "ZZAfterWaiting"

  Scenario: Stop on the first step that skipped itself, not on one skipped behind a failure
    Given a feature file "features/a_broken.feature":
      """
      Feature: Broken
        Scenario: Fails first
          Given a failing step
          Then a step behind it
      """
    And a feature file "features/b_offline.feature":
      """
      Feature: Offline
        Scenario: Printing
          Given a printer
      """
    And a feature file "features/z_after.feature":
      """
      Feature: ZZAfterOffline
        Scenario: Never runs
          Given a step behind it
      """
    And a step file "features/steps/steps.php":
      """
      <?php
      given("a failing step", fn () => expect(1)->toBe(2));
      given("a step behind it", function () {});
      given("a printer", fn () => skip('No printer here'));
      """
    When I run phpspec run with option "features/ --stop-on-skipped"
    Then the output should contain "Feature: Offline"
    And the output should not contain "ZZAfterOffline"

  Scenario: TAP carries the reason an example was left pending or skipped
    Given a spec file "spec/App/TapReasons.spec.php":
      """
      <?php
      describe('TapReasons', function () {
          it('is pending', function () {
              pending('Needs the rates API');
          });
          it('is skipped', function () {
              skip('No network on this machine');
          });
      });
      """
    When I run phpspec run with option "--format tap"
    Then the output should contain "ok 1 - TapReasons > is pending # SKIP Needs the rates API"
    And the output should contain "ok 2 - TapReasons > is skipped # SKIP No network on this machine"

  Scenario: A run a stop option cut short says so
    Given a spec file "spec/App/Careful.spec.php":
      """
      <?php
      describe('Careful', function () {
          it('warns', function () {
              trigger_error('careful', E_USER_WARNING);
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "--stop-on-warning"
    Then the output should contain "Stopped early by --stop-on-warning: what came after it did not run."

  Scenario: TAP reports each scenario of a story run as one test point
    Given a feature file "features/shop.feature":
      """
      Feature: Shop
        Scenario: Paying
          When I pay
      """
    When I run phpspec run with option "--story --format tap"
    Then the output should contain "1..1"
    And the output should contain "not ok 1 - Shop > Paying"
    And the output should contain "Undefined step: When I pay"

  Scenario: TAP judges a scenario as the run does, and says where one went wrong
    Given a feature file "features/remote.feature":
      """
      Feature: Remote
        Scenario: Skipped by its hook
          Given a step
        Scenario: Waits, then lacks a step
          Given a pending step
          Then a step nobody defined
        Scenario: Fails
          Given a failing step
      """
    And a step file "features/steps/steps.php":
      """
      <?php
      beforeScenario(function () {
          static $first = true;
          if ($first) {
              $first = false;
              skip('no network');
          }
      });
      given('a step', fn () => expect(1)->toBe(1));
      given('a pending step', fn () => pending('later'));
      given('a failing step', fn () => expect(1)->toBe(2));
      """
    When I run phpspec run with option "--story --format tap"
    Then the output should contain "ok 1 - Remote > Skipped by its hook # SKIP no network"
    And the output should contain:
      """
      not ok 2 - Remote > Waits, then lacks a step
        ---
        message: "Undefined step: Then a step nobody defined"
        step: Then a step nobody defined
        ...
      """
    And the output should contain:
      """
      not ok 3 - Remote > Fails
        ---
        message: Expected 1 to be 2
        step: Given a failing step
        at: features/steps/steps.php:11
        ...
      """
    And the exit code should be 1

  Scenario: JUnit reports each scenario as one testcase, judged as the run judges it
    Given a feature file "features/shop.feature":
      """
      Feature: Shop
        Scenario: Pays
          Given a passing step
        Scenario: Refunds
          Given a failing step
          Then a passing step
        Scenario: Later
          Given a pending step
        Scenario: Unknown
          Given a step nobody defined
      """
    And a step file "features/steps/steps.php":
      """
      <?php
      given('a passing step', fn () => expect(1)->toBe(1));
      given('a failing step', fn () => expect(1)->toBe(2));
      given('a pending step', fn () => pending('needs the gateway'));
      """
    When I run phpspec run with option "--story --format junit"
    Then the output should contain:
      """
      <testsuite name="Shop" type="feature" file="features/shop.feature" tests="4" failures="2" errors="0" skipped="1"
      """
    And the output should contain:
      """
      <testcase name="Refunds" classname="Shop" file="features/shop.feature" line="4"
      """
    And the output should contain:
      """
      <failure message="Expected 1 to be 2">Expected 1 to be 2

      features/steps/steps.php:3</failure>
      """
    And the output should contain:
      """
      <skipped message="needs the gateway"/>
      """
    And the output should contain:
      """
      <failure message="Undefined step: Given a step nobody defined">
      """
    And the output should not contain "Given a passing step"

  Scenario: JUnit carries the reason an example was left pending or skipped
    Given a spec file "spec/App/JunitReasons.spec.php":
      """
      <?php
      describe('JunitReasons', function () {
          it('is pending', function () {
              pending('Needs the rates API');
          });
          it('is skipped', function () {
              skip('No network on this machine');
          });
      });
      """
    When I run phpspec run with option "--format junit"
    Then the output should contain "<skipped" exactly 2 times
    And the output should contain "Needs the rates API"
    And the output should contain "No network on this machine"

  Scenario: TAP lists the warnings, deprecations and notices an example raised under its test point
    Given a spec file "spec/App/Noisy.spec.php":
      """
      <?php
      describe('Noisy', function () {
          it('shouts', function () {
              trigger_error('careful', E_USER_WARNING);
              trigger_error('shout is going away', E_USER_DEPRECATED);
              trigger_error('fyi', E_USER_NOTICE);
              expect(true)->toBeTrue();
          });
          it('is quiet', function () {
              expect(true)->toBeTrue();
          });
          it('fails loudly', function () {
              trigger_error('careful', E_USER_WARNING);
              expect(1)->toBe(2);
          });
      });
      """
    When I run phpspec run with option "--format tap"
    Then the output should contain:
      """
      ok 1 - Noisy > shouts
        ---
        warnings:
          - message: careful
            at: spec/App/Noisy.spec.php:4
        deprecations:
          - message: shout is going away
            at: spec/App/Noisy.spec.php:5
        notices:
          - message: fyi
            at: spec/App/Noisy.spec.php:6
        ...
      ok 2 - Noisy > is quiet
      not ok 3 - Noisy > fails loudly
        ---
        message: Expected 1 to be 2
        at: spec/App/Noisy.spec.php:14
        warnings:
          - message: careful
            at: spec/App/Noisy.spec.php:13
        ...
      """

  Scenario: TAP names the step that raised a note in a scenario
    Given a feature file "features/shop.feature":
      """
      Feature: Shop
        Scenario: Paying
          Given a quiet step
          When a noisy step
      """
    And a step file "features/steps/steps.php":
      """
      <?php
      given('a quiet step', fn () => expect(1)->toBe(1));
      when('a noisy step', function () {
          trigger_error('careful', E_USER_WARNING);
      });
      """
    When I run phpspec run with option "--story --format tap"
    Then the output should contain:
      """
      ok 1 - Shop > Paying
        ---
        warnings:
          - message: careful
            step: When a noisy step
            at: features/steps/steps.php:4
        ...
      """

  Scenario: JUnit carries the warnings, deprecations and notices an example raised as its error output
    Given a spec file "spec/App/Noisy.spec.php":
      """
      <?php
      describe('Noisy', function () {
          it('shouts', function () {
              trigger_error('careful', E_USER_WARNING);
              trigger_error('shout is going away', E_USER_DEPRECATED);
              trigger_error('fyi', E_USER_NOTICE);
              expect(true)->toBeTrue();
          });
          it('is quiet', function () {
              expect(true)->toBeTrue();
          });
      });
      """
    When I run phpspec run with option "--format junit"
    Then the output should contain:
      """
      <system-err>Warning: careful at spec/App/Noisy.spec.php:4
      Deprecation: shout is going away at spec/App/Noisy.spec.php:5
      Notice: fyi at spec/App/Noisy.spec.php:6</system-err>
      """
    And the output should contain "<system-err>" exactly 1 times

  Scenario: JUnit carries what the steps of a scenario raised on its testcase
    Given a feature file "features/shop.feature":
      """
      Feature: Shop
        Scenario: Paying
          When a noisy step
      """
    And a step file "features/steps/steps.php":
      """
      <?php
      when('a noisy step', function () {
          trigger_error('careful', E_USER_WARNING);
      });
      """
    When I run phpspec run with option "--story --format junit"
    Then the output should contain:
      """
      <system-err>Warning: careful at features/steps/steps.php:3</system-err>
      """
