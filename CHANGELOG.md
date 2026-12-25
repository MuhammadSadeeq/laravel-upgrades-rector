# Changelog

All notable changes to `laravel-upgrades-rector` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- `to --strict` pauses on review findings until their current token is passed to
  `continue --acknowledge`, and requires the full flow with passing tests.
- Reviewed skeleton conflict resolutions are applied when a run continues.
- Generated contract methods that still need an implementation are reported.
- Laravel 13 advisories for global scopes removed inside nested `where` closures.
- Carbon 3 advisories for numeric strings, decimal units, empty intervals, signed
  float differences, and locale-dependent week starts.
- Symfony 8 console and process components are supported.

### Changed

- The Laravel 13 skeleton follows `laravel/laravel` v13.11.0.
- Composer dist archives no longer contain tests, maintainer tooling, or files of
  the `laravel/laravel` repository itself.
- Composer operations may run for 30 minutes instead of 5.

### Fixed

- Rector 2.9 no longer aborts the Laravel 11, 12, and 13 code steps.
- Applications whose `composer.json` has no name, description, or license, or
  pins an exact version, are no longer rejected. Invalid manifests still are.
- `doctrine/dbal` and `spatie/once` are kept when application code uses them.
- `--structure=modern` upgrades no longer fail verification because of the files
  they delete.
- Partial removal of unused Doctrine imports from one `use` statement is saved.
- Applications on a server database no longer need a minimum SQLite version.
- Projects in a repository subdirectory no longer fail preflight after `plan`.
- Checkpoints accept files whose deletion was already staged.
- Resolved findings are reconciled across retries, and files that exist only in
  an upgrade plan no longer fail its verification.

## [1.0.6] — 2026-09-10

Patch release focused on safer Laravel upgrade orchestration, dependency
planning, and actionable diagnostics across Laravel 10 through 13.

### Fixed

- Library packages now widen first-party Illuminate constraints for the target
  Laravel major while preserving the existing compatible branch; explicit
  replace mode and Composer's default library type remain supported.
- Dependency recovery, malformed constraints, resumed skeleton checkpoints,
  same-major diagnostics, and project report metadata now retain safe and
  actionable state across plan, apply, and continue workflows.
- Skeleton synchronization excludes repository-maintenance files and keeps
  generated modern structure indentation and whitespace stable.
- Carbon, spatial migration, image validation, and MariaDB advisories now
  handle expression contexts, unsupported formats, concrete FormRequest rules,
  and syntax-aware database configuration without false positives.
- PHPStan upgrade advisories now carry explicit severity, confidence, and
  guide metadata through the report formatter.

### Added

- Expanded Laravel 11, 12, and 13 integration coverage for dependency,
  skeleton, advisory, report, and resumable orchestration behavior.

## Unpublished `1.0.0` development milestone — 2026-08-30

Initial public release of a reviewable Laravel 10–13 upgrade assistant. The
package combines journaled orchestration, safe Rector transformations,
dependency planning, skeleton synchronization, and advisory analysis.

### Added

- Journaled `to`, `plan`, `continue`, `report`, `deps`, `skeleton`, `code`,
  `advise`, `post`, and `verify` commands for adjacent Laravel major upgrades.
- Plan/apply workflows with resumable state, canonical JSON and Markdown
  reports, per-step findings, and project-working-directory support.
- Composer dependency planning backed by `composer/semver`, compatibility
  matrices, package removals, solver rehearsal, and `why-not` diagnostics.
- Conservative three-way Laravel skeleton and configuration synchronization,
  `.env.example` merging, conflict reporting, and optional Laravel 10→11
  structure modernization.
- Rector sets for Laravel 10→11, 11→12, and 12→13, cumulative `UP_TO_*` sets,
  contract updates, Carbon 3 migrations, schema changes, and package-specific
  migration guidance.
- PHPStan advisory rules and project scans with structured findings, optional
  source annotations, generated per-target configs, and optional Larastan use.
- Data-driven package-major guides for dependency migrations, including
  actionable URLs, severity, installed-version sources, and migration checks.
- Preflight and verification checks for PHP, Composer, extensions, SQLite,
  application boot, routes, caches, tests, and optional PHPStan analysis.
- Real Laravel 11, 12, and 13 test environments, generated-code load gates,
  fixture linting, idempotency checks, and end-to-end upgrade harnesses.
- CI coverage across PHP 8.2, 8.3, and 8.4 with prefer-lowest,
  prefer-stable, independent, and strict Composer validation suites.

### Changed

- Dependency manifest changes are explicit `deps` command decisions rather
  than implicit source transformations.
- Advisories remain in reports by default; writing TODO annotations into
  application source requires the explicit `--annotate` option.
- Upgrade presets include project tests, skip Blade files, use absolute
  generated paths, set the target PHP version, and work from any directory.
- Git checkpointing records a baseline, protects pre-existing dirty paths, and
  checkpoints only the files produced by an upgrade step.

### Fixed

- Generated contract implementations follow the typed and untyped signatures
  exposed by the supported Laravel framework versions.
- Carbon migrations preserve signed and absolute diff intent, escape literal
  format text, and leave unsupported or ambiguous calls for review.
- Schema and migration transforms preserve argument order and only rewrite
  confirmed framework receivers, avoiding unrelated userland classes.
- Import and advisory handling accounts for references in code and docblocks,
  deduplicates per-rule markers, and distinguishes confirmed findings from
  low-confidence matches.
- Reports normalize upgrade facts and findings into stable, reviewable output
  while retaining explicit skipped, unsupported, and not-performed actions.

### Safety

- The orchestrator requires verification before closing a transition and
  supports safe resume after an interrupted run.
- Release validation is local-only: `composer check-release` checks canonical
  version metadata, changelog links, SemVer dates, and annotated tags without
  publishing, pushing, or contacting a package registry.

> **Note:** This was an unpublished development milestone. The previously
> published package line continued through `v1.0.5`; `v1.0.6` is the next
> public release.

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

[Unreleased]: https://github.com/muhammadsadeeq/laravel-upgrades-rector/compare/v1.0.6...HEAD
[1.0.6]: https://github.com/muhammadsadeeq/laravel-upgrades-rector/compare/v1.0.5...v1.0.6
[1.0.5]: https://github.com/muhammadsadeeq/laravel-upgrades-rector/compare/v1.0.4...v1.0.5
[1.0.4]: https://github.com/muhammadsadeeq/laravel-upgrades-rector/compare/v1.0.3...v1.0.4
[1.0.3]: https://github.com/muhammadsadeeq/laravel-upgrades-rector/compare/v1.0.2...v1.0.3
[1.0.2]: https://github.com/muhammadsadeeq/laravel-upgrades-rector/releases/tag/v1.0.2
