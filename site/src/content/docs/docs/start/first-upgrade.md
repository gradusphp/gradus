---
title: Your first upgrade
description: From nothing to a branch you can review, in four commands.
sidebar:
  order: 3
---

Plan an hour or two for a typical app; most of it is Gradus working on its own.

## 1. Make the working copy

```bash
gradus init ~/code/myapp --copy-database --php=8.1
```

**In `--php`, give the PHP version that runs in production today** (`php -v` on the server: for PHP 8.1.27 write `8.1`). It is not the version you want to reach: Gradus picks that one, the newest the target Laravel supports among those out for at least six months; for another one, pass `--target-php` to `audit` and `upgrade`.

`--php` is **optional but recommended**. Without it, Gradus uses the lowest version the app's `composer.json` allows: if production runs a newer one, the plan would start from a PHP your servers do not use. Use the same value with `audit` and `upgrade` too.

You can also run it from the project's folder, without a path:

```bash
cd ~/code/myapp
gradus init --copy-database --php=8.1
```

The copy is still made next to the project, in `~/code/myapp-upgrade`. **From then on you work in the copy**: at the end `init` prints the commands to run, starting with `cd ~/code/myapp-upgrade`.

If you run a command from the project's folder by mistake, Gradus notices: it says that is the real project and works on its copy. `upgrade` never starts in a folder that is not a copy made by `init`. Gradus remembers its copies in `.gradus/copy.json` inside the copy and in `~/.config/gradus/copies.json`, never in the project.

`init` only **reads** `~/code/myapp`, and does this:

| Step | What happens |
|---|---|
| Copy | `git clone` into `~/code/myapp-upgrade` (`--into` to choose), on the branch the project is on. Pushing from the copy is disabled. `.env`, `sftp-config.json` and untracked files are **not** copied; `composer.lock` and the built front-end assets (`public/build`, `public/mix-manifest.json`) are, and so is the small file a web installer leaves (`storage/installed`, `storage/install.lock`), without which every page would redirect to the installer. A `vendor/` kept in git is taken out of git in the copy, in a commit of its own: after the merge, servers must run `composer install`. The same goes for Laravel's compiled caches (`bootstrap/cache`): servers that used them run `php artisan optimize`. A project without git: [its files are copied](#a-project-without-git).|
| `.env` | Written for the copy: its own database, `MAIL_MAILER=log`, `QUEUE_CONNECTION=sync`, Redis databases 14/15 with their own prefix, `APP_URL` on a local port. Keys, secrets and tokens of external services (Stripe, AWS, Pusher, Sentry…) are **blank**, so the copy cannot charge, send or sync anything. `JWT_SECRET` gets a new value of its own. `APP_KEY` is kept: encrypted data must still read. So is the password of a separate database for the tests (`DB_TEST_PASSWORD`, `TEST_DB_PASSWORD`) when that database is on this machine: without it the tests could not run. The copy's tests then use, and empty, the same database as your project's tests: do not run both at once. Plain numbers such as `PASSWORD_CONFIRM_TIMEOUT` are settings, not secrets, and are kept too. Values are never printed. |
| Passport keys | Apps with Laravel Passport get a new pair in `storage/oauth-*.key`, for the copy only and never committed. The project's private key is not copied, so access tokens it issued do not work in the copy. |
| Database | With `--copy-database`, the project's database is dumped and loaded into `<database>_upgrade` (`--db-database` to name it). The project's database is only read; an existing database is never overwritten. Without the option, pass `--db-database=<an existing copy>`. |
| Dependencies | `composer install` from the project's lock, with the PHP you gave. If that PHP is not installed, `init` offers to install it first (see [Requirements](/docs/start/requirements/#let-gradus-install-them)). |
| Migrations | If the copied database has migrations not run yet, `init` offers to run them on the copy's database (`--migrate` runs them without asking). Otherwise the pages that need those tables fail in the baseline and are never verified. The project's database is not touched. |
| Baseline | The pages the app answers today. `init` finds the login page (`/login`, or `--login-url`), creates a **test user** (`gradus@sandbox.invalid`) as a copy of a privileged user of the copied database, with a random password kept in `.gradus/test-user.json`, and signs in with it. When only the app's code suggests which page is the login page and nobody can sign in there, the pages open to everybody are recorded, and `init` says so. Route parameters (`/contacts/{contact}`) take the first row of their table. Where each person sees only their own data, use [`--sign-in-as`](#apps-where-each-person-sees-only-their-own-data). |
| Checks | `doctor` runs, and offers to install the PHP versions and extensions the plan still needs. Fix what it marks ✗ before upgrading. |

The copy stays on the project's branch (`main`, `master`…) with no new commits: the baseline records the app as it is **before** the upgrade. The upgrade branch is made by `upgrade`, in step 3.

Run later, `doctor` also offers to run the copy's pending migrations (`--migrate` without asking). There is no need to record the baseline again afterwards: `upgrade` records it again on the current version before changing anything.

If a step fails, `init` says why and keeps what it did; fix the cause and run it again into a new folder.

### Apps where each person sees only their own data

Personal finance, social networks, private areas: Gradus's test user has no records there, so most pages would be empty or answer 404, and the baseline would prove little. Tell `init` to sign in as a user who has some, by id, email or username:

```bash
gradus init ~/code/myapp --copy-database --php=8.1 --sign-in-as=1
gradus init ~/code/myapp --copy-database --php=8.1 --sign-in-as=anna@example.com
```

That user's email and password change only in the copy's database, and are given back when the upgrade completes. On a copy that already exists, the same option works with `gradus baseline:record`.

## 2. Look at the plan

```bash
gradus audit ~/code/myapp-upgrade --php=8.1
```

Read-only. It shows the steps, the packages that block, known vulnerabilities, and the **decisions** it can already see. You can answer those now: the audit prints the `--decide` options.

## 3. Upgrade

```bash
gradus upgrade ~/code/myapp-upgrade --php=8.1 --agent=claude
```

On a new branch, `gradus/laravel-<target>`: `<target>` is the Laravel major you reach (`--target`, by default the latest), so going from Laravel 10 to 12 makes `gradus/laravel-12`. There is **one branch for the whole run**, not one per major: the majors on the way (10 → 11 → 12) are steps on that branch, each with its commits. `--branch` gives it another name. The branch the copy was on stays as it is.

One commit per change. For each step:

1. **Dependencies.** Packages moved to the major that supports the target, abandoned ones replaced by their successor.
2. **Rules.** Deterministic code changes, each its own commit.
3. **Verification.** The tests, compared by name with the run before the upgrade, and the baseline, page by page.
4. **The agent**, only when something broke: one cause at a time, with the packages' own upgrade notes. An attempt that leaves fewer problems is committed; one that does not is taken back.

`--agent` is optional but recommended: rules alone are enough for many apps ([our results](/docs/reference/tested-apps/)), but not for code that only your app has. Without it, the run stops where code needs changes and says what; you fix it and `--resume`.

### While it works

A line at the bottom of the terminal says what runs (`Step 3/6 · Running the tests 41% · 32s`), with the percentage when it is known (tests, Composer, pages, packages) and the last line the program wrote. `-v` also lists every program Gradus runs, with its duration; `-vv` shows their output too (never the test user's password). The same goes for `init`, `doctor` and `audit`. In CI or a pipe nothing is drawn.

### When it pauses for a decision

Some choices are yours. Gradus explains what it found, lists the options with what each changes, and recommends one. In a terminal it asks right there; otherwise answer and resume:

```bash
gradus upgrade ~/code/myapp-upgrade --resume --decide=intervention-image=upgrade
```

See [Decisions](/docs/guides/decisions/).

### When it stops

It says why, which files to change and which pages use them, and every commit made so far stays on the branch. In a terminal it asks whether your agent should fix them and go on; otherwise it ends with the command that does it, `gradus upgrade … --resume --agent=…`. See [Stops and resume](/docs/guides/resume/).

## 4. Review and bring it into your project

At the end, the summary lists the commits, then what to review before merging (in yellow): decisions you made, packages forked, agent commits, changes proposed but not applied, page differences (`.gradus/review/`), new migrations to run in production. Then **Good to know**: what Gradus did on its own and what to keep in mind later (deprecations left for the next PHP, when to raise `config.platform.php`), nothing that failed. Last, three steps: try it, keep it, clean up.

**Until its branch is in your project, the upgrade exists only in the copy.** The copy is a clone of the project, so git moves the branch across, without copying files. From the project:

```bash
cd ~/code/myapp
git fetch ~/code/myapp-upgrade gradus/laravel-12:gradus/laravel-12   # adds the branch; your files and main are not touched
git log --oneline main..gradus/laravel-12                              # read it commit by commit, like a colleague's pull request
git merge gradus/laravel-12                                            # or push it and open a pull request
```

Write the branch name twice (`name:name`): without it git only keeps the commits until its next clean-up, and `cleanup` does not count them as saved. Then deploy the code, run the new migrations the summary lists (`php artisan migrate`), clear the compiled pages (`php artisan view:clear`: Blade does not notice that a package changed), and switch the servers' PHP with that deploy, as the summary says.

## 5. Clean up

```bash
gradus cleanup   # in the copy, or in the project: it finds the copy
```

It removes the copy's folder, the database `init` created for it (never the project's own, nor one you passed with `--db-database`; `--keep-database` keeps it) and the copy's entry in `~/.config/gradus/copies.json`. It lists all of it and asks first.

**It refuses** while the copy holds work the project does not have: a branch whose last commit is on no branch or tag of the project, changes not committed, a stash. It then prints the `git fetch` to run (for a project without git, `gradus export`) and removes nothing. To give up on an upgrade on purpose, `gradus cleanup --discard-upgrade` asks you to type the folder's name. With `-n` it never removes anything.

## More than one app at a time

You can run several upgrades at once, one terminal for each app. Every copy has its own folder, database, test user, local address and Redis prefix, so they do not touch each other. A second run on the **same** copy is refused while the first is working.

Three things to know:
- **Tests that already fail.** They are not blamed on the upgrade. If more than half of them fail before any change, Gradus warns you and shows the most common error: often it is only a setting missing in the copy, and without the tests the upgrade is verified far less.
- **Test databases.** If two apps run their tests on the same database (the one in `phpunit.xml`), the tests of one empty it under the other's. Give each app its own, or upgrade them one after the other.
- **Speed.** Composer, the tests and the pages use processor and memory: more than three or four upgrades at once slow each other down, and a page that answers too late can look broken.
- **Your AI agent.** Each upgrade with `--agent` uses your plan on its own: two at once reach its limits twice as fast.

## A project without git

Old apps often were never put in git. **Putting the project in git first is the better way**: a minute's work, and from then on you have history, a branch to merge, and safe deploys. Check that `.gitignore` keeps out `.env`, database dumps and backups, then:

```bash
cd ~/code/myapp
git init && git add -A && git commit -m "Before the upgrade"
```

**Or let Gradus copy the files.** `init` says the project has no git, explains the above, and asks whether to copy the files and start git in the copy only (`--without-git` says yes in scripts):

```bash
gradus init ~/code/myapp --copy-database --php=7.4 --without-git
```

The project stays as it is. Left out of the copy, and listed after it: `vendor` and `node_modules`, `.env` files (templates like `.env.example` are kept), database dumps and SQLite files, archives and backups, keys and certificates, `storage/` (uploads, logs, caches: the folders are made again), editor and deployment settings (`.idea`, `.vscode`, `sftp-config.json`, `auth.json`), symbolic links and files over 50 MB. The full list is in the copy's `.gradus/left-out.txt`. From there everything works as with a cloned project: one commit per change, `--resume`, the same checks.

**At the end, export the upgrade** instead of fetching the branch:

```bash
gradus export   # in the copy, or in the project: it finds the copy
```

It writes the upgrade branch's files into `~/code/myapp-upgraded` (`--to` to choose; it never overwrites), without `vendor/` or `.env`, and next to it `myapp-upgraded.diff` (the full diff from the project as it was) and `myapp-upgraded.md`: the commits, and the files added, changed, renamed and **deleted**. Copying a folder over the server's does not delete anything, so remove those files there too, then run `composer install --no-dev` and the new migrations. `cleanup` then takes the export as kept; a commit made after it is not, until you export again. `export` also works on a copy of a project with git, for a deploy by upload.

## Opening the copy in a browser

Gradus serves the copy only while it records or verifies, on the address in its `APP_URL` (`http://127.0.0.1:<port>`, printed by `init`), then stops it: at other times that address does not answer. `init` and `upgrade` end with how to open the copy.

**Best: the way you run the app every day** (Valet, Herd, Docker…). The copy is a normal Laravel app in `~/code/myapp-upgrade`, e.g. `valet link myapp-upgrade && valet isolate php@8.5`. Set `APP_URL` in its `.env` for that address, together with any other host setting your app reads (a custom `APP_DOMAIN`, a session domain), and **put them back before running Gradus again**: the baseline was recorded with them, and links and redirects to another address would show up as differences.

**Or with PHP's own server**, on the address Gradus uses, with the PHP the copy is on now; stop it before `upgrade`, `baseline:compare` or `verify`, which serve the copy themselves:

```bash
cd ~/code/myapp-upgrade
php artisan serve --port=60330   # the port in the copy's APP_URL
```

**Differences that are not the upgrade's.** On any address: the outside service keys `init` blanked (maps, payments, push… listed by `init`) and mail going to the log. To try those pages, put a **test** key in the copy's `.env`, never one that charges or sends for real. On `127.0.0.1` also: http instead of https (services and browser features that require https are blocked), and settings of the app that are not standard Laravel, such as a domain read from a variable other than `APP_URL`. Gradus does not change those: check them before blaming the upgrade.

Built front-end assets are the project's; rebuild them (`npm run build`) if the upgrade moved front-end packages.
