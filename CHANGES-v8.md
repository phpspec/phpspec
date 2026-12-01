# Changelog
All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](http://keepachangelog.com/en/1.0.0/)
and this project adheres to [Semantic Versioning](http://semver.org/spec/v2.0.0.html).

## [8.4.0]
### Added
- PHP 8.6 compatibility [@Jean85](https://github.com/Jean85)

### Changed
- Use Psalm 7 [@Jean85](https://github.com/Jean85)
- Download `composer.phar` compressed [@Seldaek](https://github.com/Seldaek)

### Fixed
- `ParseError` on nullable typehints in specs [#1583](https://github.com/phpspec/phpspec/issues/1583)
- Deprecation notices under PHP 8.4, 8.5 and 8.6

## [8.3.1]
### Fixed
- Bump `phpspec/prophecy` constraint to `^1.26.1` to fix compatibility issues that were breaking CI and had prevented the PHAR from being published with the 8.3.0 release

## [8.3.0]
### Added
- Support `sebastian/exporter` 8.x to be compatible with PHPUnit 13 [@Jean85](https://github.com/Jean85)

## [8.2.0](https://github.com/phpspec/phpspec/compare/8.1.0...8.2.0)
### Added
- PHP 8.5 compatibility

## [8.1.0](https://github.com/phpspec/phpspec/compare/8.0.0...8.1.0)
### Added
- Symfony 8 compatibility

## [8.0.0](https://github.com/phpspec/phpspec/compare/7.6.0...8.0.0)
### Added
- PHP 8.4 compatibility [@jrfnl](https://github.com/jrfnl) [@andypost](https://github.com/andypost)

[8.4.0]: https://github.com/phpspec/phpspec/compare/8.3.1...8.4.0
[8.3.1]: https://github.com/phpspec/phpspec/compare/8.3.0...8.3.1
[8.3.0]: https://github.com/phpspec/phpspec/compare/8.2.0...8.3.0
