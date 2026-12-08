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

namespace PhpSpec\Console\Command;

use DOMException;
use InvalidArgumentException;
use PhpSpec\CodeGeneration\StepsHome;
use PhpSpec\CodeGeneration\SurroundingCode;
use PhpSpec\Configuration;
use PhpSpec\Console\Command\Run\CodeGenerator;
use PhpSpec\Console\Command\Run\CoverageReporter;
use PhpSpec\Console\Command\Run\Generation;
use PhpSpec\Console\Command\Run\GenerationCandidates;
use PhpSpec\Console\Command\Run\GenerationReport;
use PhpSpec\Console\Command\Run\OptionValues;
use PhpSpec\Console\Command\Run\RunOutcome;
use PhpSpec\Console\Command\Run\SuiteSummary;
use PhpSpec\Console\InternalOptions;
use PhpSpec\Coverage\CoverageAdapter;
use PhpSpec\Coverage\CoverageEngines;
use PhpSpec\Coverage\CoverageOptions;
use PhpSpec\Coverage\CoverageRefusal;
use PhpSpec\Coverage\CoverageVerdict;
use PhpSpec\Coverage\Exclusions;
use PhpSpec\Extensions\ExtensionLoader;
use PhpSpec\Extensions\FormatterBridge;
use PhpSpec\Extensions\ListenerBridge;
use PhpSpec\FileLoadException;
use PhpSpec\FilterRegistry;
use PhpSpec\Guard\Coverage;
use PhpSpec\Guard\Inspection;
use PhpSpec\Guard\Report as GuardReport;
use PhpSpec\LineTargetRegistry;
use PhpSpec\Loader;
use PhpSpec\Mock\ArrangingCode;
use PhpSpec\Offers\Offer;
use PhpSpec\Offers\OfferBook;
use PhpSpec\Parallel\ParallelRunner;
use PhpSpec\Parallel\WireFormatter;
use PhpSpec\Parallel\WorkQueue;
use PhpSpec\Process\ChildPhp;
use PhpSpec\ProjectRoot;
use PhpSpec\RealFilesystem;
use PhpSpec\Report\Formatter;
use PhpSpec\Report\Formatter\Agent;
use PhpSpec\Report\Formatter\Agent\Offers;
use PhpSpec\Report\Formatter\Agent\ShutdownProcessEnd;
use PhpSpec\Report\Formatter\Dot;
use PhpSpec\Report\Formatter\Html;
use PhpSpec\Report\Formatter\Junit;
use PhpSpec\Report\Formatter\Pretty;
use PhpSpec\Report\Formatter\Pretty\PrettyViews;
use PhpSpec\Report\Formatter\Tap;
use PhpSpec\Result\ExampleResult;
use PhpSpec\Result\Outcomes;
use PhpSpec\Result\ScenarioResult;
use PhpSpec\Result\StepResult;
use PhpSpec\Result\SuiteResult;
use PhpSpec\Results;
use PhpSpec\Runner;
use PhpSpec\RunTargets;
use PhpSpec\StopConditions;
use PhpSpec\StoryBDD\TagExpression;
use PhpSpec\TemporaryDirectory;
use PhpSpec\TitleFilter;
use Random\RandomException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument as Argument;
use Symfony\Component\Console\Input\InputInterface as Input;
use Symfony\Component\Console\Input\InputOption as Option;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface as Output;
use Symfony\Component\Console\Output\StreamOutput;

/**
 * @internal
 * CLI command that runs specs and features, orchestrating the full lifecycle: bootstrap loading,
 * spec loading, execution, result formatting, coverage collection, and interactive code generation.
 */
final class Run extends Command implements InternalOptions
{
    /** @var array<int, string> partial coverage state files written by parallel workers */
    private array $coveragePartials = [];

    /** The directory the parallel workers write their partial coverage to, until it is merged. */
    private ?TemporaryDirectory $coverageDirectory = null;

    /** @var list<string> why the coverage of each worker that never handed it over was lost */
    private array $coverageLost = [];

    /** What this run could generate, scanned once and shared by everything that reports it. */
    private ?GenerationCandidates $candidates = null;

    private readonly OfferBook $offers;

    private readonly CoverageEngines $engines;

    /**
     * @param Loader $loader the spec/feature file loader
     * @param Runner $runner the spec runner
     * @param Configuration $config the project configuration
     */
    public function __construct(
        private readonly Loader $loader,
        private readonly Runner $runner,
        private readonly Configuration $config = new Configuration(),
        private readonly ?ExtensionLoader $extensionLoader = null,
        ?OfferBook $offers = null,
        ?CoverageEngines $engines = null,
    ) {
        $this->offers = $offers ?? new OfferBook();
        $this->engines = $engines ?? CoverageEngines::of($config);

        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('run')
            ->setDefinition([
                new Argument(
                    'files',
                    Argument::OPTIONAL | Argument::IS_ARRAY,
                    'Spec/feature paths to run',
                ),
            ])
            ->addOption('stop-on-failure', null, Option::VALUE_NONE, 'Stop on first failure or error')
            ->addOption('stop-on-error', null, Option::VALUE_NONE, 'Stop on first error')
            ->addOption('stop-on-warning', null, Option::VALUE_NONE, 'Stop on first warning')
            ->addOption('stop-on-deprecation', null, Option::VALUE_NONE, 'Stop on first deprecation')
            ->addOption('stop-on-notice', null, Option::VALUE_NONE, 'Stop on first notice')
            ->addOption('stop-on-pending', null, Option::VALUE_NONE, 'Stop on first pending example')
            ->addOption('stop-on-skipped', null, Option::VALUE_NONE, 'Stop on first skipped example')
            ->addOption('stop-on-problems', null, Option::VALUE_NONE, 'Stop on any non-pass result')
            ->addOption('filter', null, Option::VALUE_REQUIRED, 'Run only specs matching pattern')
            ->addOption('tags', null, Option::VALUE_REQUIRED, 'Run only the scenarios a Cucumber tag expression selects, e.g. "@smoke and not @wip"')
            ->addOption('paths-from', null, Option::VALUE_REQUIRED, 'Read spec/feature paths to run from a file, one per line')
            ->addOption('format', 'f', Option::VALUE_REQUIRED | Option::VALUE_IS_ARRAY, 'Output format(s): pretty, dot, tap, junit, html, agent (JSON Lines for coding agents); repeatable, pair each with -o', [])
            ->addOption('out', 'o', Option::VALUE_REQUIRED | Option::VALUE_IS_ARRAY, 'Report destination for the corresponding --format; "std" is the console', [])
            ->addOption('order', null, Option::VALUE_REQUIRED, 'Run order: default, or random')
            ->addOption('seed', null, Option::VALUE_REQUIRED, 'Shuffle the run by this seed, as a random run prints it')
            ->addOption('profile', null, Option::VALUE_OPTIONAL, 'Show N slowest examples', false)
            ->addOption('bootstrap', 'b', Option::VALUE_REQUIRED, 'PHP file to require before running specs')
            ->addOption('all', null, Option::VALUE_NONE, 'Run all suites (specs and features)')
            ->addOption('story', null, Option::VALUE_NONE, 'Run only features (story BDD)')
            ->addOption('fake', null, Option::VALUE_NONE, 'Generate method bodies with hardcoded return values from specs')
            ->addOption('accept-offers', null, Option::VALUE_NONE, 'Apply all pending code-generation offers non-interactively, then exit (for --format=agent consumers)')
            ->addOption('coverage', null, Option::VALUE_NONE, 'Generate code coverage report')
            ->addOption('coverage-clover', null, Option::VALUE_REQUIRED, 'Generate Clover XML coverage report to file')
            ->addOption('coverage-html', null, Option::VALUE_REQUIRED, 'Generate HTML coverage report to directory')
            ->addOption('coverage-branches', null, Option::VALUE_NONE, 'Report the branches that ran too, where the coverage engine records them')
            ->addOption('coverage-min', null, Option::VALUE_REQUIRED, 'Fail if coverage is below this percentage')
            ->addOption('coverage-min-branches', null, Option::VALUE_REQUIRED, 'Fail if the branches that ran are below this percentage')
            ->addOption('coverage-json', null, Option::VALUE_REQUIRED, 'Generate JSON coverage report with per-example detail, for mutation testing tools')
            ->addOption('coverage-src', null, Option::VALUE_REQUIRED, 'Source directory to scope coverage reports to (overrides config src_path)')
            ->addOption('coverage-partial', null, Option::VALUE_REQUIRED, 'Dump raw coverage state to a file (internal, used by parallel workers)')
            ->addOption('suite-check', null, Option::VALUE_NONE, 'Run every example whatever the config stops on, keeping no offers (internal, used by refactor\'s suite check)')
            ->addOption('queue', null, Option::VALUE_NONE, 'Run the files handed over on standard input, one at a time (internal, used by parallel workers)')
            ->addOption('coverage-per-example', null, Option::VALUE_NONE, 'Credit each covered line to the example that ran it (internal, used by parallel workers)')
            ->addOption('parallel', null, Option::VALUE_OPTIONAL, 'Run specs in parallel processes (--parallel=N for N workers)', false)
            ->setDescription('Runs specifications');
    }

    /**
     * Orchestrates the full spec/feature run lifecycle.
     *
     * 1. Loads the bootstrap file (--bootstrap, phpspec.json, or vendor/autoload.php).
     *    Exits early with code 1 if the specified bootstrap file does not exist.
     *
     * 2. Registers PSR-4 autoloaders defined in the "autoload" config key so that
     *    classes under test can be resolved without Composer.
     *
     * 3. Starts code coverage collection if any --coverage* option was given.
     *    Returns early with code 1 if no coverage engine can collect.
     *
     * 4. Loads and runs the suite: discovers spec/feature files via the Loader,
     *    applies --filter, --stop-on-failure, --order=random/--seed, then delegates
     *    execution to the Runner. Measures wall-clock duration.
     *
     * 5. Renders results through the selected formatter (pretty, dot, tap,
     *    junit, html), then writes any report files requested with --output-*,
     *    resolved from --format or the config file.
     *
     * 6. If --profile was given, prints the N slowest examples with their durations.
     *
     * 7. If coverage was collected, stops collection and renders reports (text,
     *    clover XML, HTML, JSON). In parallel runs, worker partial states are
     *    merged first. Enforces --coverage-min threshold, returning code 2
     *    if coverage is below the minimum.
     *
     * 8. Runs interactive code generation: scans results for missing types, undefined
     *    methods, undefined steps, and fakeable methods. Prompts the user to generate
     *    specs, classes, interfaces, method stubs, and step definitions. In --fake mode,
     *    fills empty method bodies with hardcoded return values from spec expectations.
     *
     * 9. Returns the suite exit code (0 = all passed, 1 = failures/errors).
     *
     * @param Input $input the console input (arguments and options)
     * @param Output $output the console output for writing results
     * @return int exit code: 0 = success, 1 = failure/error or bootstrap missing, 2 = coverage below minimum
     *
     * @throws RandomException
     * @throws DOMException
     */
    protected function execute(Input $input, Output $output): int
    {
        // Resolved once, here: it is what the run targets, and it recovers the
        // positional path a "--parallel features" swallows, so asking twice
        // would answer differently the second time.
        $given = $this->givenPaths($input);
        $files = $this->suitePaths($input, $given);

        $format = $this->resolveFormat($input);
        $formatter = $this->createFormatter($format, $output, $this->nothingFoundLine($input, $given));
        // The agent document IS the console under --format=agent, so every human
        // line the command would otherwise print (the seed, the profile table, the
        // coverage verdict, an error) is routed off the console: what an agent
        // needs is told to the formatter instead and rides inside the document.
        // A parallel worker's console is the wire, so its human lines go to the
        // error stream, which the run that started it reports when it stops.
        // For every other format the two are the same stream.
        $document = $formatter instanceof Agent ? $formatter : null;
        $prose = match (true) {
            $document !== null => new BufferedOutput(),
            $formatter instanceof WireFormatter && $output instanceof ConsoleOutputInterface => $output->getErrorOutput(),
            default => $output,
        };
        $document?->targets($files);
        $document?->rerunsWith($this->childOptions($input));

        $displayErrors = $this->displayErrorsOffStdout($formatter);

        try {
            return $this->perform($input, $prose, $formatter, $files, $given);
        } finally {
            $document?->publish();
            if ($displayErrors !== null) {
                ini_set('display_errors', $displayErrors);
            }
        }
    }

    /**
     * PHP prints a fatal to standard output as well as the error stream, and
     * standard output is the agent document's, or a worker's wire. Errors are
     * displayed on the error stream instead, or not at all when PHP already
     * logs them there, so each is said once: the document names the fatal
     * itself, and a worker's parent reports what the worker said there.
     *
     * @return string|null the setting to restore, or null when it was left alone
     */
    private function displayErrorsOffStdout(Formatter $formatter): ?string
    {
        if (!$formatter instanceof Agent && !$formatter instanceof WireFormatter) {
            return null;
        }

        $loggedToStderr = filter_var(ini_get('log_errors'), FILTER_VALIDATE_BOOLEAN) && ini_get('error_log') === '';

        return (string) ini_set('display_errors', $loggedToStderr ? '0' : 'stderr');
    }

    /**
     * The run itself, writing every human line to the prose channel and results
     * through the formatter.
     *
     * @param Input $input the console input (arguments and options)
     * @param Output $prose where human-facing lines go
     * @param Formatter $formatter the console formatter for the run's results
     * @param string $files the paths this run targets, as the loader takes them
     * @param list<string> $given the paths the caller named outright
     * @return int exit code: 0 = success, 1 = failure/error or bootstrap missing, 2 = coverage below minimum
     *
     * @throws RandomException
     * @throws DOMException
     */
    private function perform(Input $input, Output $prose, Formatter $formatter, string $files, array $given): int
    {
        $asked = RunTargets::of(implode(',', $given));
        $refused = (new OptionValues($input))->problem();

        if ($refused !== null) {
            return $this->stopped($prose, $formatter, $refused);
        }

        $missingBootstrap = $this->loadBootstrap($input);

        if ($missingBootstrap !== null) {
            return $this->stopped($prose, $formatter, $missingBootstrap, 'Point --bootstrap, or the bootstrap in the config, at a file that exists.');
        }
        $this->registerAutoloader();

        $pathsFrom = $input->getOption('paths-from');

        if ($pathsFrom !== null && !is_file($pathsFrom)) {
            return $this->stopped($prose, $formatter, "Paths file not found: $pathsFrom", 'Point --paths-from at a file that exists.');
        }

        if ($pathsFrom !== null && $given === []) {
            return $this->stopped($prose, $formatter, "Paths file lists no path: $pathsFrom", 'List the spec and feature paths to run in it, one per line.');
        }

        $missing = self::missingPath($asked);

        if ($missing !== null) {
            return $this->stopped($prose, $formatter, "Path not found: $missing", 'Check the path, or give none to run the configured suite.');
        }

        $unrunnable = $this->unrunnablePath($asked);

        if ($unrunnable !== null) {
            return $this->stopped($prose, $formatter, "Not a spec or a feature: $unrunnable", 'Name a spec file (*' . $this->config->getSpecSuffix() . '), a feature file or a directory of them.');
        }

        $tags = $input->getOption('tags');

        if (is_string($tags)) {
            try {
                new TagExpression($tags);
            } catch (InvalidArgumentException $e) {
                return $this->stopped($prose, $formatter, $e->getMessage(), 'Write it the Cucumber way, for example "@smoke and not @wip".');
            }
        }

        $unknownFormats = $this->unknownFormats($input);

        if ($unknownFormats !== []) {
            return $this->stopped($prose, $formatter, 'Unknown format: ' . implode(', ', $unknownFormats) . ' (available: pretty, dot, tap, junit, html, agent)');
        }

        // Guard judges what the run covered, so when it is on the run collects
        // coverage whether or not anybody asked for a report.
        //
        // Except in a parallel worker, which is part of a session rather than
        // one of its own: it sees a slice of the specs, so it would judge the
        // whole delta against a fraction of the coverage and cry wolf, and its
        // verdict would land in the middle of the report the parent parses.
        // The parent judges once, having merged what every worker collected.
        $worker = $formatter instanceof WireFormatter;

        // A guard section this cannot read leaves guard off, and off is exactly
        // what a typo must not be able to do quietly: the whole point of the
        // setting is that somebody asked to be stopped. Refused rather than
        // warned about, because unlike a missing baseline it is the same in
        // every checkout and one edit away from fixed.
        $guardProblem = $worker ? null : $this->config->guardConfigProblem();
        if ($guardProblem !== null) {
            return $this->stopped($prose, $formatter, $guardProblem);
        }

        $guard = $worker ? null : Inspection::of($this->config, new RealFilesystem());
        $coverageReporter = $this->startCoverage($input, $guard);

        if ($formatter instanceof Agent) {
            $formatter->runningWith($coverageReporter instanceof CoverageReporter, $guard !== null ? 'on' : 'off');
        }

        if ($coverageReporter instanceof CoverageRefusal && $coverageReporter->restart !== []) {
            if ($formatter instanceof Agent) {
                $formatter->handedOver();
            }

            return $this->runAgainUnder($coverageReporter->restart);
        }

        if ($coverageReporter instanceof CoverageRefusal) {
            if ($guard === null || $this->wantsCoverage($input)) {
                return $this->refused($prose, $formatter, $coverageReporter);
            }

            // Guard judges what the run covered; with nothing to judge with,
            // a run it cannot judge is not a run it can let pass.
            return $this->refused($prose, $formatter, new CoverageRefusal(
                'Guard is on but cannot judge this run: ' . $coverageReporter->reason,
                $coverageReporter->remedy,
                $coverageReporter->options,
            ));
        }

        try {
            $results = $formatter instanceof Agent
                ? $this->withOnlyTheDocumentOnStdout(fn(): SuiteResult => $this->runSuiteStreaming($input, $prose, $formatter, $files, $coverageReporter?->adapter()))
                : $this->runSuiteStreaming($input, $prose, $formatter, $files, $coverageReporter?->adapter());
        } catch (\RuntimeException $e) {
            // A load-time contract violation (e.g. two step definitions
            // sharing a title) is the user's to fix; report it, never a trace.
            return $this->stopped($prose, $formatter, $e->getMessage(), $e instanceof FileLoadException ? $e->remedy() : null);
        }

        // A worker runs a slice of the run: whether the run selected anything
        // is for the run that started it to say.
        $emptied = $worker || $this->ranAnything($results) ? null : $this->narrowedToNothingBy($input, $given, $asked);

        if ($emptied !== null) {
            $status = $this->stopped($prose, $formatter, ...$emptied);

            if ($asked->onlySelects() && ($formatter instanceof Pretty || $formatter instanceof Dot)) {
                $this->showCodeAround($prose, $asked);
            }

            return $status;
        }

        $this->writeReportFiles($input, $prose, $results);
        $this->printProfile($input, $prose, $results);

        $stoppedBy = $this->stopConditions($input)->reachedBy($results);

        if ($stoppedBy !== null) {
            $prose->writeln(sprintf('<fg=yellow>Stopped early by %s: what came after it did not run.</>', $stoppedBy));

            if ($formatter instanceof Agent) {
                $formatter->stoppedBy($stoppedBy);
            }
        }

        $failed = null;

        if ($coverageReporter) {
            $verdict = $this->reportCoverage($input, $prose, $coverageReporter);

            if ($verdict instanceof CoverageRefusal) {
                return $this->refused($prose, $formatter, $verdict);
            }

            if ($verdict !== null) {
                // The gate's verdict belongs in the document as much as in the
                // exit code: an agent that reads one and not the other would
                // otherwise call a failed run green.
                if ($formatter instanceof Agent) {
                    $formatter->covered($verdict);
                }

                $failed = $verdict->exitCode();
            }

            // Judged after the coverage verdict, from the same data: the code
            // as it stands now, against what this session changed.
            if ($guard !== null && $this->violated($guard, $coverageReporter->hits(), $prose, $formatter)) {
                $failed = self::FAILURE;
            }
        }

        if ($failed !== null) {
            return $failed;
        }

        if ($input->getOption('accept-offers')) {
            // Apply every pending generation offer without prompting, then exit.
            // A person reads the generation notes on the console; an agent gets
            // what was applied as data in the summary, so its document stays one
            // clean stream.
            $applied = $this->generateCode(
                $formatter instanceof Agent ? new BufferedOutput() : $prose,
                $results,
                (bool) $input->getOption('fake'),
                Generation::Accepts,
            );

            if ($formatter instanceof Agent) {
                $formatter->applied($applied);
            }

            return array_filter($applied, static fn(array $one): bool => !$one['applied']) === [] ? self::SUCCESS : self::FAILURE;
        }

        // When pair mode spawned this run (it sets an env var naming a report
        // file), record the generation candidates there and let pair mode drive
        // the interactive generation in the REPL. Otherwise generate here as usual.
        $reportPath = GenerationReport::requestedPath();
        if ($reportPath !== null) {
            GenerationReport::write($reportPath, new RunOutcome(
                $this->codeGenerator(Generation::Declines)->scan($results),
                SuiteSummary::fromSuiteResult($results),
            ));
        } elseif (!in_array($this->resolveFormat($input), ['junit', 'html', 'agent'], true)) {
            $this->generateCode($prose, $results, (bool) $input->getOption('fake'), $input->isInteractive() ? Generation::Asks : Generation::Declines);
        }

        if ($formatter instanceof Agent && !$input->getOption('suite-check')) {
            // A reader that was told about an offer can take it later by id,
            // so what was reported has to still be there when they do.
            $this->recordOffers($results);
        }

        $leftOut = $results->leftOutByFocus();

        if ($leftOut > 0) {
            $prose->writeln(sprintf('<fg=yellow>Focused: %d example%s left out by fit() or fdescribe(). Remove the focus to run the whole suite.</>', $leftOut, $leftOut === 1 ? '' : 's'));

            // A run with no terminal is CI, where a focus is one somebody forgot,
            // and a focused run must not pass as the suite there. An agent reads
            // the count in its summary and decides for itself.
            if (!$input->isInteractive() && !$formatter instanceof Agent) {
                return max(1, $results->status());
            }
        }

        return $results->status();
    }

    /**
     * Writes the report files requested with --format/-o pairs, each rendered
     * from the full suite results in addition to the console format, and
     * renders any additional console-bound formats.
     *
     * @param Input $input the console input for the --format and -o options
     * @param Output $output the console output for the confirmation notes
     * @param SuiteResult $results the aggregated suite results
     */
    private function writeReportFiles(Input $input, Output $output, SuiteResult $results): void
    {
        $outputs = $this->resolveOutputs($input);

        foreach ($outputs['files'] as [$format, $file]) {
            $dir = dirname($file);

            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }

            $handle = fopen($file, 'w');

            if ($handle === false) {
                $output->writeln("<fg=red>Could not write report to $file</>");
                continue;
            }

            $this->createFormatter($format, new StreamOutput($handle, StreamOutput::VERBOSITY_NORMAL, false))->format($results);
            fclose($handle);

            $output->writeln("  Report written to $file");
        }

        foreach ($outputs['extraConsole'] as $format) {
            $this->createFormatter($format, $output)->format($results);
        }
    }

    /**
     * The lines around each targeted line, the target in bold, so the line
     * can be corrected by sight: most misses are off by one or two.
     */
    private function showCodeAround(Output $prose, RunTargets $asked): void
    {
        foreach ($asked->each() as $file => ['lines' => $lines]) {
            foreach ($lines as $line) {
                $code = (new SurroundingCode($file, $line))->toArray();

                if ($code !== []) {
                    $prose->writeln('');
                    PrettyViews::surroundingCode($prose, $code, $line, blamed: false);
                }
            }
        }
    }

    /**
     * Why a run the caller narrowed selected nothing, and the way past it:
     * its tags, its filter, its lines or its paths, the first of them that
     * was given. Null for a run nobody narrowed, which may hold nothing yet;
     * a narrowed one that answers with nothing has not answered, and must not
     * pass for green.
     *
     * @param list<string> $given the paths as given on the command line
     * @return array{0: string, 1: string}|null the message and the remedy
     */
    private function narrowedToNothingBy(Input $input, array $given, RunTargets $asked): ?array
    {
        $tags = $input->getOption('tags');

        if (is_string($tags)) {
            return [sprintf('No scenario matches --tags "%s".', $tags), 'Check the tags the scenarios carry: a tag on a feature counts for every scenario in it.'];
        }

        $filter = $input->getOption('filter');

        if (is_string($filter)) {
            return [sprintf('No example or scenario matches --filter "%s".', $filter), '--filter keeps what holds its text as written, in a file path or a path of titles: it is not a pattern.'];
        }

        if ($given === []) {
            return null;
        }

        if ($asked->onlySelects()) {
            return ['No example at ' . implode(', ', $given), 'Point at a line inside an it() or a Scenario, or give the file alone to run all of it.'];
        }

        return [sprintf('No example or scenario in %s.', implode(', ', $given)), 'Name a spec, a feature or a directory holding them, or give none to run the configured suite.'];
    }

    private function ranAnything(Results $results): bool
    {
        foreach ($results->getResults() as $result) {
            if ($result instanceof ExampleResult || $result instanceof ScenarioResult || $this->ranAnything($result)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Runs the suite with standard output reserved for the document: whatever
     * user code prints outside an example's own capture (a describe body, a
     * beforeAll hook) is held back and goes to standard error once the run is
     * over, instead of landing between two events and breaking the stream.
     *
     * @param callable(): SuiteResult $run
     */
    private function withOnlyTheDocumentOnStdout(callable $run): SuiteResult
    {
        $level = ob_get_level();
        ob_start();

        try {
            return $run();
        } finally {
            $leaked = '';
            while (ob_get_level() > $level) {
                $leaked = (string) ob_get_clean() . $leaked;
            }

            if ($leaked !== '') {
                fwrite(STDERR, $leaked);
            }
        }
    }

    /**
     * Reports what stopped the run before it could produce results: red on the
     * console for a human, and inside the document for an agent, so a run that
     * returns nothing never leaves either of them guessing why.
     *
     * @param Output $prose the channel for the run's human-facing lines
     * @param Formatter $formatter the console formatter for the run's results
     * @param string $message what went wrong
     * @param string|null $remedy how to get past it, when that is known
     * @return int the exit code the caller returns
     */
    private function stopped(Output $prose, Formatter $formatter, string $message, ?string $remedy = null): int
    {
        $prose->writeln(sprintf('<fg=red>%s</>', $message));

        if ($remedy !== null) {
            $prose->writeln(sprintf('<fg=yellow>%s</>', $remedy));
        }

        if ($formatter instanceof Agent) {
            $formatter->stopped($message, remedy: $remedy);
        }

        return 1;
    }

    /**
     * Stops a run that wanted coverage and cannot collect it, with the other
     * ways past the refusal for a reader.
     */
    private function refused(Output $prose, Formatter $formatter, CoverageRefusal $refusal): int
    {
        $status = $this->stopped($prose, $formatter, $refusal->reason, $refusal->remedy);

        foreach ($refusal->options as $option) {
            $prose->writeln(sprintf('<fg=yellow>%s</>', $option));
        }

        return $status;
    }

    /**
     * Whether guard found logic this session wrote that no example reaches,
     * telling the reader and the agent document when it did.
     *
     * @param Inspection $guard what judging means for this project
     * @param array<string, array<int, int>> $hits the lines this run exercised, by absolute path
     * @param Output $prose the channel for the run's human-facing lines
     * @param Formatter $formatter the console formatter for the run's results
     */
    private function violated(Inspection $guard, array $hits, Output $prose, Formatter $formatter): bool
    {
        $verdict = $guard->judge(Coverage::fromHits($hits, (string) getcwd()));

        // Said out loud, and never fatal here: what stops guard judging is
        // usually the checkout rather than the change (a clone with no
        // baseline of its own, a collection that failed), and refusing a
        // developer's run over that would teach them to turn guard off. CI
        // asks the same question with "guard --check", which does refuse.
        if (!$verdict->judged()) {
            $prose->writeln('<fg=yellow>' . $verdict->reason() . '</>');

            if ($formatter instanceof Agent) {
                $formatter->guarded($verdict);
            }

            return false;
        }

        if ($verdict->held()) {
            return false;
        }

        (new GuardReport(new RealFilesystem()))->render($verdict, $prose);

        if ($formatter instanceof Agent) {
            $formatter->guarded($verdict);
        }

        return true;
    }

    /**
     * Resolves and requires the bootstrap file from --bootstrap, config, or vendor/autoload.php.
     *
     * @param Input $input the console input to read --bootstrap from
     * @return string|null null once loaded (or when none is needed), or why it could not be
     */
    private function loadBootstrap(Input $input): ?string
    {
        $bootstrap = $input->getOption('bootstrap') ?? $this->config->getBootstrap();
        if ($bootstrap === null && file_exists('vendor/autoload.php')) {
            $bootstrap = 'vendor/autoload.php';
        }
        if ($bootstrap === null) {
            return null;
        }
        if (!file_exists($bootstrap)) {
            return "Bootstrap file not found: $bootstrap";
        }
        require $bootstrap;

        return null;
    }

    /**
     * The options a phpspec started from this run (a worker, a rerun) needs
     * to run against the same project: the config it was named, and the
     * bootstrap it was given.
     *
     * @return list<string>
     */
    private function childOptions(Input $input): array
    {
        $bootstrap = $input->getOption('bootstrap');

        return [...$this->config->childOptions(), ...(is_string($bootstrap) ? ['--bootstrap=' . $bootstrap] : [])];
    }

    private function registerAutoloader(): void
    {
        $this->config->registerAutoloaders();
    }

    /**
     * Starts code coverage collection if any --coverage* option was given, or
     * guard is on to judge the run by it.
     *
     * @param Input $input the console input to check coverage options
     * @return CoverageReporter|CoverageRefusal|null the reporter once started, null when no
     *                                               coverage was asked for, or why it could not start
     */
    private function startCoverage(Input $input, ?Inspection $guard): CoverageReporter|CoverageRefusal|null
    {
        if (!$this->wantsCoverage($input) && $guard === null) {
            return null;
        }

        // Only the JSON report names the example that ran each line: a run
        // asked for one credits each, and so do the workers it starts.
        $perExample = $input->getOption('coverage-json') !== null || $input->getOption('coverage-per-example');

        $reporter = new CoverageReporter($this->engines, Exclusions::of($this->config, new RealFilesystem(), (string) getcwd()));

        return $reporter->start($this->tracedDirectories($input, $guard), perExample: $perExample, branches: $this->wantsBranches($input)) ?? $reporter;
    }

    /**
     * The directories a coverage run reports on: the source the reports
     * cover, and what guard judges.
     *
     * @return list<string>
     */
    private function tracedDirectories(Input $input, ?Inspection $guard): array
    {
        $guarded = $guard === null ? [] : ($this->config->getGuardConfig()['paths'] ?? []);

        return array_values(array_unique([...$this->coverageSources($input), ...$guarded]));
    }

    /**
     * What this run targets, as the loader will be given it: the paths named on
     * the command line (and any read from --paths-from), else the suite the
     * flags ask for, else everything the config declares. Resolved before the
     * suite is loaded, so a run that dies while loading can still say what it
     * was trying to run.
     *
     * @param Input $input the console input for the suite flags
     * @param list<string> $given the paths the caller named outright
     * @return string the comma-separated paths
     */
    private function suitePaths(Input $input, array $given): string
    {
        if ($given !== []) {
            return implode(',', $given);
        }

        // Tags select scenarios, and a spec has none to be selected by.
        if ($input->getOption('story') || ($input->getOption('tags') !== null && !$input->getOption('all'))) {
            return $this->config->getFeaturesPath();
        }

        if ($input->getOption('all')) {
            $suitePaths = $this->config->getAllLoadPaths();

            foreach (explode(',', $suitePaths) as $suitePath) {
                if ($this->loader->runsAsFeatures(trim($suitePath))) {
                    return $suitePaths;
                }
            }

            return $suitePaths . ',' . $this->config->getFeaturesPath();
        }

        return $this->config->getAllLoadPaths();
    }

    /**
     * The paths the caller named outright: the arguments, the one a
     * "--parallel features" swallows, and the lines of a --paths-from file.
     *
     * @param Input $input the console input for the file arguments
     * @return list<string>
     */
    private function givenPaths(Input $input): array
    {
        $paths = $input->getArgument('files');

        // VALUE_OPTIONAL may swallow the positional arg: --parallel features → parallel="features"
        $parallel = $input->getOption('parallel');
        if ($parallel !== false && is_string($parallel) && !ctype_digit($parallel)) {
            $paths[] = $parallel;
            $input->setOption('parallel', null);
        }

        $pathsFrom = $input->getOption('paths-from');

        if ($pathsFrom !== null && is_file($pathsFrom)) {
            $listed = file($pathsFrom, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $paths = array_merge($paths, $listed ?: []);
        }

        return array_values(array_filter(array_map('trim', $paths), static fn(string $path): bool => $path !== ''));
    }

    /**
     * The first named path that is not there, or null. Only paths given
     * outright are checked: a configured default may be absent in a project
     * with nothing to run yet, which is not a mistake.
     *
     */
    private static function missingPath(RunTargets $asked): ?string
    {
        foreach ($asked->files() as $target => $file) {
            if (!file_exists($file)) {
                return $target;
            }
        }

        return null;
    }

    /**
     * What the run stops on: the options given, and the config's stop_on
     * settings unless this is refactor's suite check.
     */
    private function stopConditions(Input $input): StopConditions
    {
        $problems = (bool) $input->getOption('stop-on-problems');
        $configStop = $input->getOption('suite-check') ? new StopConditions() : $this->config->getStopConditions();
        $stopOnFailure = $input->getOption('stop-on-failure') || $configStop->onFailure;

        return new StopConditions(
            onFailure: $stopOnFailure || $problems,
            onError: $stopOnFailure || $input->getOption('stop-on-error') || $configStop->onError || $problems,
            onWarning: $input->getOption('stop-on-warning') || $configStop->onWarning || $problems,
            onDeprecation: $input->getOption('stop-on-deprecation') || $configStop->onDeprecation || $problems,
            onNotice: $input->getOption('stop-on-notice') || $configStop->onNotice || $problems,
            onPending: $input->getOption('stop-on-pending') || $configStop->onPending || $problems,
            onSkipped: $input->getOption('stop-on-skipped') || $configStop->onSkipped || $problems,
        );
    }

    /**
     * The first path given that is a file run cannot take: neither a spec
     * nor a feature.
     */
    private function unrunnablePath(RunTargets $asked): ?string
    {
        foreach ($asked->files() as $target => $file) {
            if (is_file($file) && !str_ends_with($file, $this->config->getSpecSuffix()) && !str_ends_with($file, '.feature')) {
                return $target;
            }
        }

        return null;
    }

    /**
     * Checks whether any coverage option was given.
     *
     * @param Input $input the console input to check coverage options
     * @return bool true if any coverage report or the partial dump was requested
     */
    private function wantsCoverage(Input $input): bool
    {
        return $input->getOption('coverage')
            || $this->wantsBranches($input)
            || $input->getOption('coverage-clover')
            || $input->getOption('coverage-html')
            || $input->getOption('coverage-json')
            || $input->getOption('coverage-partial')
            || $input->getOption('coverage-min') !== null;
    }

    /**
     * Whether the run reports on branches, or is judged by them.
     */
    private function wantsBranches(Input $input): bool
    {
        return $input->getOption('coverage-branches') || $input->getOption('coverage-min-branches') !== null;
    }

    /**
     * Loads spec/feature files, streams results through the formatter as they complete,
     * and returns the aggregated suite results.
     *
     * @param Input $input the console input for files, filter, order, and format options
     * @param Output $prose the channel for the run's human-facing lines
     * @param Formatter $formatter the console formatter the results stream through
     * @param string $files the paths this run targets, as the loader takes them
     * @return SuiteResult the aggregated suite results
     *
     * @throws RandomException
     * @throws \RuntimeException when the loader rejects a duplicate step title
     */
    /**
     * The folders the spec code is kept in: the configured spec, features and
     * steps paths, every suite's paths, and the paths this run was given, a
     * file standing for its folder.
     *
     * @param string $files the paths this run targets, as the loader takes them
     * @return list<string>
     */
    private function specCodeRoots(string $files): array
    {
        $roots = [$this->config->getSpecPath(), $this->config->getFeaturesPath(), $this->config->getStepsPath()];

        foreach ($this->config->getSuites() as $suite) {
            foreach ($suite['paths'] ?? [] as $path) {
                $roots[] = $path;
            }
        }

        foreach (RunTargets::of($files)->files() as $path) {
            $roots[] = is_file($path) ? dirname($path) : $path;
        }

        return array_values(array_filter($roots, static fn(mixed $root): bool => is_string($root) && $root !== ''));
    }

    private function runSuiteStreaming(Input $input, Output $prose, Formatter $formatter, string $files, ?CoverageAdapter $collectingWith = null): SuiteResult
    {
        $filter = $input->getOption('filter');

        if ($filter !== null) {
            FilterRegistry::activate(new TitleFilter($filter));
        }

        ArrangingCode::under(...$this->specCodeRoots($files));

        $tags = $input->getOption('tags');
        $parallel = $input->getOption('parallel');
        $queue = $formatter instanceof WireFormatter && $input->getOption('queue') ? new WorkQueue($this->standardInput($input), $formatter) : null;
        // A parallel run's workers load their own files; this one only finds
        // them. A queued worker loads each file as it is handed over.
        $suite = $parallel === false && $queue === null ? $this->loader->load($files, $filter, is_string($tags) ? $tags : null) : null;

        $stop = $this->stopConditions($input);

        $seed = null;
        if ((new OptionValues($input))->shuffles()) {
            $seed = $input->getOption('seed') !== null ? (int) $input->getOption('seed') : random_int(0, 999999);
            $prose->writeln("<fg=yellow>Randomised with seed $seed</>");

            if ($formatter instanceof Agent) {
                $formatter->randomisedWith($seed);
            }
        }

        $formatter->begin();
        $listeners = $this->listenersFor($formatter);
        $listeners?->began();

        // Whatever stops the run, a listener told it began is told it ended.
        try {
            $start = hrtime(true);
            $accumulated = [];

            if ($queue !== null) {
                $parallelRunner = null;
                $stream = $this->queued($queue, $filter, is_string($tags) ? $tags : null, $stop);
            } elseif ($suite === null) {
                $workers = $parallel !== null ? (int) $parallel : null;
                // Each file goes to one worker with everything its targets select
                // in it, so a block two selectors name runs once, as it does here.
                // The parent only finds the files: each worker loads its own,
                // and selects by the filter and tags it is handed.
                $targets = RunTargets::of($files);
                $paths = [];
                foreach ($this->loader->files($files) as $path) {
                    $paths[$path] = $targets->targetsFor($path);
                }

                // Whether coverage is being collected, not whether the caller
                // asked for a report: guard asks for coverage of its own, and a
                // worker that was never told to dump it leaves the parent with
                // nothing to judge.
                $this->coverageDirectory = $collectingWith !== null ? TemporaryDirectory::create('phpspec_coverage_') : null;
                $coveragePartialDir = $this->coverageDirectory?->path;

                $parallelRunner = new ParallelRunner(
                    $paths,
                    $workers,
                    $stop,
                    coveragePartialDir: $coveragePartialDir,
                    childOptions: $this->childOptions($input),
                    filter: is_string($filter) ? $filter : null,
                    tags: is_string($tags) ? $tags : null,
                    phpOptions: $this->engines->switches($collectingWith),
                    seed: $seed,
                    perExample: $input->getOption('coverage-json') !== null,
                );
                $stream = $parallelRunner->stream();
            } else {
                $parallelRunner = null;
                $stream = $this->runner->stream($suite, $stop, $seed);
            }

            $lineTargeted = RunTargets::of($files)->selectsWithin();

            try {
                foreach ($stream as $result) {
                    if (($filter !== null || $lineTargeted) && self::countLeaves($result) === 0) {
                        continue;
                    }

                    $formatter->printResult($result);
                    $listeners?->heard($result);
                    $accumulated[] = $result;
                }
            } finally {
                FilterRegistry::reset();
                LineTargetRegistry::reset();
            }

            if ($parallelRunner !== null) {
                $this->coveragePartials = $parallelRunner->getCoveragePartials();
                $this->coverageLost = $parallelRunner->lostCoverage();
            }

            $results = new SuiteResult($accumulated);
            $results->setDuration((hrtime(true) - $start) / 1e9);
            $formatter->end($results);

            return $results;
        } finally {
            $listeners?->ended();
        }
    }

    /**
     * What a queued worker runs: each file it is handed, loaded and run as it
     * arrives, until none is left. A file that met a stop is reported like any
     * other: the run that started the worker is the one that ends it.
     *
     * @return \Generator<Results>
     */
    private function queued(WorkQueue $queue, ?string $filter, ?string $tags, StopConditions $stop): \Generator
    {
        foreach ($queue as $targets) {
            ArrangingCode::under(...$this->specCodeRoots($targets));

            yield from $this->runner->stream($this->loader->load($targets, $filter, $tags), $stop);
        }
    }

    /**
     * @return resource
     */
    private function standardInput(Input $input)
    {
        return ($input instanceof StreamableInputInterface ? $input->getStream() : null) ?? STDIN;
    }

    /**
     * The listener extensions to tell what the run sees, none in a parallel
     * worker: its results reach the run that started it, which tells them.
     */
    private function listenersFor(Formatter $formatter): ?ListenerBridge
    {
        $listeners = $this->extensionLoader?->getListeners() ?? [];

        if ($listeners === [] || $formatter instanceof WireFormatter) {
            return null;
        }

        return new ListenerBridge($listeners, new Outcomes(ProjectRoot::here()));
    }

    /**
     * Counts example and step results in a result tree, so spec files whose
     * examples were all pruned by the title filter can be skipped entirely.
     *
     * @param Results $results the result tree to count
     * @return int the number of example/step leaves
     */
    private static function countLeaves(Results $results): int
    {
        $count = 0;

        foreach ($results->getResults() as $result) {
            if ($result instanceof ExampleResult || $result instanceof StepResult) {
                $count++;
            } elseif ($result instanceof Results) {
                $count += self::countLeaves($result);
            }
        }

        return $count;
    }

    /**
     * Creates the output formatter based on --format option or config.
     *
     * @param Input $input the console input for the --format option
     * @return string
     */
    /**
     * Resolves the --format/-o pairs into the console format and the report
     * files to write. Outs pair with formats by position, Behat style; "std"
     * (the default when a format has no -o) means the console. The first
     * console-bound format streams live; additional ones render at the end.
     *
     * @param Input $input the console input for the --format and -o options
     * @return array{console: string, files: array<int, array{string, string}>, extraConsole: array<int, string>}
     */
    private function resolveOutputs(Input $input): array
    {
        $formats = (array) $input->getOption('format');
        $outs = (array) $input->getOption('out');

        if ($formats === []) {
            $formats = [$this->config->getFormat()];
        }

        $console = null;
        $files = [];
        $extraConsole = [];

        foreach (array_values($formats) as $i => $format) {
            $file = $outs[$i] ?? 'std';

            if ($file !== 'std') {
                $files[] = [$format, $file];
            } elseif ($console === null) {
                $console = $format;
            } else {
                $extraConsole[] = $format;
            }
        }

        return [
            'console' => $console ?? 'pretty',
            'files' => $files,
            'extraConsole' => $extraConsole,
        ];
    }

    /**
     * Returns the requested formats that neither the built-in set nor a
     * loaded extension can provide.
     *
     * @param Input $input the console input for the --format option
     * @return array<int, string> the unknown format names
     */
    private function unknownFormats(Input $input): array
    {
        $known = ['pretty', 'dot', 'tap', 'junit', 'html', 'agent', 'wire'];

        return array_values(array_filter(
            (array) $input->getOption('format'),
            fn(string $format) => !in_array($format, $known, true)
                && !($this->extensionLoader?->hasFormatter($format) ?? false),
        ));
    }

    private function resolveFormat(Input $input): string
    {
        return $this->resolveOutputs($input)['console'];
    }

    /**
     * What a run that found nothing to run ends with: which suite it looked
     * for, and where the other one is when it exists. Nothing for a run the
     * caller narrowed, which stops saying what selected nothing.
     *
     * @param list<string> $given the paths the caller named outright
     */
    private function nothingFoundLine(Input $input, array $given): ?string
    {
        if ($given !== [] || $input->getOption('tags') !== null || $input->getOption('filter') !== null || $input->getOption('paths-from') !== null) {
            return null;
        }

        $featuresPath = rtrim($this->config->getFeaturesPath(), '/') . '/';

        if ($input->getOption('story')) {
            return sprintf('No features found under %s.', $featuresPath);
        }

        if ($input->getOption('all')) {
            return 'No specs or features found.';
        }

        if ($this->loader->holdsFeatures()) {
            return sprintf('No specs found. The features under %s run with --story, or with --all alongside the specs.', $featuresPath);
        }

        return 'No specs found.';
    }

    public function internalOptions(): array
    {
        return ['coverage-partial', 'suite-check', 'queue', 'coverage-per-example'];
    }

    private function createFormatter(string $format, Output $output, ?string $nothingFound = 'No specs found.'): Formatter
    {
        if ($this->extensionLoader !== null && $this->extensionLoader->hasFormatter($format)) {
            return new FormatterBridge($this->extensionLoader->getFormatter($format), $output, new Outcomes(ProjectRoot::here()));
        }

        return match ($format) {
            'dot' => new Dot($output, $nothingFound),
            'tap' => new Tap($output, new Outcomes(ProjectRoot::here())),
            'junit' => new Junit($output, new Outcomes(ProjectRoot::here())),
            'html' => new Html($output),
            'wire' => new WireFormatter($output),
            'agent' => new Agent(
                $output,
                fn(SuiteResult $results) => $this->candidates($results)->toArray(),
                new ShutdownProcessEnd(),
            ),
            default => new Pretty($output, $nothingFound),
        };
    }

    /**
     * Prints the N slowest examples when --profile is given (defaults to 10).
     *
     * @param Input $input the console input for the --profile option
     * @param Output $output the console output for writing the profile table
     * @param SuiteResult $results the suite results to extract slowest examples from
     */
    private function printProfile(Input $input, Output $output, SuiteResult $results): void
    {
        $profile = $input->getOption('profile');
        if ($profile === false) {
            return;
        }
        $count = $profile !== null ? (int) $profile : 10;
        $slowest = $results->getSlowestExamples($count);
        if (empty($slowest)) {
            return;
        }
        $output->writeln('');
        $output->writeln("Top $count slowest examples and scenarios:");
        foreach ($slowest as $timing) {
            $output->writeln(sprintf('  <fg=yellow>%.4fs</> %s', $timing->duration, $timing->path));
        }
    }

    /**
     * Stops coverage collection and renders reports. Returns an exit code if --coverage-min fails.
     *
     * @param Input $input the console input for coverage report options
     * @param Output $output the console output for report rendering
     * @param CoverageReporter $reporter the active coverage reporter
     * @return CoverageVerdict|CoverageRefusal|null what the run covered, why it cannot say, or null when nothing was collected
     * @throws DOMException
     */
    private function reportCoverage(Input $input, Output $output, CoverageReporter $reporter): CoverageVerdict|CoverageRefusal|null
    {
        if ($this->coveragePartials !== []) {
            $reporter->mergePartials($this->coveragePartials, $this->coverageLost);
            $this->coveragePartials = [];
            $this->coverageLost = [];
        }

        $this->coverageDirectory?->remove();
        $this->coverageDirectory = null;

        return $reporter->report($output, new CoverageOptions(
            sources: $this->coverageSources($input),
            showText: $input->getOption('coverage') || $input->getOption('coverage-branches'),
            cloverPath: $input->getOption('coverage-clover'),
            htmlPath: $input->getOption('coverage-html'),
            jsonPath: $input->getOption('coverage-json'),
            coverageMin: $input->getOption('coverage-min'),
            partialPath: $input->getOption('coverage-partial'),
            branches: $this->wantsBranches($input),
            coverageMinBranches: $input->getOption('coverage-min-branches'),
        ));
    }

    /**
     * Runs this run again in a php set up as this one and started with the
     * arguments, its input and output this one's, and answers with its exit
     * code. The run started is told so, and never starts another.
     *
     * @param list<string> $arguments php options, then the command
     */
    private function runAgainUnder(array $arguments): int
    {
        $process = proc_open(
            [PHP_BINARY, ...(new ChildPhp())->options(), ...$arguments],
            [0 => STDIN, 1 => STDOUT, 2 => STDERR],
            $pipes,
            null,
            [...getenv(), CoverageEngines::RESTARTED => '1'],
        );

        return is_resource($process) ? proc_close($process) : self::FAILURE;
    }

    /**
     * The directories coverage reports on: the one --coverage-src names, else
     * every directory the project's classes are in.
     *
     * @return list<string>
     */
    private function coverageSources(Input $input): array
    {
        $named = $input->getOption('coverage-src');

        return is_string($named) ? [$named] : $this->config->sourceRoots();
    }

    /**
     * Delegates to CodeGenerator to interactively generate missing classes, interfaces,
     * methods, step definitions, and --fake return bodies based on suite results.
     *
     * @param Output $output the console output for prompts and confirmation messages
     * @param SuiteResult $results the suite results to scan for generation candidates
     * @param bool $fake whether --fake mode is enabled
     * @param Generation $generation how an offer is answered when nobody is asked
     * @return list<array{id: string, action: string, target: string, file: string, applied: bool, reason?: string}> what was written
     */
    private function generateCode(Output $output, SuiteResult $results, bool $fake, Generation $generation = Generation::Asks): array
    {
        return $this->codeGenerator($generation)->generate($output, $results, $fake);
    }

    /**
     * Builds a CodeGenerator configured from the project paths.
     *
     * @param Generation $generation how an offer is answered when nobody is asked
     * @return CodeGenerator
     */
    /**
     * Puts this run's generation offers on the table under the same ids the
     * document reports, so `phpspec accept <id>` generates exactly the one that
     * was read. Both sides derive the id from the offer itself, so neither has
     * to tell the other what it chose.
     */
    private function recordOffers(SuiteResult $results): void
    {
        $candidates = $this->candidates($results);
        $offers = [];

        foreach (Offers::fromCandidates($candidates->toArray()) as $offer) {
            $offers[] = Offer::generate(
                $offer['action'],
                $offer['target'],
                $this->candidates($results)->only($offer['action'], $offer['target'])->toArray(),
            );
        }

        if ($offers !== []) {
            $this->offers->record(...$offers);
        }
    }

    /**
     * What this run could generate, scanned once: the document reports it and
     * the offer book records it, and walking every result twice to say the same
     * thing would be work for nothing.
     */
    private function candidates(SuiteResult $results): GenerationCandidates
    {
        return $this->candidates ??= $this->codeGenerator(Generation::Declines)->scan($results);
    }

    private function codeGenerator(Generation $generation): CodeGenerator
    {
        return new CodeGenerator(
            $this->config->getSourceLayout(),
            $this->config->specDir(),
            $generation,
            $this->config->getSpecSuffix(),
            steps: new StepsHome($this->config),
            composer: $this->config->composerJson(),
        );
    }
}
