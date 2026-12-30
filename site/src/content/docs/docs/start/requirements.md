---
title: Requirements
description: What a first upgrade needs, what init checks and installs for you, and how to check it all again with doctor.
sidebar:
  order: 2
---

| | Why | |
|---|---|---|
| **PHP 8.3+**, with its `sodium` extension (built in on macOS and Linux) | runs Gradus; `sodium` checks the signature of each release | required |
| **Each PHP version the upgrade goes through** (e.g. 8.1 → 8.3 → 8.5) | every step runs, and is verified, on its own PHP | required: `audit` shows the plan |
| **The PHP extensions the app needs, on each of them** (redis, gd, intl, imagick…) | without one, the app does not boot on that PHP | required |
| **git** | one commit per change (the project itself need not be in git: [see here](/docs/start/first-upgrade/#a-project-without-git)). Composer is not needed: Gradus runs its own, at the version it was tested with | required |
| **The app's database server, locally** (MySQL/MariaDB, PostgreSQL or SQLite) | the copy runs on its own copy of the database | required |
| `mysqldump` and `mysql` | `init --copy-database` on MySQL/MariaDB | to copy the database |
| Redis, if the app uses it | the app connects to it (the copy uses its own Redis databases) | if the app uses it |
| A coding agent CLI, signed in: Claude Code, Codex, Gemini CLI or OpenCode | code fixes the rules cannot make | recommended |
| Node and npm | to rebuild front-end assets after the upgrade | optional |

**In short: [install Gradus](#installing-gradus), then run `init`.** You do not have to prepare the rest by hand: `init` checks it, and offers to install the PHP versions and extensions the upgrade needs.

```bash
gradus init ~/code/myapp --copy-database --php=8.1   # --php: the PHP version production runs today
```

The rest of this page is the detail, for when something is missing or you prefer to install it yourself. What `init` does step by step is in [Your first upgrade](/docs/start/first-upgrade/).

## You do not need Valet, Herd, Docker or a web server

To record the baseline and check it after every step, Gradus serves the copy itself with PHP's built-in server (`php -S` on a free local port, with the step's PHP), one process at a time, stopped when the check ends. Tests run with `vendor/bin/phpunit`, on the step's PHP too. Valet or Herd are only useful to open the copy in your browser.

## What Gradus downloads, and what it connects to

Everything runs on your machine. Gradus sends no telemetry and never uploads your code or your database.

| What | When | Where it lives |
|---|---|---|
| Its own libraries (Symfony Console, Process and HTTP client, nikic/php-parser, composer/semver, Dompdf for PDF reports) | inside `gradus.phar` | unpacked once into `~/.cache/gradus/` |
| [Composer](https://getcomposer.org) 2.11.3, the version each Gradus release was tested with (`data/composer.json`), checked against its SHA-256 | the first time Gradus needs it (`init`, `doctor`, `audit`, `upgrade`) | `~/.cache/gradus/composer/` |
| [Rector](https://getrector.com) and [rector-laravel](https://github.com/driftingly/rector-laravel), at the exact versions each Gradus release was tested with | the first time an upgrade runs them, with Composer | `~/.cache/gradus/rector/`, never in the app |
| The app's packages, at the new versions | during `upgrade`, by Composer, as `composer update` would | the copy's `vendor/` |

| Service | What for |
|---|---|
| Packagist (`repo.packagist.org`, `packagist.org`) | package versions, PHP and Laravel compatibility, known vulnerabilities (`audit`, `doctor`, `upgrade`) |
| GitHub | `self-update` only, when you run it; `propose-rule`, when you send a proposal |
| getcomposer.org | Gradus's own Composer, downloaded once (`--composer=/path` uses yours instead, for a network without access to it) |
| Your package manager (Homebrew, apt, dnf) | `php:install`, after showing you the commands |
| Your AI agent's own service | what the agent reads in the copy goes to its provider, under your account and its terms. Gradus never sees your credentials |

Behind a proxy or a firewall, these are the hosts to allow. Composer's own settings (`COMPOSER_AUTH`, private repositories, mirrors) are used as they are. The baseline and the tests only talk to `127.0.0.1`.

## Installing Gradus

One command. It checks that PHP 8.3+ and git are there (and offers to install what is missing, after showing you the command), downloads `gradus.phar` from the latest release, verifies its SHA-256 and [its signature](/docs/guides/security/#releases-are-signed), and puts a `gradus` command on your PATH. No administrator rights. For PHP it uses the system packages where they are recent enough (Ubuntu 24.04+, Debian 13+, Homebrew on macOS) and adds Ondřej Surý's PPA on older Ubuntu releases. Composer is not needed: Gradus downloads its own on first use.

```bash
curl -fsSL https://github.com/gradusphp/gradus/releases/latest/download/install.sh | sh
```

### Windows

Gradus runs on Windows inside [WSL 2](https://learn.microsoft.com/windows/wsl/install), which is Linux in a window of your PC. In PowerShell, as administrator:

```powershell
wsl --install
```

Restart if asked, open Ubuntu, and run the install command above there. Keep your project in the Linux folders (`~/code/myapp`), not under `/mnt/c`: it is much faster. Running Gradus directly in PowerShell is not supported yet.

You can read the script before running it: [install.sh](https://github.com/gradusphp/gradus/blob/main/install/install.sh). It comes with each release, next to `gradus.phar`, so installing never depends on this website. To install by hand instead, download `gradus.phar`, its `.sha256` and its `.sig` from the latest release, check the checksum, and put the file on your PATH as `gradus`; the signature is checked by the installer and by `self-update`, and by hand with `bin/release-key verify gradus.phar` from the repository. On first run it unpacks itself once into `~/.cache/gradus/`.

## Updating Gradus

```bash
gradus self-update            # the latest release
gradus self-update --check    # only say whether there is one
gradus self-update --rollback # back to the version before
```

It downloads the release from GitHub, checks its SHA-256 and its signature, runs it once and only then puts it in place of the old file, which is kept for `--rollback`. `--to=0.2.0` installs a given release, older ones too. Gradus never checks for updates on its own: it goes online for this only when you run the command. `gradus --version` shows the version you have.

## Installing the PHP versions your app needs

`audit` shows which PHP versions the upgrade goes through, and `doctor` says which ones are missing on this machine, with the extensions the app needs on each. Both follow the plan `upgrade` will run (Laravel majors with no secure release are crossed together, which changes the PHP versions on the way), and on a copy made by `init` they start from the PHP you gave it.

### Let Gradus install them

```bash
gradus php:install --for=~/code/myapp-upgrade      # what the copy's plan needs: PHP versions and extensions
gradus php:install 8.1 8.5 --ext=redis              # or name them
```

Gradus works out the commands for your system's package manager (Homebrew on macOS, apt with Ondřej Surý's packages on Ubuntu and Debian, dnf with Remi's on Fedora and RHEL), **shows them, and runs them only if you say yes**. A PHP version installed this way comes with the extensions the app needs. Versions and extensions already there are left alone; on a PHP from Homebrew's own formulae, extensions are built with its `pecl`, so no second PHP of that version is installed beside it. On Linux they use `sudo`, which asks for your password itself: Gradus never sees it. Add `--dry-run` to only see them, `--yes` for scripts.

You rarely need to call it: when `init`, `doctor` or `upgrade` find a PHP version or an extension missing, they offer the same thing right there, and `upgrade` goes on from where it stopped once it is installed. What has no package (such as an extension no repository ships) is listed to do by hand.

Gradus finds the installed versions on its own (Homebrew, Herd, Valet, `php8.x` on Debian/Ubuntu, Remi's `/opt/remi`); anywhere else, point it to a binary with `--php-binary=8.1=/path/to/php`.

### Or install them yourself

**macOS** (Homebrew):

```bash
brew install shivammathur/php/php@8.1 shivammathur/php/php@8.3 shivammathur/php/php@8.5
```

The newest PHP is different: for Homebrew `php@8.6` is its main `php`, so installing it **replaces** the version you have there, for your terminal and for Valet too. Install that one under its own name first (`brew install php@8.5`). `gradus php:install` does this for you, and says so before it asks.

**Ubuntu** ([Ondřej Surý's PPA](https://launchpad.net/~ondrej/+archive/ubuntu/php), every version side by side):

```bash
sudo add-apt-repository ppa:ondrej/php && sudo apt update
sudo apt install php8.1-cli php8.1-mysql php8.1-mbstring php8.1-xml php8.1-curl php8.1-zip php8.1-gd php8.1-intl
```

**Debian**: the same packages from [packages.sury.org](https://packages.sury.org/php/).

**Fedora, RHEL, Rocky, Alma** ([Remi's repository](https://rpms.remirepo.net/), side by side under `/opt/remi`):

```bash
sudo dnf install php81-php-cli php81-php-mysqlnd php81-php-mbstring php81-php-xml php81-php-gd php81-php-intl
```

Repeat for every version in the plan, and add the extensions the app uses (redis, imagick…): on macOS with that PHP's `pecl install redis`, on Linux with the `php8.1-redis` package or its equivalent. Valet and Herd users already have their PHP versions: Gradus finds them.

## Start, and check it all

`init` is the first command of every upgrade. It checks git, Composer and the database tools before it starts, and if the PHP your app runs today is missing it offers to install it:

```bash
gradus init ~/code/myapp --copy-database --php=8.1
```

At the end it runs `doctor`, which checks, for **every PHP in the plan**, that the binary exists and has the extensions the app needs (those its packages require in `composer.lock`, the database driver, phpredis when Redis serves the cache, sessions or queues), plus Composer, the copy's `.env`, the database connection, the tests and the baseline. `doctor` changes nothing without asking: run it again any time, for example after installing something by hand:

```bash
gradus doctor ~/code/myapp-upgrade --php=8.1
```

A ✗ must be fixed before upgrading; a warning is something to know about. In a terminal, missing PHP versions and extensions come with an offer to install them (`--install-php` does it without asking), and migrations not run yet on the copy's database with an offer to run them (`--migrate` without asking; `upgrade` then records the baseline again before changing anything). Next: [Your first upgrade](/docs/start/first-upgrade/).
