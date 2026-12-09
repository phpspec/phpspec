<?php

/**
 * Runner steps — all When steps that execute phpspec commands
 * in the temporary project directory.
 */

if (!function_exists('_phpspec_exec')) {
    /**
     * The environment a scenario's phpspec runs in: this run's, less what
     * makes a phpspec this run's own: its interactive shell, the mode it gave
     * Xdebug, and the mark of a run that started itself again.
     *
     * @param array<string, string> $over what to set over it
     * @return array<string, string>
     */
    function _phpspec_environment(array $over = []): array
    {
        return [...array_diff_key(getenv(), ['SHELL_INTERACTIVE' => true, 'XDEBUG_MODE' => true, \PhpSpec\Coverage\CoverageEngines::RESTARTED => true]), ...$over];
    }

    function _phpspec_exec(object $world, string $args, bool $interactive = false): void
    {
        if ($world->fakeProvider ?? false) {
            _phpspec_exec_subprocess($world, $args, $interactive, env: $interactive ? ['SHELL_INTERACTIVE' => '1'] : [], bin: _phpspec_bin_with_fake_provider($world));

            return;
        }

        if (!$interactive) {
            try {
                $result = \PhpSpec\InProcessRunner::run($world->projectDir, $args);
                $world->exitCode = $result->exitCode;
                $world->output = $result->output;
                return;
            } catch (\PhpSpec\SymbolConflictException) {
                // It would see what an earlier run declared: a fresh process sees only its own
            } catch (\Error $e) {
                if (!str_contains($e->getMessage(), 'Cannot declare class')
                    && !str_contains($e->getMessage(), 'Cannot redeclare class')
                    && !str_contains($e->getMessage(), 'Cannot declare interface')
                    && !str_contains($e->getMessage(), 'Cannot redeclare function')) {
                    throw $e;
                }
                // Class/interface redefinition — fall back to subprocess
            }
        }

        _phpspec_exec_subprocess($world, $args, $interactive, env: $interactive ? ['SHELL_INTERACTIVE' => '1'] : []);
    }

    /**
     * @param string|list<string> $args a command line, or the arguments as a process takes them
     * @param array<string, string> $env what to set in the environment phpspec runs in, over this one's
     */
    function _phpspec_exec_subprocess(object $world, string|array $args, bool $interactive = false, string $engine = 'off', ?string $answers = null, array $php = [], array $env = [], ?string $bin = null): void
    {
        $switches = match ($engine) {
            'xdebug' => ['-d', 'xdebug.mode=coverage', '-d', 'pcov.enabled=0'],
            'pcov' => ['-d', 'pcov.enabled=1', '-d', 'xdebug.mode=off'],
            'turbocov' => [],
            default => ['-d', 'pcov.enabled=0', '-d', 'xdebug.mode=off', '-d', 'turbocov.enabled=0'],
        };
        $cmd = [$world->phpBin, ...$switches, ...$php, $bin ?? $world->phpspecBin, ...(is_array($args) ? $args : \PhpSpec\InProcessRunner::argv($args))];

        // The error stream goes to a file rather than a second pipe: reading
        // two pipes one after the other deadlocks once the child fills the one
        // nobody is reading yet, and Windows pipes are small.
        $errorFile = tempnam(sys_get_temp_dir(), 'phpspec_stderr_');
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', $errorFile, 'w'],
        ];

        $process = proc_open($cmd, $descriptors, $pipes, $world->projectDir, _phpspec_environment($env));

        if ($answers !== null) {
            fwrite($pipes[0], implode("\n", array_map('trim', explode(',', $answers))) . "\n");
        } elseif ($interactive) {
            fwrite($pipes[0], str_repeat("y\n", 30));
        }
        fclose($pipes[0]);

        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        $world->exitCode = proc_close($process);
        $stderr = (string) file_get_contents($errorFile);
        unlink($errorFile);
        $world->output = $stdout . $stderr;
        // Kept apart as well: a machine-readable format owns standard output
        // alone, and PHP's own error text belongs on the error stream.
        $world->stdout = $stdout;
    }

    /**
     * Writes a phpspec entry point into the project whose installed AI
     * providers are the fake catalogue's, in place of papi's.
     */
    function _phpspec_bin_with_fake_provider(object $world): string
    {
        $bin = $world->projectDir . '/_phpspec_with_fake_provider.php';
        file_put_contents($bin, sprintf(<<<'PHP'
            <?php
            require __DIR__ . '/vendor/autoload.php';
            require %s;
            require %s;

            (new PhpSpec\Console\Application(null, new PhpSpec\Acceptance\Support\FakeProviderCatalogue()))->run();
            PHP, var_export(realpath(__DIR__ . '/../support/FakeProvider.php'), true), var_export(realpath(__DIR__ . '/../support/FakeProviderCatalogue.php'), true)));

        return $bin;
    }

    /**
     * Runs phpspec with an input that stays open and never says anything, and
     * fails the step when phpspec is still waiting on it after a while.
     */
    function _phpspec_exec_with_silent_input(object $world, string $args, int $patience = 20): void
    {
        $outputFile = (string) tempnam(sys_get_temp_dir(), 'phpspec_stdout_');
        $errorFile = (string) tempnam(sys_get_temp_dir(), 'phpspec_stderr_');
        $cmd = [$world->phpBin, '-d', 'pcov.enabled=0', '-d', 'xdebug.mode=off', $world->phpspecBin, ...\PhpSpec\InProcessRunner::argv($args)];
        $process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $outputFile, 'w'], 2 => ['file', $errorFile, 'w']], $pipes, $world->projectDir, _phpspec_environment());

        $deadline = microtime(true) + $patience;
        while (($status = proc_get_status($process))['running'] && microtime(true) < $deadline) {
            usleep(50000);
        }

        if ($status['running']) {
            proc_terminate($process);
        }

        fclose($pipes[0]);
        proc_close($process);
        $world->exitCode = $status['exitcode'];
        $world->output = file_get_contents($outputFile) . file_get_contents($errorFile);
        unlink($outputFile);
        unlink($errorFile);

        if ($status['running']) {
            throw new \RuntimeException(sprintf("phpspec was still waiting on its input after %d seconds.\nOutput:\n%s", $patience, $world->output));
        }
    }
}

// -- Basic run commands ------------------------------------------------

when('I run phpspec run', function () {
    _phpspec_exec($this, 'run');
});

when('I run the spec', function () {
    _phpspec_exec($this, 'run');
});

when('I run phpspec run with option {string}', function (string $options) {
    _phpspec_exec($this, 'run ' . $options);
});

if (!function_exists('_phpspec_offer_ids')) {
    /**
     * The ids on the table, as a reader would take them from the offer book.
     *
     * @return list<string>
     */
    function _phpspec_offer_ids(object $world): array
    {
        $book = $world->projectDir . '/.phpspec/offers.json';

        if (!file_exists($book)) {
            throw new \RuntimeException("No offers were made: $book does not exist.");
        }

        $ids = array_column(json_decode((string) file_get_contents($book), true)['offers'] ?? [], 'id');

        if ($ids === []) {
            throw new \RuntimeException('The offer book is empty.');
        }

        return $ids;
    }
}

// Taking what PhpSpec last offered, the way a reader does: by the ids on the
// table, in a second command, after the offers have been seen.
when('I accept the offers phpspec made', function () {
    _phpspec_exec($this, 'accept ' . implode(' ', _phpspec_offer_ids($this)));
});

when('I accept the offers phpspec made with option {string}', function (string $options) {
    _phpspec_exec($this, 'accept ' . implode(' ', _phpspec_offer_ids($this)) . ' ' . $options);
});

// A run expected to kill its process (a fatal in a spec file) must not take
// this suite down with it, so it always gets a process of its own.
when('I run phpspec run in a fresh process with option {string}', function (string $options) {
    _phpspec_exec_subprocess($this, 'run ' . $options);
});

// A pipe is no terminal, so a run attended at one is stood in for by the
// override a person piping answers on purpose would set.
when('I run phpspec run in a fresh process as if at a terminal', function () {
    _phpspec_exec_subprocess($this, 'run', env: ['SHELL_INTERACTIVE' => '1']);
});

when('I run phpspec run in a fresh process', function () {
    _phpspec_exec_subprocess($this, 'run');
});

// A command line exactly as a shell hands it over, in a process of its own, so
// standard output is read apart from the error stream.
when('I run phpspec command {string} in a fresh process', function (string $command) {
    _phpspec_exec_subprocess($this, $command);
});

// The rerun a report hands over, run exactly as handed: its arguments go to a
// process of their own, started where the run was. The run's own report is
// kept to compare the replay with.
when('I run the rerun the reported entry hands over', function () {
    $this->original = $this->stdout;

    foreach (explode("\n", trim($this->stdout)) as $line) {
        $event = json_decode($line, true);

        if (($event['event'] ?? null) === 'example' && isset($event['rerun_argv'])) {
            _phpspec_exec_subprocess($this, $event['rerun_argv']);

            return;
        }
    }

    throw new \RuntimeException('No reported entry hands over a rerun.');
});

// A terminal PhpSpec can print a question to, with nothing behind it to answer:
// the subprocess gets its input closed rather than fed.
when('I run phpspec run with nobody to answer it', function () {
    _phpspec_exec_subprocess($this, 'run');
});

when('I run phpspec run {string}', function (string $path) {
    _phpspec_exec($this, 'run ' . $path);
});

// -- Api command -------------------------------------------------------

when('I run phpspec api', function () {
    _phpspec_exec($this, 'api');
});

when('I run phpspec api with option {string}', function (string $options) {
    _phpspec_exec($this, 'api ' . $options);
});

// -- Guard command -----------------------------------------------------

when('I run phpspec guard', function () {
    _phpspec_exec($this, 'guard');
});

when('I run phpspec guard with option {string}', function (string $options) {
    _phpspec_exec($this, 'guard ' . $options);
});

// -- Coverage runs (subprocess so the engine can be switched on) ---------

when('I run phpspec run with coverage options {string}', function (string $options) {
    if (!extension_loaded('xdebug')) {
        skip('Xdebug is not available');
    }
    _phpspec_exec_subprocess($this, 'run ' . $options, engine: 'xdebug');
});

given('php loads the Zend extension {string} only when its command line asks', function (string $file) {
    $count = function (array $php) {
        $process = proc_open([$this->phpBin, ...$php, '-r', 'echo count(get_loaded_extensions(true));'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $printed = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($process);

        return (int) $printed;
    };

    if ($count(['-d', 'zend_extension=' . $file]) !== $count([]) + 1) {
        skip(sprintf('php loads %s whatever its command line asks, or cannot load it', $file));
    }
});

given('PHP is at least {string}', function (string $version) {
    if (version_compare(PHP_VERSION, $version, '<')) {
        skip(sprintf('PHP %s is older than %s', PHP_VERSION, $version));
    }
});

given('PCOV is loaded', function () {
    if (!extension_loaded('pcov')) {
        skip('PCOV is not available');
    }
});

when('I run phpspec run under php {string} with option {string}', function (string $php, string $options) {
    _phpspec_exec_subprocess($this, 'run ' . $options, php: \PhpSpec\InProcessRunner::argv($php));
});

when('I run phpspec run under PCOV with coverage options {string}', function (string $options) {
    if (!extension_loaded('pcov')) {
        skip('PCOV is not available');
    }
    _phpspec_exec_subprocess($this, 'run ' . $options, engine: 'pcov');
});

given('turbocov records branches', function () {
    if (ini_get('turbocov.branches') === false) {
        skip('turbocov with branch mode is not available');
    }
});

given('turbocov compiles a file without running it', function () {
    if (!function_exists('turbocov\\compile_file')) {
        skip('turbocov that compiles a file without running it is not available');
    }
});

when('I run phpspec run under turbocov with coverage options {string}', function (string $options) {
    if (!extension_loaded('turbocov')) {
        skip('turbocov is not available');
    }
    _phpspec_exec_subprocess($this, 'run ' . $options, engine: 'turbocov');
});

when('I run phpspec run under php {string} with turbocov and coverage options {string}', function (string $php, string $options) {
    if (!extension_loaded('turbocov')) {
        skip('turbocov is not available');
    }
    _phpspec_exec_subprocess($this, 'run ' . $options, engine: 'turbocov', php: \PhpSpec\InProcessRunner::argv($php));
});

// -- Describe command --------------------------------------------------

when('I run phpspec describe {string}', function (string $class) {
    _phpspec_exec($this, 'describe ' . $class);
    $specPath = str_replace('\\', '/', $class);
    $this->lastFile = $this->projectDir . '/spec/' . $specPath . '.spec.php';
});

when('I run phpspec describe {string} with option {string}', function (string $class, string $options) {
    _phpspec_exec($this, 'describe ' . $class . ' ' . $options);
    $specPath = str_replace('\\', '/', $class);
    $this->lastFile = $this->projectDir . '/spec/' . $specPath . '.spec.php';
});

when('I run phpspec describe {string} answering {string}', function (string $class, string $answers) {
    _phpspec_exec_subprocess($this, 'describe ' . $class, answers: $answers, env: ['SHELL_INTERACTIVE' => '1']);
});

// -- Exemplify command -------------------------------------------------

when('I run phpspec exemplify {string} {string}', function (string $class, string $method) {
    _phpspec_exec($this, 'exemplify ' . $class . ' ' . $method);
    $specPath = str_replace('\\', '/', $class);
    $this->lastFile = $this->projectDir . '/spec/' . $specPath . '.spec.php';
});

// -- Interactive run (auto-answer "y" to prompts) ----------------------

when('I run phpspec run and answer {string} to generation prompts', function (string $_answer) {
    _phpspec_exec($this, 'run', interactive: true);
});

when('I run phpspec run with option {string} and answer {string} to generation prompts', function (string $options, string $_answer) {
    _phpspec_exec($this, 'run ' . $options, interactive: true);
});

when('I run phpspec run {string} and answer {string} to generation prompts', function (string $path, string $_answer) {
    _phpspec_exec($this, 'run ' . $path, interactive: true);
});

when('I run phpspec run {string} answering {string}', function (string $path, string $answers) {
    _phpspec_exec_subprocess($this, 'run ' . $path, answers: $answers, env: ['SHELL_INTERACTIVE' => '1']);
});

when('I pipe {string} into phpspec run', function (string $answers) {
    _phpspec_exec_subprocess($this, 'run', answers: $answers);
});

when('I pipe {string} into phpspec run with option {string} and SHELL_INTERACTIVE=1', function (string $answers, string $options) {
    _phpspec_exec_subprocess($this, 'run ' . $options, answers: $answers, env: ['SHELL_INTERACTIVE' => '1']);
});

when('I run phpspec run with an input that never answers', function () {
    _phpspec_exec_with_silent_input($this, 'run');
});

when('I run phpspec run with option {string} and an input that never answers', function (string $options) {
    _phpspec_exec_with_silent_input($this, 'run ' . $options);
});

// -- Implementation steps (bdd-workflow) --------------------------------

when('I implement the greet method to return {string}', function (string $_value) {
    $file = $this->projectDir . '/src/App/Greeter.php';
    file_put_contents($file, <<<'PHP'
    <?php
    namespace App;

    class Greeter {
        public function greet(string $name): string {
            return "Hello, $name!";
        }
    }
    PHP);
});

when('I implement the Greeter class', function () {
    $file = $this->projectDir . '/src/App/Greeter.php';
    $dir = dirname($file);
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    file_put_contents($file, <<<'PHP'
    <?php
    namespace App;

    class Greeter {
        public function greet(string $name): string {
            return "Hello, $name!";
        }
    }
    PHP);
});
