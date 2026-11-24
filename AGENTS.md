# Instructions for AI agents working on this repository

lockstep is a PHP 8.3+ CLI (Symfony Console) that audits and upgrades Laravel applications and their PHP version.

## Commands

- Install: `composer install`
- Tests: `vendor/bin/phpunit` (must pass before any change is done)
- Run: `bin/lockstep audit <path> --php=8.3`
- Build the single-file release: `php -d phar.readonly=0 bin/build-phar` (writes `build/lockstep.phar`)
- Release: `Application::VERSION` is the next release with `-dev` (`0.1.0-dev`). Tag `v0.1.0` and push the tag: CI builds the phar with that version (it refuses a tag that does not match) and publishes it. Then set `VERSION` to the next one (`0.2.0-dev`). Local builds read `0.1.0-dev+<commit>`.
- Regression on real sandbox apps (local, private config): `bin/regression <config.json> --parallel [--tool=build/lockstep.phar]`

## Layout

- `src/Data`: release catalog (`data/versions.json`), synced from endoflife.date. Never hand-edit the JSON; run `bin/lockstep data:sync`.
- `src/Project`: reads a target app from disk without executing it.
- `src/Audit`: upgrade planner, Packagist compatibility, `composer audit`, risk scores.
- `src/Report`: console, Markdown and JSON output. The JSON shape is a public contract (`JsonReport::SCHEMA_VERSION`); bump the version on breaking changes.
- `src/Agent`: adapters for coding-agent CLIs. One class per agent, extending `CliAgentAdapter`.
- `tests/fixtures`: small fake projects for unit tests.

## Rules

- The audit is read-only: never write to, or run code from, the audited project.
- Never read, store or forward the user's AI credentials. Agents are run through their own official CLI only.
- Agent processes get arguments as arrays (no shell strings).
- Prefer data over code: version facts belong in `data/`, not in PHP constants.
- Keep user-facing output in English (international open-source project).
- Code must work from the `.phar` too: never write into the tool's own folder (use the user's config or cache folder), and files run by the app's PHP must be copied out first.
