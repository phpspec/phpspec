Feature: Generate code from a natural-language instruction
  As a developer
  I want to describe a change in plain English and have phpspec generate it
  So that I can drive out examples and implementation without hand-writing them

  Scenario: generate requires AI configuration
    Given no phpspec.json config
    And a phpspec.yaml config:
      """
      spec_path: spec
      """
    When I run phpspec command "generate an example for App/Calculator that adds"
    Then the output should contain "AI configuration required"
    And the output should contain "section to phpspec.yaml, for example:"
    And the output should contain "provider:"
    And the output should contain "api_key: YOUR_API_KEY"

  Scenario: accept refuses an offer left on the table longer than a day
    Given a file ".phpspec/offers.json":
      """
      {"v": 1, "offers": [{"id": "o_1df049d1", "kind": "generate", "action": "create_class", "target": "App\\Coupon", "data": {"candidates": []}, "made": 1000000000}]}
      """
    When I run phpspec command "accept o_1df049d1"
    Then the output should contain "has expired"
    And the output should contain "an offer stays for 20 minutes"
    And the exit code should be 1

  Scenario: generate analyses the instruction when AI is configured
    Given a phpspec.yaml config:
      """
      ai:
        provider: google
        api_key: test-key
      """
    And a fake AI provider
    When I run phpspec command "generate a Calculator that adds two numbers"
    Then the output should contain "Generating"

  Scenario: A provider no package provides is told as it is, the model never having been asked
    Given a phpspec.yaml config:
      """
      ai:
        provider: google
        api_key: test-key
      """
    When I run phpspec command "generate a Calculator that adds two numbers"
    Then the exit code should be 1
    And the output should contain "is not installed, and no papi provider package is."
    And the output should not contain "The model did not answer"

  Scenario: A setting the provider does not take is told as it is, the model never having been asked
    Given a phpspec.yaml config:
      """
      ai:
        provider: google
        api_key: test-key
        timeot: 5
      """
    And a fake AI provider
    When I run phpspec command "generate a Calculator that adds two numbers"
    Then the exit code should be 1
    And the output should contain:
      """
      Provider "google" has no setting "timeot". It takes: api_key, model, max_tokens, effort.
      """
    And the output should not contain "The model did not answer"

  Scenario: asking for the step bodies when all steps exist is not answered by the scaffolder
    Given a phpspec.yaml config:
      """
      ai:
        provider: google
        api_key: test-key
      """
    And a feature file "features/completing_a_task.feature":
      """
      Feature: Completing a task
        Scenario: Completing a task
          Given a starting context
          When something happens
          Then the outcome is checked
      """
    And a step file "features/steps/completing_a_task.steps.php":
      """
      <?php

      given("a starting context", function () {
          pending();
      });

      when("something happens", function () {
          pending();
      });

      then("the outcome is checked", function () {
          pending();
      });
      """
    And a fake AI provider
    When I run phpspec command "generate the body of the steps in features/completing_a_task.feature"
    Then the output should not contain "steps.php"
    And the output should not contain "pending();"

  Scenario: a bare feature filename lands under the features directory, not the project root
    Given a phpspec.yaml config:
      """
      ai:
        provider: google
        api_key: test-key
      """
    When I run phpspec command "generate a feature for completing_a_task.feature"
    Then the output should contain "features/completing_a_task.feature"
    When I accept the offers phpspec made
    Then a file "features/completing_a_task.feature" should be generated
    And the file "features/completing_a_task.feature" should contain "Feature:"

  Scenario: generate writes step definitions for the last-touched feature deterministically
    Given a phpspec.yaml config:
      """
      ai:
        provider: google
        api_key: test-key
      """
    And a feature file "features/adding_a_task.feature":
      """
      Feature: Adding a task
        Scenario: Adding a task
          Given I have a todo list
          When I add the task "Buy milk"
          Then I should have 1 task on my list
      """
    When I run phpspec command "generate the steps"
    Then the output should contain "features/steps/steps.php"
    And the output should contain "phpspec accept o_"
    When I accept the offers phpspec made
    Then the file "features/steps/steps.php" should contain "given("

  Scenario: generate appends the steps of another feature to steps.php, skipping a step already defined
    Given a phpspec.yaml config:
      """
      ai:
        provider: google
        api_key: test-key
      """
    And a step file "features/steps/steps.php":
      """
      <?php
      given("I have a todo list", function () {
          pending();
      });
      """
    And a feature file "features/clearing_tasks.feature":
      """
      Feature: Clearing tasks
        Scenario: Clearing
          Given I have a todo list
          When I clear the list
      """
    When I run phpspec command "generate the steps"
    Then the output should contain "features/steps/steps.php"
    When I accept the offers phpspec made
    Then the file "features/steps/steps.php" should contain "I have a todo list" exactly 1 times
    And the file "features/steps/steps.php" should contain "I clear the list"
    And no file "features/steps/clearing_tasks.steps.php" should be generated
