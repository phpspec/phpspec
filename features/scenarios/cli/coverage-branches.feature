Feature: Branch coverage
  As a developer
  I want to know which branches of my code the examples ran
  So that a path nobody tested does not hide behind a line that ran

  Background:
    Given a PSR-4 project with "spec" and "src" directories
    And a class "src/App/Gate.php":
      """
      <?php

      namespace App;

      class Gate
      {
          public function answer(bool $open): string
          {
              return $open ? 'open' : 'shut';
          }
      }
      """
    And a spec file "spec/App/Gate.spec.php":
      """
      <?php

      use App\Gate;

      describe('Gate', function () {
          it('opens', function () {
              expect((new Gate())->answer(true))->toBe('open');
          });
      });
      """

  Scenario: A line that ran can hold a branch that did not
    Given turbocov records branches
    When I run phpspec run under turbocov with coverage options "--coverage-branches"
    Then the output should contain "App/Gate.php"
    And the output should contain "100.0% (1/1), branches  75.0% (3/4)"
    And the output should contain "Total: 100.0% (1/1)"
    And the output should contain "Branches: 75.0% (3/4)"
    And the output should contain "Once you spec, you never go back!" exactly 1 times
    And the exit code should be 0

  Scenario: Parallel workers record branches, and the run counts what any of them ran
    Given turbocov records branches
    And a spec file "spec/App/GateShut.spec.php":
      """
      <?php

      use App\Gate;

      describe('Gate, shut', function () {
          it('shuts', function () {
              expect((new Gate())->answer(false))->toBe('shut');
          });
      });
      """
    When I run phpspec run under turbocov with coverage options "--coverage-branches --parallel=2"
    Then the output should contain "Branches: 100.0% (4/4)"
    And the exit code should be 0

  Scenario: Without the option the report says nothing of branches
    Given turbocov records branches
    When I run phpspec run under turbocov with coverage options "--coverage"
    Then the output should contain "Total: 100.0% (1/1)"
    And the output should not contain "ranches"

  Scenario: An engine that records lines only reports the lines
    When I run phpspec run under PCOV with coverage options "--coverage-branches"
    Then the output should contain "App/Gate.php"
    And the output should contain "Total: 100.0% (1/1)"
    And the output should not contain "ranches"
    And the exit code should be 0

  Scenario: A run falls short of the branches it was asked to cover
    Given turbocov records branches
    When I run phpspec run under turbocov with coverage options "--coverage-branches --coverage-min-branches=80"
    Then the output should contain "Branch coverage 75.0% is below the required 80.0%"
    And the exit code should be 1

  Scenario: A run covers the branches it was asked to
    Given turbocov records branches
    When I run phpspec run under turbocov with coverage options "--coverage-min-branches=75"
    Then the output should contain "Branch coverage 75.0% meets the required 75.0%"
    And the output should not contain "Code Coverage Report:"
    And the exit code should be 0

  Scenario: A minimum for branches cannot be judged by an engine that records none
    When I run phpspec run under PCOV with coverage options "--coverage-min-branches=75"
    Then the output should contain "Cannot enforce --coverage-min-branches=75: no branches were recorded."
    And the exit code should be 1

  Scenario: A coding agent reads the branches in the summary
    Given turbocov records branches
    When I run phpspec run under turbocov with coverage options "--coverage-branches --coverage-min-branches=80 --format=agent"
    Then the output should contain:
      """
      "branches":{"percent":75.0,"required":80.0,"met":false}
      """
    And the exit code should be 1

  Scenario: A source file no test loaded counts as not covered, its lines and its branches
    Given turbocov compiles a file without running it
    And a class "src/App/Bell.php":
      """
      <?php

      namespace App;

      class Bell
      {
          public function ring(int $times): string
          {
              if ($times > 1) {
                  return 'ding dong';
              }

              return 'ding';
          }
      }
      """
    When I run phpspec run under turbocov with coverage options "--coverage-branches --coverage-min=50"
    Then the output should contain "App/Gate.php ... 100.0% (1/1), branches  75.0% (3/4)"
    And the output should contain "App/Bell.php ...   0.0% (0/3), branches   0.0% (0/3)"
    And the output should contain "Total: 25.0% (1/4)"
    And the output should contain "Branches: 42.8% (3/7)"
    And the output should contain "Code coverage 25.0% is below the required 50.0%"
    And the output should not contain "coverage is incomplete"
    And the exit code should be 1

  Scenario: A source file no test loaded counts in a run that asked for lines alone
    Given turbocov compiles a file without running it
    And a class "src/App/Bell.php":
      """
      <?php

      namespace App;

      class Bell
      {
          public function ring(int $times): string
          {
              if ($times > 1) {
                  return 'ding dong';
              }

              return 'ding';
          }
      }
      """
    When I run phpspec run under turbocov with coverage options "--coverage"
    Then the output should contain "App/Bell.php ...   0.0% (0/3)"
    And the output should contain "Total: 25.0% (1/4)"
    And the output should not contain "ranches"
    And the exit code should be 0

  Scenario: Parallel workers leave the files none of them loaded to the run, which counts them once
    Given turbocov compiles a file without running it
    And a class "src/App/Bell.php":
      """
      <?php

      namespace App;

      class Bell
      {
          public function ring(int $times): string
          {
              if ($times > 1) {
                  return 'ding dong';
              }

              return 'ding';
          }
      }
      """
    And a spec file "spec/App/GateShut.spec.php":
      """
      <?php

      use App\Gate;

      describe('Gate, shut', function () {
          it('shuts', function () {
              expect((new Gate())->answer(false))->toBe('shut');
          });
      });
      """
    When I run phpspec run under turbocov with coverage options "--coverage-branches --parallel=2"
    Then the output should contain "App/Bell.php ...   0.0% (0/3), branches   0.0% (0/3)"
    And the output should contain "Total: 25.0% (1/4)"
    And the output should contain "Branches: 57.1% (4/7)"
    And the exit code should be 0

  Scenario: A source file that does not compile is named, as under an engine that compiles none
    Given turbocov compiles a file without running it
    And a file "src/App/Broken.php":
      """
      <?php

      namespace App;

      class Broken
      {
          public function ring(): string
          {
              return 'ding' .;
          }
      }
      """
    When I run phpspec run under turbocov with coverage options "--coverage-min=50 --coverage-min-branches=40"
    Then the output should contain "Cannot enforce --coverage-min=50: coverage is incomplete."
    And the output should contain "Cannot enforce --coverage-min-branches=40: coverage is incomplete."
    And the output should contain "No coverage was recorded for src/App/Broken.php during an example or scenario." exactly 1 times
    And the output should not contain "Branch coverage"
    And the exit code should be 1

  Scenario: The Clover report counts the branches of each file, and of all
    Given turbocov records branches
    When I run phpspec run under turbocov with coverage options "--coverage-branches --coverage-clover=clover.xml"
    Then the file "clover.xml" should contain:
      """
      <metrics statements="1" coveredstatements="1" conditionals="4" coveredconditionals="3"/>
      """
    And the exit code should be 0

  Scenario: The Clover report of a run that asked for no branches counts none
    Given turbocov records branches
    When I run phpspec run under turbocov with coverage options "--coverage-clover=clover.xml"
    Then the file "clover.xml" should not contain "conditionals"
    And the exit code should be 0

  Scenario: The HTML report shows the branches, and marks the line that holds one that did not run
    Given turbocov records branches
    When I run phpspec run under turbocov with coverage options "--coverage-branches --coverage-html=coverage"
    Then the file "coverage/index.html" should contain:
      """
      <th>Branches</th>
      """
    And the file "coverage/index.html" should contain:
      """
      <td class="num">3/4</td>
      """
    And the file "coverage/App_Gate.php.html" should contain:
      """
      <tr class="hit partial" title="1 of 4 branches did not run">
      """
    And the exit code should be 0

  Scenario: The JSON report tells how many of the branches that start on a line ran
    Given turbocov records branches
    When I run phpspec run under turbocov with coverage options "--coverage-branches --coverage-json=coverage.json"
    Then the file "coverage.json" should contain:
      """
      "branches": {
      """
    And the file "coverage.json" should contain:
      """
      "covered": 3,
      """
    And the file "coverage.json" should contain:
      """
      "total": 4
      """
    And the exit code should be 0
