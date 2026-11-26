# Changelog

All notable changes to Gradus are listed here. The format follows [Keep a Changelog](https://keepachangelog.com/),
and versions follow [Semantic Versioning](https://semver.org/) (0.x: anything may change between minor versions).

## [0.1.0] - Unreleased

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
See [Known limits](https://getgradus.dev/docs/start/known-limits/): Laravel 8 and later, Windows native in preview.
