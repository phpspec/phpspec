<?php

use Composer\InstalledVersions;
use PhpSpec\StoryBDD\StepsFile;

/**
 * Assertion steps — all Then steps that verify command output,
 * exit codes, and generated files.
 */

// -- Pass / fail assertions --------------------------------------------

then('all examples should pass', function () {
    if ($this->exitCode !== 0) {
        throw new \RuntimeException(
            "Expected exit code 0, got {$this->exitCode}.\nOutput:\n{$this->output}",
        );
    }
});

then('all steps should pass', function () {
    if ($this->exitCode !== 0) {
        throw new \RuntimeException(
            "Expected exit code 0, got {$this->exitCode}.\nOutput:\n{$this->output}",
        );
    }
});

then('{int} example should fail', function (int $count) {
    expect($this->output)->toMatch("/{$count} fail/i");
});

// -- Exit code ---------------------------------------------------------

then('the exit code should be {int}', function (int $code) {
    if ($this->exitCode !== $code) {
        throw new \RuntimeException(
            "Expected exit code {$code}, got {$this->exitCode}.\nOutput:\n{$this->output}",
        );
    }
});

then('the exit code should not be {int}', function (int $code) {
    if ($this->exitCode === $code) {
        throw new \RuntimeException(
            "Expected exit code NOT to be {$code}, got {$this->exitCode}.\nOutput:\n{$this->output}",
        );
    }
});

// -- Output content ----------------------------------------------------

then('the output should contain {string}', function (string $text) {
    if (!str_contains($this->output, $text)) {
        throw new \RuntimeException(
            "Expected output to contain \"{$text}\".\nOutput:\n{$this->output}",
        );
    }
});

then('the output should name the phpspec version Composer installed', function () {
    $version = 'phpspec ' . InstalledVersions::getPrettyVersion('phpspec/phpspec');

    if (!str_contains($this->output, $version)) {
        throw new \RuntimeException("Expected output to contain \"{$version}\".\nOutput:\n{$this->output}");
    }
});

then('the output should contain:', function (string $text) {
    if (!str_contains(str_replace("\r\n", "\n", $this->output), $text)) {
        throw new \RuntimeException(
            "Expected output to contain:\n{$text}\nOutput:\n{$this->output}",
        );
    }
});

then('the output should not contain {string}', function (string $text) {
    if (str_contains($this->output, $text)) {
        throw new \RuntimeException(
            "Expected output NOT to contain \"{$text}\".\nOutput:\n{$this->output}",
        );
    }
});

then('the output should contain {string} exactly {int} times', function (string $text, int $times) {
    $found = substr_count($this->output, $text);
    if ($found !== $times) {
        throw new \RuntimeException(
            "Expected output to contain \"{$text}\" exactly {$times} time(s), found {$found}.\nOutput:\n{$this->output}",
        );
    }
});

// What phpspec or PHP said on the error stream alone, the run's standard
// output left out.
then('the error stream should contain {string} exactly {int} times', function (string $text, int $times) {
    expect(substr_count(substr($this->output, strlen($this->stdout ?? '')), $text))->toBe($times);
});

then('the file {string} should not contain {string}', function (string $path, string $text) {
    $content = (string) file_get_contents($this->projectDir . '/' . $path);
    if (str_contains($content, $text)) {
        throw new \RuntimeException(
            "Expected \"{$path}\" NOT to contain \"{$text}\".\nContent:\n{$content}",
        );
    }
});

then('the file {string} should contain {string} exactly {int} times', function (string $path, string $text, int $times) {
    $content = (string) file_get_contents($this->projectDir . '/' . $path);
    $found = substr_count($content, $text);
    if ($found !== $times) {
        throw new \RuntimeException(
            "Expected \"{$path}\" to contain \"{$text}\" exactly {$times} time(s), found {$found}.\nContent:\n{$content}",
        );
    }
});

// PhpSpec answers an agent in JSON Lines: one self-contained event per line, as
// it happens. Decoding line by line is the whole of what a consumer does, so the
// harness reads the output exactly the way the contract asks it to be read.
$events = static function (string $output): array {
    $events = [];

    foreach (explode("\n", trim($output)) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }

        try {
            $events[] = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException(
                "Expected every line of the output to be a JSON event ({$e->getMessage()}).\nLine:\n{$line}",
            );
        }
    }

    return $events;
};

// The entries a run reports: one per example or scenario that needs attention.
$entries = static function (array $events): array {
    return array_values(array_filter($events, fn(array $event) => ($event['event'] ?? null) === 'example'));
};

then('the output should be valid JSON', function () use ($events) {
    $events($this->stdout ?? $this->output);
});

then('the output should have {int} events', function (int $count) use ($events) {
    expect($events($this->stdout ?? $this->output))->toHaveLength($count);
});

// The stream's shape: an agent knows where the run starts and that the summary
// is the last word, whatever happened in between.
then('the receipt should report the offer as not applied because {string}', function (string $reason) {
    $receipt = json_decode(trim($this->output), true, flags: JSON_THROW_ON_ERROR);
    $accepted = $receipt['accepted'][0] ?? [];

    if (($accepted['applied'] ?? null) !== false || !str_contains((string) ($accepted['reason'] ?? ''), $reason)) {
        throw new RuntimeException("Expected the receipt to report the offer as not applied because \"{$reason}\".\nOutput:\n{$this->output}");
    }
});

// The value as JSON when it reads as JSON (false, 3, null), else as the string it is.
then('the header should state {string} as {string}', function (string $key, string $value) use ($events) {
    $header = $events($this->stdout ?? $this->output)[0] ?? [];

    try {
        $expected = json_decode($value, flags: JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
        $expected = $value;
    }

    expect(array_key_exists($key, $header))->toBeTrue()
        ->and($header[$key])->toBe($expected);
});

then('the header should state {string}', function (string $key) use ($events) {
    $header = $events($this->stdout ?? $this->output)[0] ?? [];

    expect(isset($header[$key]) && $header[$key] !== '')->toBeTrue();
});

then('the first event should be {string}', function (string $name) use ($events) {
    $stream = $events($this->stdout ?? $this->output);

    expect($stream[0]['event'] ?? null)->toBe($name);
});

then('the last event should be {string}', function (string $name) use ($events) {
    $stream = $events($this->stdout ?? $this->output);

    expect(end($stream)['event'] ?? null)->toBe($name);
});

// How many things the run says are worth acting on: one per example or scenario,
// never one per step of the same broken scenario.
then('the report should have {int} entries', function (int $count) use ($events, $entries) {
    expect($entries($events($this->stdout ?? $this->output)))->toHaveLength($count);
});

then('the report should have {int} entry', function (int $count) use ($events, $entries) {
    expect($entries($events($this->stdout ?? $this->output)))->toHaveLength($count);
});

// One field answers "what went wrong", whatever the entry's state: a consumer
// should not have to know that an error hides its text somewhere else.
then('every reported entry should carry a message', function () use ($events, $entries) {
    $reported = $entries($events($this->stdout ?? $this->output));

    expect($reported)->not()->toBe([]);

    foreach ($reported as $entry) {
        expect($entry)->toHaveKey('message');
    }
});

// A step's failure is data, not a sentence to parse back: the values that did
// not match ride on the step that did not pass.
then('the failing step should report expected {int} and actual {int}', function (int $expected, int $actual) use ($events, $entries) {
    $entry = $entries($events($this->stdout ?? $this->output))[0] ?? [];
    $failing = array_values(array_filter($entry['steps'] ?? [], fn(array $step) => $step['state'] === 'failing'));

    expect($failing)->not()->toBe([])
        ->and($failing[0]['expectation']['expected'])->toBe($expected)
        ->and($failing[0]['expectation']['actual'])->toBe($actual);
});

// Both sides of a failure, plainly named and compared as the JSON a reader
// decodes, so "true" and "[]" mean what they say.
then('the reported entry should expect {string} and have got {string}', function (string $expected, string $actual) use ($events, $entries) {
    $expectation = $entries($events($this->stdout ?? $this->output))[0]['expectation'] ?? [];

    expect(json_encode($expectation['expected'] ?? null))->toBe($expected)
        ->and(json_encode($expectation['actual'] ?? null))->toBe($actual);
});

// Context only the test could reach, handed over under a name and read while
// the run still stood where it was attached.
then('the reported entry should have attached {string} containing {string}', function (string $name, string $text) use ($events, $entries) {
    $attached = $entries($events($this->stdout ?? $this->output))[0]['attachments'][$name] ?? null;

    expect(is_array($attached) ? ($attached['value'] ?? $attached['error'] ?? '') : (string) $attached)->toContain($text);
});

then('the reported entry {string} should have attached {string} containing {string}', function (string $example, string $name, string $text) use ($events, $entries) {
    $named = array_values(array_filter($entries($events($this->stdout ?? $this->output)), fn(array $entry) => ($entry['example'] ?? null) === $example));
    $attached = $named[0]['attachments'][$name] ?? null;

    expect($named)->toHaveLength(1)
        ->and(is_array($attached) ? ($attached['value'] ?? $attached['error'] ?? '') : (string) $attached)->toContain($text);
});

then('the reported entry {string} should have attached nothing', function (string $example) use ($events, $entries) {
    $named = array_values(array_filter($entries($events($this->stdout ?? $this->output)), fn(array $entry) => ($entry['example'] ?? null) === $example));

    expect($named)->toHaveLength(1)
        ->and($named[0]['attachments'] ?? [])->toBe([]);
});

// What the subject printed is a diagnosis about the entry it printed under, and
// it reaches the reader as data instead of landing in the middle of the report.
then('the reported entry should have printed {string}', function (string $text) use ($events, $entries) {
    $entry = $entries($events($this->stdout ?? $this->output))[0] ?? [];
    $printed = $entry['output'] ?? null;

    expect(is_array($printed) ? ($printed['value'] ?? '') : (string) $printed)->toContain($text);
});

// The closing totals, compared as the JSON a reader decodes.
then('the summary should state {string} as {string}', function (string $key, string $value) use ($events) {
    $stream = $events($this->stdout ?? $this->output);
    $summary = end($stream) ?: [];

    expect($summary['event'] ?? null)->toBe('summary')
        ->and(array_key_exists($key, $summary))->toBeTrue()
        ->and(json_encode($summary[$key]))->toBe($value);
});

then('the reported entry\'s first step should be {string} at {string}', function (string $state, string $at) use ($events, $entries) {
    $step = $entries($events($this->stdout ?? $this->output))[0]['steps'][0] ?? [];

    expect([$step['state'] ?? null, $step['at'] ?? null])->toBe([$state, $at]);
});

then('the reported entry should be {string} at {string}', function (string $state, string $spec) use ($events, $entries) {
    $entry = $entries($events($this->stdout ?? $this->output))[0] ?? [];

    expect($entry['state'] ?? null)->toBe($state)
        ->and($entry['spec'] ?? null)->toBe($spec);
});

// A PHP note rides in the list named after its kind, saying what PHP said and
// where it was raised.
then('the reported entry should carry the {word} {string} raised at {string}', function (string $kind, string $message, string $at) use ($events, $entries) {
    $entry = $entries($events($this->stdout ?? $this->output))[0] ?? [];

    expect($entry[$kind . 's'] ?? [])->toContain(['message' => $message, 'at' => $at]);
});

then('the step {string} should carry the {word} {string} raised at {string}', function (string $title, string $kind, string $message, string $at) use ($events, $entries) {
    $entry = $entries($events($this->stdout ?? $this->output))[0] ?? [];
    $steps = array_values(array_filter($entry['steps'] ?? [], fn(array $step) => $step['title'] === $title));

    expect($steps)->toHaveLength(1)
        ->and($steps[0][$kind . 's'] ?? [])->toContain(['message' => $message, 'at' => $at]);
});

$entryNamed = static function (array $entries, string $name): array {
    $named = array_values(array_filter($entries, fn(array $entry) => ($entry['example'] ?? null) === $name));

    expect($named)->toHaveLength(1);

    return $named[0];
};

then('the entry {string} should carry the {word} {string} raised at {string}', function (string $name, string $kind, string $message, string $at) use ($events, $entries, $entryNamed) {
    expect($entryNamed($entries($events($this->stdout ?? $this->output)), $name)[$kind . 's'] ?? [])->toContain(['message' => $message, 'at' => $at]);
});

then('the step {string} of {string} should carry the {word} {string} raised at {string}', function (string $title, string $name, string $kind, string $message, string $at) use ($events, $entries, $entryNamed) {
    $steps = array_values(array_filter($entryNamed($entries($events($this->stdout ?? $this->output)), $name)['steps'] ?? [], fn(array $step) => $step['title'] === $title));

    expect($steps)->toHaveLength(1)
        ->and($steps[0][$kind . 's'] ?? [])->toContain(['message' => $message, 'at' => $at]);
});

// What re-runs a report, as the line to paste and as the arguments to hand a
// process, one argument per line.
then('the reported entry should rerun as {string}', function (string $line) use ($events, $entries) {
    expect($entries($events($this->stdout ?? $this->output))[0]['rerun'] ?? null)->toBe($line);
});

then('the reported entry should rerun with the arguments:', function (string $arguments) use ($events, $entries) {
    expect($entries($events($this->stdout ?? $this->output))[0]['rerun_argv'] ?? null)->toBe(preg_split('/\R/', $arguments));
});

then('the summary should rerun as {string}', function (string $line) use ($events) {
    $stream = $events($this->stdout ?? $this->output);

    expect((end($stream) ?: [])['rerun'] ?? null)->toBe($line);
});

then('the summary should rerun with the arguments:', function (string $arguments) use ($events) {
    $stream = $events($this->stdout ?? $this->output);

    expect((end($stream) ?: [])['rerun_argv'] ?? null)->toBe(preg_split('/\R/', $arguments));
});

// An example that shares its declaring line with others is addressed by its
// id, the one thing that tells it from them.
$rerunsById = static function (array $entry): void {
    $file = explode(':', (string) ($entry['spec'] ?? ''))[0];

    expect($entry['rerun'] ?? null)->toBe('run ' . $file . '@' . ($entry['id'] ?? ''))
        ->and($entry['rerun_argv'][1] ?? null)->toBe($file . '@' . ($entry['id'] ?? ''));
};

then('each reported entry should rerun its spec file at its id', function () use ($events, $entries, $rerunsById) {
    $reported = $entries($events($this->stdout ?? $this->output));

    expect($reported)->not()->toBe([]);

    foreach ($reported as $entry) {
        $rerunsById($entry);
    }
});

then('the entry {string} should rerun its spec file at its id', function (string $name) use ($events, $entries, $rerunsById, $entryNamed) {
    $rerunsById($entryNamed($entries($events($this->stdout ?? $this->output)), $name));
});

then('the entry {string} should rerun as {string}', function (string $name, string $line) use ($events, $entries, $entryNamed) {
    expect($entryNamed($entries($events($this->stdout ?? $this->output)), $name)['rerun'] ?? null)->toBe($line);
});

// A rerun reproduces a failure when it reports the same example failing the
// same way, not merely failing.
then('the replay should report the failure the run reported', function () use ($events, $entries) {
    $failure = fn(array $entry): array => array_intersect_key($entry, array_flip(['id', 'state', 'message', 'expectation']));
    $original = $failure($entries($events($this->original))[0] ?? []);

    expect($original['state'] ?? null)->toBe('failing')
        ->and($failure($entries($events($this->stdout))[0] ?? []))->toBe($original);
});

// What stopped a run short, as the one fatal event in the stream says it.
$fatal = static function (array $events): array {
    $fatals = array_values(array_filter($events, fn(array $event) => ($event['event'] ?? null) === 'fatal'));

    expect($fatals)->toHaveLength(1);

    return $fatals[0];
};

then('the fatal event should say:', function (string $message) use ($events, $fatal) {
    expect($fatal($events($this->stdout ?? $this->output))['message'] ?? null)->toBe($message);
});

then('the fatal event should name {string}', function (string $culprit) use ($events, $fatal) {
    expect($fatal($events($this->stdout ?? $this->output))['message'] ?? '')->toContain($culprit);
});

// A command that answers with one receipt says what it could not do in its
// error, never in prose around it.
then('the only receipt should be an error naming {string}', function (string $culprit) use ($events) {
    $receipts = $events($this->stdout ?? $this->output);

    expect($receipts)->toHaveLength(1)
        ->and($receipts[0]['error'] ?? '')->toContain($culprit);
});

// Every reported entry must be addressable on its own: an id that two entries
// share cannot answer "is THIS failure still here?".
then('the failing entries should have distinct ids', function () use ($events, $entries) {
    $ids = array_column($entries($events($this->stdout ?? $this->output)), 'id');

    expect(count($ids))->toBeGreaterThan(1)
        ->and(array_unique($ids))->toHaveLength(count($ids));
});

// Standard output on its own, for the runs where the error stream carries text
// of its own (PHP's fatal report) and the document must still stand alone.
then('the standard output should be valid JSON', function () use ($events) {
    $events($this->stdout);
});

// -- File existence (sets $this->lastFile for chained assertions) ------

then('a spec file {string} should be generated', function (string $path) {
    $full = $this->projectDir . '/' . $path;
    expect(file_exists($full))->toBeTrue();
    $this->lastFile = $full;
});

then('a class file {string} should be generated', function (string $path) {
    $full = $this->projectDir . '/' . $path;
    expect(file_exists($full))->toBeTrue();
    $this->lastFile = $full;
});

then('a file {string} should be generated', function (string $path) {
    $full = $this->projectDir . '/' . $path;
    expect(file_exists($full))->toBeTrue();
    $this->lastFile = $full;
});

then('a class {string} should be generated', function (string $path) {
    $full = $this->projectDir . '/' . $path;
    expect(file_exists($full))->toBeTrue();
    $this->lastFile = $full;
});

// -- File content assertions (use $this->lastFile) ---------------------

then('it should contain a describe block for {string}', function (string $class) {
    $content = file_get_contents($this->lastFile);
    expect($content)->toContain('describe(');
    $shortName = basename(str_replace('\\', '/', $class));
    expect($content)->toContain($shortName);
});

then('it should contain an {string} example', function (string $name) {
    $content = file_get_contents($this->lastFile);
    expect($content)->toContain($name);
});

then('it should contain {string}', function (string $text) {
    $content = file_get_contents($this->lastFile);
    expect($content)->toContain($text);
});

then('the spec file should contain an example for {string}', function (string $method) {
    $content = file_get_contents($this->lastFile);
    expect($content)->toContain($method);
});

then('the class {string} should contain {string}', function (string $path, string $text) {
    $content = file_get_contents($this->projectDir . '/' . $path);
    expect($content)->toContain($text);
});

then('the file {string} should contain {string}', function (string $path, string $text) {
    $full = $this->projectDir . '/' . $path;
    if (!file_exists($full)) {
        throw new \RuntimeException("File not found: $full");
    }
    $content = (string) file_get_contents($full);
    if (!str_contains($content, $text)) {
        throw new \RuntimeException(
            "Expected file \"$path\" to contain \"$text\".\nActual content:\n$content",
        );
    }
});

// A mutant is a change to one method, so a mutation testing tool asks the
// report which lines that method occupies before it asks who covered them.
then('the file {string} should record the method {string} spanning lines {int} to {int}', function (string $path, string $method, int $start, int $end) {
    $report = json_decode((string) file_get_contents($this->projectDir . '/' . $path), true, 512, JSON_THROW_ON_ERROR);

    $methods = [];
    foreach ($report['sources'] as $source) {
        $methods += $source['methods'] ?? [];
    }

    expect($methods)->toHaveKey($method)
        ->and($methods[$method])->toBe(['start' => $start, 'end' => $end]);
});

then('the file {string} should attribute line {int} of {string} to {string} only', function (string $path, int $line, string $source, string $test) {
    $report = json_decode((string) file_get_contents($this->projectDir . '/' . $path), true, 512, JSON_THROW_ON_ERROR);

    expect($report['sources'])->toHaveKey($source)
        ->and($report['sources'][$source]['lines'][$line] ?? [])->toBe([$test]);
});

then('the file {string} should contain:', function (string $path, string $text) {
    $content = file_get_contents($this->projectDir . '/' . $path);
    expect($content)->toContain($text);
});

then('the file {string} should not contain:', function (string $path, string $text) {
    $content = file_get_contents($this->projectDir . '/' . $path);
    expect($content)->not()->toContain($text);
});

then('the class should have a {string} method stub', function (string $method) {
    $content = file_get_contents($this->lastFile);
    expect($content)->toContain("function {$method}");
});

// -- Compound assertions -----------------------------------------------

then('a spec and class for {string} should be generated', function (string $fqcn) {
    $relative = str_replace('\\', '/', $fqcn);
    $classPath = $this->projectDir . '/src/' . $relative . '.php';
    expect(file_exists($classPath))->toBeTrue();
    $this->lastFile = $classPath;
});

then('a step file should be generated with step definitions', function () {
    $stepsDir = $this->projectDir . '/features/steps';
    $found = false;
    if (is_dir($stepsDir)) {
        foreach (scandir($stepsDir) as $file) {
            if ((new StepsFile($file))->isStepDefinitions()) {
                $content = file_get_contents($stepsDir . '/' . $file);
                if (str_contains($content, 'given(') || str_contains($content, 'when(') || str_contains($content, 'then(')) {
                    $found = true;
                    break;
                }
            }
        }
    }
    expect($found)->toBeTrue();
});

then('no file {string} should be generated', function (string $path) {
    expect(file_exists($this->projectDir . '/' . $path))->toBeFalse();
});

$listsInMocks = static fn(string $key): Closure => function (string $names) use ($key) {
    $mocks = json_decode($this->stdout ?? $this->output, true)['mocks'] ?? [];

    expect(array_column($mocks[$key] ?? [], 'name'))->toBe(array_map('trim', explode(',', $names)));
};

then('the api should list the mock functions {string}', $listsInMocks('functions'));
then('the api should list the stubs {string}', $listsInMocks('stubs'));
then('the api should list the call counts {string}', $listsInMocks('counts'));
then('the api should list the mock expectations {string}', $listsInMocks('expectations'));
