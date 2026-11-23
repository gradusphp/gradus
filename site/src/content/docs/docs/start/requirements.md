---
title: Requirements
description: What to install before a first upgrade, and how to check it all with doctor.
sidebar:
  order: 2
---

| | Why | |
|---|---|---|
| **PHP 8.2+** | runs Lockstep | required |
| **Each PHP version the upgrade goes through** (e.g. 8.1 → 8.3 → 8.5) | every step runs, and is verified, on its own PHP | required: `audit` shows the plan |
| **The PHP extensions the app needs, on each of them** (redis, gd, intl, imagick…) | without one, the app does not boot on that PHP | required |
| **Composer 2.2+** and **git** | dependencies, and one commit per change | required |
| **The app's database server, locally** (MySQL/MariaDB, PostgreSQL or SQLite) | the copy runs on its own copy of the database | required |
| `mysqldump` and `mysql` | `init --copy-database` on MySQL/MariaDB | to copy the database |
| Redis, if the app uses it | the app connects to it (the copy uses its own Redis databases) | if the app uses it |
| A coding agent CLI, signed in: Claude Code, Codex, Gemini CLI or OpenCode | code fixes the rules cannot make | recommended |
| Node and npm | to rebuild front-end assets after the upgrade | optional |

## You do not need Valet, Herd, Docker or a web server

To record the baseline and check it after every step, Lockstep serves the copy itself with PHP's built-in server (`php -S` on a free local port, with the step's PHP), one process at a time, stopped when the check ends. Tests run with `vendor/bin/phpunit`, on the step's PHP too. Valet or Herd are only useful to open the copy in your browser.

## Installing PHP versions

On macOS with Homebrew:

```bash
brew install shivammathur/php/php@8.1 shivammathur/php/php@8.3 shivammathur/php/php@8.5 mysql composer
```

Lockstep finds Homebrew, Herd and Valet binaries, and Debian/Ubuntu `php8.x` packages. Anywhere else, point it to a binary: `--php-binary=8.3=/path/to/php`. Extensions are per PHP: run `pecl install redis` with that PHP's `pecl`.

## Installing Lockstep

Download `lockstep.phar` from the latest release, check it against its `.sha256`, and put it on your `PATH`:

```bash
chmod +x lockstep.phar && sudo mv lockstep.phar /usr/local/bin/lockstep
lockstep --version
```

On first run it unpacks itself once into `~/.cache/lockstep/`.

## Checking it all

`init` checks git, Composer and the database tools before it starts. At the end it runs `doctor`, which checks, for **every PHP in the plan**, that the binary exists and has the extensions the app needs (those its packages require in `composer.lock`, the database driver, phpredis when Redis serves the cache, sessions or queues), plus Composer, the copy's `.env`, the database connection, the tests and the baseline. Run it again any time:

```bash
lockstep doctor ~/code/myapp-upgrade --php=8.1
```

A ✗ must be fixed before upgrading; a warning is something to know about.
