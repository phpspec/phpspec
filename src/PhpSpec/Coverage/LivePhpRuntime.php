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

namespace PhpSpec\Coverage;

use function turbocov\get_status;

/**
 * @internal
 * The coverage engines of the process phpspec runs in.
 */
final class LivePhpRuntime implements PhpRuntime
{
    public function loaded(CoverageAdapter $adapter): bool
    {
        return extension_loaded($adapter->value);
    }

    public function enabled(CoverageAdapter $adapter): bool
    {
        if (!$this->loaded($adapter)) {
            return false;
        }

        return match ($adapter) {
            CoverageAdapter::Pcov => filter_var($this->ini('pcov.enabled'), FILTER_VALIDATE_BOOL),
            CoverageAdapter::Xdebug => in_array('coverage', xdebug_info('mode'), true),
            CoverageAdapter::Turbocov => $this->turbocovSwitchedOn()
                && !$this->loaded(CoverageAdapter::Pcov)
                && !$this->loaded(CoverageAdapter::Xdebug),
        };
    }

    /**
     * The pcov.directory setting, else the directory PCOV picks for itself:
     * src, lib or app under the working directory, else all of it.
     */
    public function pcovDirectory(): string
    {
        $named = $this->ini('pcov.directory');

        if ($named !== '') {
            return $named;
        }

        foreach (['src', 'lib', 'app'] as $candidate) {
            if (is_dir($candidate)) {
                return $candidate;
            }
        }

        return '.';
    }

    public function traces(string $directory): bool
    {
        $traced = realpath($this->pcovDirectory());
        $asked = realpath($directory);

        if ($traced === false || $asked === false) {
            return true;
        }

        return $this->holds($traced, $asked);
    }

    public function turbocovTakes(string $path): bool
    {
        return realpath($path) !== false;
    }

    public function turbocovCollects(string $directory): bool
    {
        $asked = realpath($directory);

        if ($asked === false) {
            return false;
        }

        foreach ($this->pathsTurbocovWasStartedToCollect() as $path) {
            if ($this->holds($path, $asked)) {
                return true;
            }
        }

        return false;
    }

    public function turbocovProblem(): ?string
    {
        return $this->turbocovSwitchedOn() ? get_status()['disabled_reason'] : null;
    }

    public function ini(string $name): string
    {
        $value = ini_get($name);

        return is_string($value) ? $value : '';
    }

    private function turbocovSwitchedOn(): bool
    {
        return $this->loaded(CoverageAdapter::Turbocov) && filter_var($this->ini('turbocov.enabled'), FILTER_VALIDATE_BOOL);
    }

    /**
     * @return list<string> the paths that are there, resolved
     */
    private function pathsTurbocovWasStartedToCollect(): array
    {
        $paths = [];

        foreach (array_map(trim(...), $this->entriesOfTurbocovCollectPaths()) as $entry) {
            $path = $entry === '' ? false : realpath($entry);

            if ($path !== false) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * @return list<string> the paths the setting lists, or the lines of the file it names with an "@"
     */
    private function entriesOfTurbocovCollectPaths(): array
    {
        $setting = $this->ini('turbocov.collect_paths');

        if (!str_starts_with($setting, '@')) {
            return explode(PATH_SEPARATOR, $setting);
        }

        $list = substr($setting, 1);

        return is_readable($list) ? (file($list) ?: []) : [];
    }

    private function holds(string $outer, string $inner): bool
    {
        $outer = rtrim(str_replace('\\', '/', $outer), '/');
        $inner = str_replace('\\', '/', $inner);

        return $inner === $outer || str_starts_with($inner, $outer . '/');
    }
}
