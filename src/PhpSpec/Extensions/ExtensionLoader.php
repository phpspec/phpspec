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

namespace PhpSpec\Extensions;

use PhpSpec\Browser\Browser;
use PhpSpec\Configuration;
use PhpSpec\Filesystem;
use PhpSpec\RealFilesystem;
use PhpSpec\Specification\Expectation;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @internal
 * Reads extension config and auto-discovery, instantiates extensions, and wires them
 * into the appropriate PhpSpec systems (matchers, formatters, commands, listeners, tools,
 * parameter resolvers, example hooks), and loads the extensions with settings.
 */
final class ExtensionLoader implements Registrar
{
    /** The keys under extensions: that phpspec reads itself, which no extension can claim. */
    private const BUILT_IN = ['formatters', 'matchers', 'commands', 'listeners', 'tools', 'browser', 'resolvers', 'hooks', 'load', 'disabled'];

    /** The list types, each read from phpspec.yml and from auto-discovery under the same key. */
    private const LISTED = ['formatters', 'matchers', 'commands', 'listeners', 'tools', 'resolvers', 'hooks', 'load'];

    /** @var array<string, FormatterExtension> */
    private array $formatters = [];

    private ?Browser $browser = null;

    /** @var Command[] */
    private array $commands = [];

    /** @var list<ListenerExtension> */
    private array $listeners = [];

    /** @var ToolProviderInterface[] */
    private array $toolProviders = [];

    /** @var list<ParameterResolver> */
    private array $resolvers = [];

    /** @var list<ExampleHooks> */
    private array $hooks = [];

    /** The extension with settings that registered the browser, when one did. */
    private ?string $browserFrom = null;

    private bool $loaded = false;

    /**
     * @param Configuration   $config     The PhpSpec configuration instance
     * @param Filesystem|null $filesystem Optional filesystem abstraction for testability
     */
    public function __construct(
        private readonly Configuration $config,
        private readonly ?Filesystem $filesystem = null,
    ) {}

    /**
     * Loads and registers all extensions. Safe to call multiple times.
     *
     * @return void
     */
    public function load(): void
    {
        if ($this->loaded) {
            return;
        }
        $this->loaded = true;

        $extensions = $this->config->get('extensions', []);
        if (!is_array($extensions)) {
            return;
        }

        $autoDiscovered = $this->autoDiscover($extensions['disabled'] ?? []);
        $merged = $this->mergeExtensions($extensions, $autoDiscovered);

        foreach ($merged['formatters'] ?? [] as $fqcn) {
            $this->loadFormatter($fqcn);
        }

        foreach ($merged['matchers'] ?? [] as $fqcn) {
            $this->loadMatcher($fqcn);
        }

        foreach ($merged['commands'] ?? [] as $fqcn) {
            $this->loadCommand($fqcn);
        }

        foreach ($merged['listeners'] ?? [] as $fqcn) {
            $this->loadListener($fqcn);
        }

        foreach ($merged['tools'] ?? [] as $fqcn) {
            $this->loadToolProvider($fqcn);
        }

        foreach ($merged['resolvers'] ?? [] as $fqcn) {
            $this->loadResolver($fqcn);
        }

        foreach ($merged['hooks'] ?? [] as $fqcn) {
            $this->loadHooks($fqcn);
        }

        $this->loadExtensions($merged['load'] ?? [], $extensions);
        $this->loadBrowser($extensions, $autoDiscovered);
    }

    public function browser(Browser $browser): void
    {
        $this->browser = $browser;
    }

    public function formatter(FormatterExtension $formatter): void
    {
        $this->formatters[$formatter->getName()] = $formatter;
    }

    public function matcher(MatcherExtension $matcher): void
    {
        Expectation::addMatcher(
            $matcher->getName(),
            fn(mixed $actual, mixed ...$args) => $matcher->match($actual, ...$args),
            fn(mixed $actual) => $matcher->failureMessage($actual),
        );
    }

    public function command(CommandExtension $command): void
    {
        $this->commands[] = new class ($command) extends Command {
            public function __construct(private readonly CommandExtension $ext)
            {
                parent::__construct($ext->getName());
            }

            protected function configure(): void
            {
                $this->setDescription($this->ext->getDescription());
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                return $this->ext->execute($input, $output);
            }
        };
    }

    public function listener(ListenerExtension $listener): void
    {
        $this->listeners[] = $listener;
    }

    public function resolver(ParameterResolver $resolver): void
    {
        $this->resolvers[] = $resolver;
    }

    public function hooks(ExampleHooks $hooks): void
    {
        $this->hooks[] = $hooks;
    }

    /**
     * The parameter resolvers registered, in the order they are asked.
     *
     * @return list<ParameterResolver>
     */
    public function getResolvers(): array
    {
        return $this->resolvers;
    }

    /**
     * The example hooks registered, in the order they run before an example.
     *
     * @return list<ExampleHooks>
     */
    public function getHooks(): array
    {
        return $this->hooks;
    }

    /**
     * The browser an extension put behind visit(), or null for the default.
     */
    public function getBrowser(): ?Browser
    {
        return $this->browser;
    }

    /**
     * Returns true if a formatter with the given name is registered.
     *
     * @param string $name The formatter name to look up
     *
     * @return bool
     */
    public function hasFormatter(string $name): bool
    {
        return isset($this->formatters[$name]);
    }

    /**
     * The listener extensions the configuration names, for the run to tell.
     *
     * @return list<ListenerExtension>
     */
    public function getListeners(): array
    {
        return $this->listeners;
    }

    /**
     * Returns the formatter extension for the given name.
     *
     * @param string $name The formatter name to retrieve
     *
     * @return FormatterExtension
     */
    public function getFormatter(string $name): FormatterExtension
    {
        return $this->formatters[$name];
    }

    /**
     * Returns all extension commands wrapped as Symfony Commands.
     *
     * @return Command[]
     */
    public function getCommands(): array
    {
        return $this->commands;
    }

    /**
     * Returns all tool providers.
     *
     * @return ToolProviderInterface[]
     */
    public function getToolProviders(): array
    {
        return $this->toolProviders;
    }

    private function loadFormatter(string $fqcn): void
    {
        $instance = self::instance($fqcn);
        if ($instance instanceof FormatterExtension) {
            $this->formatter($instance);
        }
    }

    private function loadMatcher(string $fqcn): void
    {
        $instance = self::instance($fqcn);
        if ($instance instanceof MatcherExtension) {
            $this->matcher($instance);
        }
    }

    private function loadCommand(string $fqcn): void
    {
        $instance = self::instance($fqcn);
        if ($instance instanceof CommandExtension) {
            $this->command($instance);
        }
    }

    private function loadListener(string $fqcn): void
    {
        $instance = self::instance($fqcn);
        if ($instance instanceof ListenerExtension) {
            $this->listener($instance);
        }
    }

    private function loadToolProvider(string $fqcn): void
    {
        $instance = self::instance($fqcn);
        if ($instance instanceof ToolProviderInterface) {
            $this->toolProviders[] = $instance;
        }
    }

    private function loadResolver(string $fqcn): void
    {
        $instance = self::instance($fqcn);
        if ($instance instanceof ParameterResolver) {
            $this->resolver($instance);
        }
    }

    private function loadHooks(string $fqcn): void
    {
        $instance = self::instance($fqcn);
        if ($instance instanceof ExampleHooks) {
            $this->hooks($instance);
        }
    }

    private static function instance(string $fqcn): ?object
    {
        return class_exists($fqcn) ? new $fqcn() : null;
    }

    /**
     * Loads each extension with settings, handing it what phpspec.yml holds
     * under the key it claims, then refuses any key under extensions: that
     * neither phpspec nor an extension reads, so a typo or a missing package
     * shows rather than being ignored.
     *
     * @param array<string> $fqcns
     * @param array<string, mixed> $config
     */
    private function loadExtensions(array $fqcns, array $config): void
    {
        $claimed = [];

        foreach ($fqcns as $fqcn) {
            $extension = self::instance($fqcn);
            if ($extension === null) {
                continue;
            }
            if (!$extension instanceof Extension) {
                throw new RuntimeException(sprintf('The extension "%s" must implement PhpSpec\Extensions\Extension.', $fqcn));
            }

            $name = $extension->name();
            if (in_array($name, self::BUILT_IN, true)) {
                throw new RuntimeException(sprintf('The extension "%s" cannot claim "extensions: %s": phpspec reads that key itself.', $fqcn, $name));
            }
            if (isset($claimed[$name])) {
                throw new RuntimeException(sprintf('Both "%s" and "%s" claim "extensions: %s": disable one of their packages.', $claimed[$name], $fqcn, $name));
            }
            $claimed[$name] = $fqcn;

            $settings = $config[$name] ?? [];
            if (!is_array($settings)) {
                throw new RuntimeException(sprintf('"extensions: %s" in phpspec.yml must be a map of settings.', $name));
            }

            $hadBrowser = $this->browser;
            $extension->load($settings, $this);
            if ($this->browser !== $hadBrowser) {
                if ($this->browserFrom !== null) {
                    throw new RuntimeException(sprintf('Both "%s" and "%s" register a browser: pick one with "extensions: {browser: ...}".', $this->browserFrom, $fqcn));
                }
                $this->browserFrom = $fqcn;
            }
        }

        foreach (array_keys($config) as $key) {
            if (!in_array($key, self::BUILT_IN, true) && !isset($claimed[$key])) {
                throw new RuntimeException(sprintf(
                    'No extension reads "extensions: %s" in phpspec.yml: install the package that provides it, or list its class under "extensions: load".',
                    $key,
                ));
            }
        }
    }

    /**
     * Exactly one browser can drive the DSL, so the config's word is final and
     * an auto-discovery tie is refused rather than settled by install order.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $discovered
     */
    private function loadBrowser(array $config, array $discovered): void
    {
        $configured = $config['browser'] ?? null;
        $found = array_values(array_unique(array_filter((array) ($discovered['browser'] ?? []), 'is_string')));

        if (!is_string($configured) && $this->browser === null && count($found) > 1) {
            throw new RuntimeException(sprintf(
                'Two browsers were auto-discovered ("%s" and "%s"): pick one with "extensions: {browser: ...}".',
                self::shortName($found[0]),
                self::shortName($found[1]),
            ));
        }

        if (!is_string($configured) && $this->browser !== null) {
            return;
        }

        $fqcn = is_string($configured) ? $configured : ($found[0] ?? null);
        if ($fqcn === null || !class_exists($fqcn)) {
            return;
        }

        $instance = new $fqcn();
        if (!$instance instanceof Browser) {
            throw new RuntimeException(sprintf(
                'The configured browser "%s" must implement PhpSpec\Browser\Browser.',
                self::shortName($fqcn),
            ));
        }

        $this->browser = $instance;
    }

    private static function shortName(string $fqcn): string
    {
        $slash = strrpos($fqcn, '\\');

        if ($slash === false) {
            return $fqcn;
        }

        return substr($fqcn, $slash + 1);
    }

    /**
     * Reads vendor/composer/installed.json for auto-discovery.
     *
     * @param array<string> $disabled package names to skip
     * @return array<string, string[]> type => FQCNs
     */
    private function autoDiscover(array $disabled): array
    {
        $fs = $this->filesystem ?? new RealFilesystem();
        $installedPath = 'vendor/composer/installed.json';
        if (!$fs->exists($installedPath)) {
            return [];
        }

        $content = $fs->read($installedPath);
        $data = json_decode($content, true);
        if (!is_array($data)) {
            return [];
        }

        // Composer 2 format: {packages: [...]}
        $packages = $data['packages'] ?? $data;
        if (!is_array($packages)) {
            return [];
        }

        $result = [];
        foreach ($packages as $package) {
            if (!is_array($package)) {
                continue;
            }
            $name = $package['name'] ?? '';
            if (in_array($name, $disabled, true)) {
                continue;
            }
            $phpspec = $package['extra']['phpspec'] ?? null;
            if (!is_array($phpspec)) {
                continue;
            }
            foreach (['formatters', 'matchers', 'commands', 'listeners', 'tools', 'resolvers', 'hooks'] as $type) {
                if (isset($phpspec[$type]) && is_array($phpspec[$type])) {
                    $result[$type] = array_merge($result[$type] ?? [], $phpspec[$type]);
                }
            }
            if (isset($phpspec['extensions']) && is_array($phpspec['extensions'])) {
                $result['load'] = array_merge($result['load'] ?? [], $phpspec['extensions']);
            }
            if (isset($phpspec['browser']) && is_string($phpspec['browser'])) {
                $result['browser'][] = $phpspec['browser'];
            }
        }

        return $result;
    }

    /**
     * Merges config extensions with auto-discovered ones, deduplicating.
     *
     * @param array<string, mixed> $config
     * @param array<string, string[]> $discovered
     * @return array<string, string[]>
     */
    private function mergeExtensions(array $config, array $discovered): array
    {
        $result = [];
        foreach (self::LISTED as $type) {
            $configItems = $config[$type] ?? [];
            $discoveredItems = $discovered[$type] ?? [];
            if (!is_array($configItems)) {
                $configItems = [];
            }
            $result[$type] = array_unique(array_merge($configItems, $discoveredItems));
        }
        return $result;
    }
}
