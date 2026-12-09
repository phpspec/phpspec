# Changelog
All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](http://keepachangelog.com/en/1.0.0/)
and this project adheres to [Semantic Versioning](http://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [9.1.0]

### Added
 - Extensions with settings: an `Extension` claims a key under `extensions:` and registers its parts through a `Registrar`
 - Parameter resolvers: hand closure parameters something other than a double
 - Example hooks: run extension code around every example, in the process that runs it
 - `get()` and `visit()` take request options, as `post()` does

### Changed
 - A key under `extensions:` that neither phpspec nor an extension reads is refused instead of ignored

### Fixed
 - `--parallel` workers keep the environment variables set to the empty string

## [9.0.0]

### Added
 - AI support:
    - agent formatter (output LLM friendly)
    - pair programming
    - guard (to stop LLMs from breaking coding standards)
    - refactor/next/generate commands
    - An AI console/repl
 - New syntax
 - Story BDD: given/when/then + browser testing
 - Parallel runner
 - Support code coverage for xdebug, pcov and turbocov
 - More code generation: interfaces from mocks, spec new methods, --fake
 - Built in mocking system
 - Improved code generation and diffs