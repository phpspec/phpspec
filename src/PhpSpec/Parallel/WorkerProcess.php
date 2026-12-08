<?php

/*
 * This file is part of PhpSpec, A php toolset to drive emergent
 * design by specification.
 *
 * (c) Marcello Duarte <marcello.duarte@gmail.com>
 * (c) Konstantin Kudryashov <ever.zet@gmail.com>
 * (c) Ciaran McNulty <ciaran@ciaranmcnulty.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PhpSpec\Parallel;

use PhpSpec\ByReturnValue;
use PhpSpec\Result\ExampleResult;
use PhpSpec\Result\FeatureResult;
use PhpSpec\Result\SpecificationResult;
use PhpSpec\Specification\ExampleError;
use PhpSpec\StopConditions;

/**
 * @internal
 * Wraps a single child process that runs phpspec on the files it is handed,
 * one at a time over its standard input, and reports each result back over
 * the wire, one line per spec or feature.
 */
final class WorkerProcess
{
    /** @var resource|null */
    private $process = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    private string $stdout = '';
    private string $stderr = '';
    private ?int $exitCode = null;

    private readonly Wire $wire;

    private ?string $running = null;

    private ?string $stderrFile = null;

    /** @var list<string> the files the worker has reported so far */
    private array $reported = [];

    private bool $ended = false;

    private bool $stopped = false;

    /**
     * @param string $phpspecBin absolute path to the phpspec binary
     * @param string|null $coveragePartial file path for the worker to dump raw coverage state to, or null to run without coverage
     * @param list<string> $childOptions the options the parent was started with that set up the project (a named config, a bootstrap), forwarded so the worker runs against the same one
     * @param StopConditions $stop the conditions the worker halts on, as its parent does
     * @param string|null $filter the title filter the parent runs under, forwarded so a worker selects as it did
     * @param string|null $tags the tag expression the parent runs under, forwarded likewise
     * @param list<string> $phpOptions the php options the worker runs under, which switch its coverage engine on or off
     * @param int $number which worker this is, from 1, told to it as PHPSPEC_WORKER and TEST_TOKEN so each can keep a database of its own
     * @param bool $perExample whether the worker credits each covered line to the example that ran it, which only the JSON report reads
     */
    public function __construct(
        private readonly string $phpspecBin,
        private readonly ?string $coveragePartial = null,
        private readonly array $childOptions = [],
        private readonly StopConditions $stop = new StopConditions(),
        private readonly ?string $filter = null,
        private readonly ?string $tags = null,
        private readonly array $phpOptions = [],
        private readonly int $number = 1,
        private readonly bool $perExample = false,
    ) {
        $this->wire = new Wire();
    }

    /**
     * Builds the child process command line. Coverage-enabled workers dump
     * their raw coverage state to the partial path.
     *
     * @return list<string> the command and its arguments
     */
    public function buildCommand(): array
    {
        $command = [
            PHP_BINARY,
            ...$this->phpOptions,
            $this->phpspecBin,
            'run',
            '--queue',
            '-f', 'wire',
            '--no-ansi',
            '--no-interaction',
        ];

        if ($this->coveragePartial !== null) {
            $command[] = '--coverage-partial=' . $this->coveragePartial;
        }

        if ($this->coveragePartial !== null && $this->perExample) {
            $command[] = '--coverage-per-example';
        }

        array_push($command, ...$this->childOptions);

        if ($this->filter !== null) {
            $command[] = '--filter=' . $this->filter;
        }

        if ($this->tags !== null) {
            $command[] = '--tags=' . $this->tags;
        }

        array_push($command, ...$this->stop->options());

        return $command;
    }

    /**
     * Spawns the child phpspec process with a non-blocking socket for its report,
     * keeping its standard input open to hand it files.
     */
    public function start(): void
    {
        $command = $this->buildCommand();

        // A socket, not a pipe: on Windows a read from an empty pipe waits however
        // it was set up, and a worker waiting for its next file would never get it.
        // Its error stream goes to a file: what a worker last says is read once it
        // has gone, and a socket on Windows does not keep it that long.
        $this->stderrFile = (string) tempnam(sys_get_temp_dir(), 'phpspec_worker_stderr_');
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['socket'],
            2 => ['file', $this->stderrFile, 'w'],
        ];

        $cwd = getcwd();
        $environment = EmptyEnvironment::handedOver([...getenv(), 'PHPSPEC_WORKER' => (string) $this->number, 'TEST_TOKEN' => (string) $this->number]);
        $process = proc_open($command, $descriptors, $this->pipes, $cwd !== false ? $cwd : null, $environment);

        if (!is_resource($process)) {
            throw new \RuntimeException('Failed to start worker process');
        }

        $this->process = $process;

        stream_set_blocking($this->pipes[1], false);
    }

    /**
     * Hands the worker a file to run, by the targets it runs in it.
     *
     * @param list<string> $targets
     */
    public function give(string $file, array $targets): void
    {
        $this->running = $file;

        if (!isset($this->pipes[0])) {
            return;
        }

        $line = $this->wire->give($targets) . "\n";

        // A worker that died has closed its end, and is reported once it is
        // seen to be done.
        (new ByReturnValue())->call(fn(): int|false => fwrite($this->pipes[0], $line));
    }

    /**
     * Whether the worker ran what it was handed and waits for another file.
     */
    public function wantsWork(): bool
    {
        return $this->running === null && isset($this->pipes[0]);
    }

    /**
     * Tells the worker no file is left, so it ends its report once through.
     */
    public function finish(): void
    {
        if (isset($this->pipes[0])) {
            fclose($this->pipes[0]);
            unset($this->pipes[0]);
        }
    }

    /**
     * Checks whether the child process is still running and captures the exit code when it finishes.
     */
    public function isRunning(): bool
    {
        if (!is_resource($this->process)) {
            return false;
        }

        $status = proc_get_status($this->process);
        if (!$status['running']) {
            $this->exitCode = $status['exitcode'];
            return false;
        }

        return true;
    }

    /**
     * Non-blocking read of what the child process has reported so far.
     */
    public function read(): void
    {
        if (!is_resource($this->process)) {
            return;
        }

        $read = $this->pipes();
        if ($read === []) {
            return;
        }

        $write = null;
        $except = null;

        // A signal arriving mid-wait makes it warn and answer false: nothing to read yet.
        if ((new ByReturnValue())->call(static function () use (&$read, &$write, &$except): int|false {
            return stream_select($read, $write, $except, 0);
        }) > 0) {
            foreach ($read as $pipe) {
                $this->stdout .= (string) stream_get_contents($pipe);

                // A pipe the worker closed would wake every wait at once.
                if (feof($pipe)) {
                    $this->closePipe($pipe);
                }
            }
        }
    }

    /**
     * The stream the worker reports on, while it is open, for a wait across workers.
     *
     * @return list<resource>
     */
    public function pipes(): array
    {
        return array_filter([$this->pipes[1] ?? null], 'is_resource');
    }

    /**
     * Sends SIGTERM to the child process and closes all pipes.
     */
    public function terminate(): void
    {
        $this->stopped = true;
        $process = $this->process;
        if ($process !== null && is_resource($process)) {
            proc_terminate($process);
            $this->closePipes();
            proc_close($process);
            $this->process = null;
            $this->readStderr();
        }
    }

    /**
     * Returns the child process exit code, or null if still running.
     */
    public function getExitCode(): ?int
    {
        return $this->exitCode;
    }

    /**
     * Returns all captured stderr output from the child process.
     */
    public function getStderr(): string
    {
        return $this->stderr;
    }

    /**
     * The results whose lines have fully arrived since the last take, in the
     * order the worker reported them. A line still arriving waits for the
     * next read.
     *
     * @return list<SpecificationResult|FeatureResult>
     */
    public function takeResults(): array
    {
        $results = [];

        while (($newline = strpos($this->stdout, "\n")) !== false) {
            $line = rtrim(substr($this->stdout, 0, $newline), "\r");
            $this->stdout = substr($this->stdout, $newline + 1);
            $decoded = $this->wire->decode($line);

            if ($decoded === WireMark::Ended) {
                $this->ended = true;
            } elseif ($decoded === WireMark::Ran) {
                $this->running = null;
            } elseif ($decoded !== null) {
                $this->reported[] = $decoded->getPath();
                $results[] = $decoded;
            }
        }

        return $results;
    }

    /**
     * Everything the worker still had to report once it is done, and an error
     * on the file it was running but never reported when it died before
     * ending its report.
     *
     * @return list<SpecificationResult|FeatureResult>
     */
    public function getResults(): array
    {
        $this->drainPipes();
        $this->closePipes();
        if (is_resource($this->process)) {
            proc_close($this->process);
            $this->process = null;
        }

        $this->readStderr();
        $results = $this->takeResults();

        return $this->ended ? $results : [...$results, ...$this->unreported()];
    }

    /**
     * Why the coverage this worker collected never reached the parent, or null
     * when it did, or when none was asked for. Read once the worker is done.
     */
    public function lostCoverage(): ?string
    {
        if ($this->coveragePartial === null || is_file($this->coveragePartial)) {
            return null;
        }

        $message = $this->stopped
            ? 'Coverage is incomplete: a worker was stopped with the run before handing over its coverage.'
            : sprintf('Coverage is incomplete: a worker exited %s before handing over its coverage.', $this->exited());
        $said = trim($this->stderr);

        return $said === '' ? $message : $message . "\n" . $said;
    }

    /**
     * An error on each of these files, which the worker died before reporting.
     *
     * @param list<string> $files
     * @return list<SpecificationResult>
     */
    public function leftBehind(array $files): array
    {
        return array_map(function (string $path): SpecificationResult {
            $example = new ExampleResult(basename($path), [], true);
            $example->setError(ExampleError::fromReport($this->died($path), \RuntimeException::class));

            return new SpecificationResult(basename($path), [$example], $path);
        }, $files);
    }

    /**
     * @return list<SpecificationResult>
     */
    private function unreported(): array
    {
        $reported = array_map(self::samePathKey(...), $this->reported);

        if ($this->running === null || in_array(self::samePathKey($this->running), $reported, true)) {
            return [];
        }

        return $this->leftBehind([$this->running]);
    }

    private function died(string $path): string
    {
        $message = sprintf('The worker exited %s before reporting %s.', $this->exited(), $path);
        $said = trim($this->stderr);

        return $said === '' ? $message : $message . "\n" . $said;
    }

    private function exited(): string
    {
        return $this->exitCode === null ? 'without a code' : 'with code ' . $this->exitCode;
    }

    private static function samePathKey(string $path): string
    {
        return realpath($path) ?: $path;
    }

    /**
     * Reads all that remains of the worker's report.
     */
    private function drainPipes(): void
    {
        if (isset($this->pipes[1]) && is_resource($this->pipes[1])) {
            stream_set_blocking($this->pipes[1], true);
            $this->stdout .= (string) stream_get_contents($this->pipes[1]);
        }
    }

    /**
     * Takes what the worker said on its error stream, once it has gone.
     */
    private function readStderr(): void
    {
        if ($this->stderrFile === null) {
            return;
        }

        $this->stderr .= (string) file_get_contents($this->stderrFile);
        $file = $this->stderrFile;
        $this->stderrFile = null;
        (new ByReturnValue())->call(static fn(): bool => unlink($file));
    }

    /**
     * @param resource $pipe
     */
    private function closePipe($pipe): void
    {
        foreach ($this->pipes as $key => $open) {
            if ($open === $pipe) {
                fclose($open);
                unset($this->pipes[$key]);
            }
        }
    }

    /**
     * Closes all open pipe resources and resets the pipes array.
     */
    private function closePipes(): void
    {
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->pipes = [];
    }
}
