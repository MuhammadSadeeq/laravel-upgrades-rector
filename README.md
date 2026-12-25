# Laravel Upgrades Rector

Upgrade a Laravel application from 10 to 11, 12, or 13 with one command.

The tool updates your Composer constraints, applies code changes with
[Rector](https://getrector.com), brings your config files up to date, reports
what needs a human decision, and checks that the application still boots and
passes its tests. Each stage is committed separately, and an interrupted
upgrade can be resumed.

**[Read the full documentation](https://www.sadeeq.dev/docs/laravel-upgrades-rector/v1)**

## Requirements

- A Laravel 10, 11, or 12 application in a git repository
- Composer 2.2 or newer
- PHP 8.2 or newer to reach Laravel 11 or 12, and PHP 8.3 or newer for Laravel 13

## Installation

```bash
composer require --dev muhammadsadeeq/laravel-upgrades-rector
```

## Usage

Start on a new branch with a clean working tree.

```bash
# See what would happen. Only .laravel-upgrade/plan.json is written.
vendor/bin/laravel-upgrade plan 13

# Run the upgrade.
vendor/bin/laravel-upgrade to 13
```

A jump across several versions runs one major version at a time, so 10 to 13
goes through 11 and 12.

If the upgrade stops, fix the reported problem and resume:

```bash
vendor/bin/laravel-upgrade continue
```

When it finishes, open `UPGRADE-REPORT.md`. It lists every change and the
manual actions that remain.

## What is automated

| Automated | Left for you |
| --- | --- |
| Composer constraints and installation | Packages without known compatibility data |
| Renamed or changed framework APIs, Carbon 3, new contract methods | The body of generated contract methods, marked with a `TODO` |
| Config files and `.env.example`, keeping your values | `.env`, route files, and new framework migrations |
| Syntax, class loading, boot, routes, config cache, and tests | Behaviour your test suite does not cover |

Your existing application structure is kept by default. When moving from
Laravel 10 to 11, add `--structure=modern` to adopt the slimmer structure.

## Strict mode

With `--strict`, the upgrade pauses whenever something needs a human decision
and continues only after you fix or acknowledge it. Installation and tests
cannot be skipped.

```bash
vendor/bin/laravel-upgrade to 13 --strict
vendor/bin/laravel-upgrade continue --acknowledge=<token>
```

## Using only the Rector rules

```bash
vendor/bin/rector process --dry-run \
  --config=vendor/muhammadsadeeq/laravel-upgrades-rector/config/laravel-13.php
```

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md). Changes are listed in the
[changelog](CHANGELOG.md).

## License

Released under the [MIT License](LICENSE.md).
