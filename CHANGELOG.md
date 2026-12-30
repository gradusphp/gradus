# Changelog

All notable changes to Gradus are listed here. The format follows [Keep a Changelog](https://keepachangelog.com/),
and versions follow [Semantic Versioning](https://semver.org/) (0.x: anything may change between minor versions).

## [0.1.2] - 2026-12-30

### Added
- PHP 8.6, with `--target-php=8.6`: `is_integer()`, `is_long()`, `is_double()` and `doubleval()` become the functions they are aliases of. An app
  function named like PHP's new `clamp()`, session handlers PHP 8.6 warns about and its most common other deprecations are listed.

### Changed
- An upgrade ends on the newest PHP that has been out for at least six months (8.5 today), instead of the newest one: many
  packages do not install on a new PHP at first. `--target-php` chooses another.

### Fixed
- On macOS, `php:install` for the newest PHP replaced Homebrew's main `php` without saying so. It now keeps the version you
  had under its own name, and tells you what changes before it asks.

## [0.1.1] - 2026-12-30

### Added
- Anchors and queries passed to `route()` as a parameter without a key (`route('jobs.show', [$job, '#tasks'])`): Laravel 12
  and 13 encode them since November 2026, and the links stop working without an error. They go where they belong, in
  redirects and `link_to_route()` too.
- `laravelcollective/html` → `konekt/html`, the same code kept up to date, also when it comes through another package.
- Forms opened between table cells are listed on PHP 8.4 and later: tests that submit them no longer find their fields.

### Fixed
- An abandoned package that still has a release for the new Laravel (`laravel/legacy-factories`) was reported as having none,
  and a local fork was recommended. It now stays, and is listed for review.
- The files that use a package no longer include those that only use another package with the same namespace.

### Security
- The libraries bundled in `gradus.phar` (Symfony 7.4.27, `masterminds/html5` 2.13.1) are updated to releases without known
  vulnerabilities, and a release with a vulnerable one is refused.

## [0.1.0] - 2026-12-28

First public preview.

### Added
- `audit`: upgrade plan for Laravel and PHP, package compatibility, known vulnerabilities, risk; Markdown, JSON and a
  client PDF report with an estimate.
- `init`: a working copy of a read-only project (its own database, a safe `.env`, a test user), also without git.
- `upgrade`: one verified step at a time, with Composer, Gradus's own code rules, curated rector-laravel and Rector,
  checked with the app's tests and a recorded baseline of its pages; `--resume`, decisions with `--decide`.
- `--agent`: your AI agent (Claude Code, Codex, Gemini CLI, OpenCode) fixes what rules cannot, one cause at a time,
  each attempt verified; rule proposals, sent only with `propose-rule`.
- `verify`, `doctor`, `php:install`, `export`, `cleanup`, `self-update`, `test-user:*`, `baseline:*`.
- Every item of the Laravel 9–13 upgrade guides mapped to who covers it.
- Signed releases: the installers and `self-update` accept only a release signed with an offline release key.

### Known limits
See [Known limits](https://getgradus.dev/docs/start/known-limits/): Laravel 8 and later; on Windows, in WSL 2.
