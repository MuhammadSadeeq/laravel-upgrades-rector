# Changelog

All notable changes to `laravel-upgrades-rector` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.3.0] — 2026-12-25

### Changed

- Rector 2.8 or newer is required. Its own rule documentation classes replace the
  abandoned `symplify/rule-doc-generator-contracts` package.

## [1.2.0] — 2026-12-25

### Added

- PHP 8.6 is supported and tested for upgrades to Laravel 13.
- Upgrades to Laravel 11 and 12 stop before changing anything on PHP 8.6, because
  those Laravel versions do not work on it.

### Fixed

- Advisories no longer report PHP syntax as unsupported when `composer.json`
  also allows older PHP versions.
- An upgrade that failed its first checks can be continued. The report it wrote no
  longer counts as an uncommitted change.
- Deprecation notices of newer PHP versions are no longer mistaken for the
  version of Composer or SQLite, or for git output.

## [1.1.0] — 2026-12-25

The package now runs the complete upgrade instead of only providing Rector
rules. Version 1.0.6 and an earlier development milestone were never published;
their changes are part of this release.

### Added

- The `laravel-upgrade` command. `to` upgrades an application from Laravel 10,
  11, or 12 up to 13, one major version at a time; `plan` previews it, and
  `continue` resumes it after a problem is fixed.
- `deps`, `skeleton`, `code`, `advise`, `post`, `verify`, and `report` commands
  for running a single step.
- Composer constraint updates based on known compatible versions of 40 packages,
  checked with Composer before anything is installed. Library packages keep
  supporting their current Laravel version.
- Three-way merging of Laravel skeleton and config changes that keeps existing
  values, and applies reviewed conflict resolutions when a run continues.
- `--structure=modern`, which adopts the Laravel 11 application structure when
  upgrading from Laravel 10.
- `--strict`, which pauses until each finding is fixed or acknowledged and
  requires installation and passing tests.
- Advisories for behaviour changes in Laravel 11, 12, and 13 and in Carbon 3
  that need a human decision, and notes for major upgrades of common packages.
- `UPGRADE-REPORT.md` and a JSON report with all changes and manual actions.
- A git commit for each stage that never includes `.env` or files that were
  already modified.
- Verification of syntax, class loading, application boot, routes, config cache,
  and tests.
- Carbon 3 rules, more contract methods, and the optional `MODERNIZE` set.
- Support for PHP 8.1 and 8.2, so Laravel 10 and 11 applications can install the
  package before upgrading PHP.

### Changed

- The Rector sets no longer edit `composer.json`. Use `laravel-upgrade deps` or
  the complete upgrade instead.
- Rules that only added comments are now advisories and no longer change code.
- Rector 2.6 or newer is required.

### Removed

- Rule classes replaced by advisories or by `ImplementMissingInterfaceMethodsRector`.
  This only affects a `rector.php` that lists those classes individually; the
  `LaravelUpgradeSetList` sets are unchanged in name.

### Fixed

- The rules work with Rector 2.9, which removed a property they relied on.
- Generated contract methods match the signatures of the real framework.
- Rules no longer change unrelated classes that share a method name.

## [1.0.5] — 2026-04-13

### Fixed

- Improved fallback matching for aliased or unresolved Laravel 11 contract
  implementations, including Auth, Mailer, Enumerable, BatchRepository, and
  ConnectionInterface updates.
- Improved Eloquent casts, password rehashing, rate limiting, and
  `AuthenticationException::redirectTo()` handling.
- Avoided full wrapper-function reprints that caused prefer-lowest formatting
  drift.

## [1.0.4] — 2026-04-13

### Fixed

- Expanded Laravel 11 Sanctum, Doctrine DBAL, floating-point, spatial,
  rate-limit, and password-rehashing migrations.
- Restored compatibility with lower PHP-Parser and PHPStan dependency sets.

## [1.0.3] — 2026-04-12

### Fixed

- Expanded Laravel 11 Sanctum and Doctrine DBAL migrations, Laravel 12 UUID
  and database API coverage, and Laravel 13 contract signature handling.
- Improved HTTP client override migration and README upgrade instructions.

## [1.0.2] — 2026-04-08

First public release, with Laravel 10 through 13 Rector sets, framework and
contract migrations, configuration advisories, dependency rewrites, and
Rector/PHPStan compatibility support.

[Unreleased]: https://github.com/muhammadsadeeq/laravel-upgrades-rector/compare/v1.3.0...HEAD
[1.3.0]: https://github.com/muhammadsadeeq/laravel-upgrades-rector/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/muhammadsadeeq/laravel-upgrades-rector/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/muhammadsadeeq/laravel-upgrades-rector/compare/v1.0.5...v1.1.0
[1.0.5]: https://github.com/muhammadsadeeq/laravel-upgrades-rector/compare/v1.0.4...v1.0.5
[1.0.4]: https://github.com/muhammadsadeeq/laravel-upgrades-rector/compare/v1.0.3...v1.0.4
[1.0.3]: https://github.com/muhammadsadeeq/laravel-upgrades-rector/compare/v1.0.2...v1.0.3
[1.0.2]: https://github.com/muhammadsadeeq/laravel-upgrades-rector/releases/tag/v1.0.2
