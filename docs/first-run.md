# Your first upgrade

A first run on one of your apps, from nothing to a branch you can review. Plan an hour or two for a typical app; most of it is the tool working on its own.

## What you need

- **PHP 8.2+** for the tool itself, plus the PHP versions the upgrade goes through. On macOS with Homebrew: `brew install php@8.1 php@8.3 php@8.5` (the tool finds Homebrew, Herd and Valet binaries; elsewhere pass `--php-binary=8.3=/path/to/php`). PHP extensions the app needs (redis, imagick…) must be installed for each of them.
- **Composer 2.2+** and **git**.
- For a MySQL/MariaDB app, `mysqldump` and `mysql` (to copy the database).
- Optional: a coding agent CLI signed in with your own plan or API key: [Claude Code](https://claude.com/claude-code), Codex, Gemini CLI or OpenCode. `laravel-upgrader agents` lists the ones it finds.
- Your app in git, with `composer.lock` (committed or not).

## 1. Make the working copy

```bash
laravel-upgrader init ~/code/myapp --copy-database --php=8.1
```

`--php` is the PHP your production server runs today. `init` only **reads** `~/code/myapp`, and does this:

| Step | What happens |
|---|---|
| Copy | `git clone` into `~/code/myapp-upgrade` (`--into` to choose), on the branch the project is on. Pushing from the copy is disabled. `.env`, `sftp-config.json` and untracked files are **not** copied; `composer.lock` and the built front-end assets (`public/build`, `public/mix-manifest.json`) are. |
| `.env` | Written for the copy: its own database, `MAIL_MAILER=log`, `QUEUE_CONNECTION=sync`, Redis databases 14/15 with their own prefix, `APP_URL` on a local port. Keys, secrets and tokens of external services (Stripe, AWS, Pusher, Sentry…) are **blank**, so the copy cannot charge, send or sync anything. `APP_KEY` is kept: encrypted data must still read. Values are never printed. |
| Database | With `--copy-database`, the project's database is dumped and loaded into `<database>_upgrade` (`--db-database` to name it). The project's database is only read; an existing database is never overwritten. Without the option, pass `--db-database=<an existing copy>`: the copy never uses the project's own database. |
| Dependencies | `composer install` from the project's lock, with the PHP you gave. |
| Baseline | The pages the app answers today, recorded to compare after every step. `init` finds the login page (`/login`, or `--login-url`), creates a **test user** (`laravel-upgrader@sandbox.invalid`) as a copy of a privileged user of the copied database, with a random password kept in `.laravel-upgrader/test-user.json`, and signs in with it. Route parameters (`/contacts/{contact}`) take the first row of their table; pages it cannot fill are skipped. |
| Checks | `doctor` runs: git, lock, PHP binaries, `.env`, database, tests, baseline. Fix what it marks ✗ before upgrading. |

If a step fails, `init` says why and keeps what it did; fix the cause and run it again into a new folder.

## 2. Look at the plan

```bash
laravel-upgrader audit ~/code/myapp-upgrade --php=8.1
```

Read-only. It shows the steps (Laravel majors without secure releases are merged into the next one; PHP moves where the framework allows), the packages that block, known vulnerabilities, and the **decisions** it can already see (a package with no release for the target, for example). You can answer those now: the audit prints the `--decide` options.

## 3. Upgrade

```bash
laravel-upgrader upgrade ~/code/myapp-upgrade --php=8.1 --agent=claude
```

On a new branch `laravel-upgrader/laravel-13`, one commit per change. For each step:

1. **Dependencies.** Composer, with packages moved to the major that supports the target, abandoned ones replaced by their successor, and packages that block a secure lock handled.
2. **Rules.** Deterministic code changes, each its own commit: Carbon 3, PHPUnit attributes, removed Laravel APIs, PHP deprecations with Rector, and more (the README lists them).
3. **Verification.** The tests, compared by name with the run before the upgrade, and the baseline, compared page by page.
4. **The agent**, only when something broke: one cause at a time, with the packages' own upgrade notes. An attempt that leaves fewer problems is committed; one that does not is taken back.

Without `--agent`, the run stops where code needs changes and says what; you fix it and `--resume`.

### When it pauses for a decision

Some choices are yours: a package with no release for the new Laravel (fork it locally, replace it, or remove it), a secure release that needs a newer PHP, a feature the agent cannot keep identical. The tool explains what it found, lists the options with what each changes, and recommends one:

```bash
laravel-upgrader upgrade ~/code/myapp-upgrade --resume --decide=intervention-image=upgrade
```

In a terminal it asks right there instead.

### When it stops

It says why, and every commit made so far stays on the branch. The common causes:

- **The agent ran out of attempts or of your plan's usage**: the progress is committed; `upgrade --resume` when it is available again.
- **Something the tool cannot fix**: fix it by hand in the copy (committed or not), then `--resume`; your changes are verified as the fix.
- **A missing PHP binary or extension**: install it, `--resume`.

## 4. Review and ship

At the end, the summary lists what to review: decisions you made, packages forked, agent commits, page differences to look at (`.laravel-upgrader/review/`), and deprecations left for the next PHP.

```bash
cd ~/code/myapp-upgrade
git log --oneline main..laravel-upgrader/laravel-13
```

Read the branch commit by commit, like a colleague's pull request. Then bring it to your project (`git fetch ~/code/myapp-upgrade laravel-upgrader/laravel-13` from the project), deploy the code, and switch the servers' PHP with that deploy, as the summary says.

## Trying the upgraded copy in a browser

The copy is a normal Laravel app: serve it with Valet (`valet link myapp-upgrade && valet isolate php@8.5`), Herd or `php artisan serve`, and set `APP_URL` in its `.env` to that address. Mail and queues stay off. Built front-end assets are the project's; rebuild them (`npm run build`) if the upgrade moved front-end packages.
