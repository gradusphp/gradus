---
title: Security and privacy
description: What Gradus reads, what it never touches, and what leaves your machine.
sidebar:
  order: 8
---

## Your project is only read

`init` clones the project with git; every change happens in the copy. Pushing from the copy is disabled, and Gradus never pushes, pulls or touches remotes. `.env`, editor deployment files (`sftp-config.json`) and untracked files are not copied.

Commands run on the project by mistake work on its copy instead, and say so; `upgrade` refuses any folder that is not a copy made by `init`.

## The copy cannot reach the outside world

The copy's `.env` sends mail to the log, runs queues in the process, uses its own Redis databases, and has every key, secret and token of external services blank: it cannot charge a card, send a message or sync anything. The database is a copy; the project's own is only read, and an existing database is never overwritten. Values from `.env` are never printed.

## What leaves your machine

- **Package metadata**: Packagist and its security advisories, to check packages and vulnerabilities.
- **Release dates**, from endoflife.date, only with `data:sync`.
- **What your agent sends to its provider**, if you use `--agent`: the agent works on the copy like it would for you, under your plan and its provider's terms. Gradus never reads, stores or forwards your AI credentials.
- **A rule proposal**, only if you send it with [`propose-rule`](/docs/guides/contributing-rules/): a public GitHub issue you read, and can edit, before saying yes.

Nothing else. There is no telemetry and no account.

## The test user

A copy of a privileged user, with a random password stored with mode 0600 and kept out of git, never printed and never given to the agent. Removed when the upgrade completes. Gradus refuses to create it when `APP_ENV=production`.

## What the agent may touch

Only the app's files. Changes to `composer.json`, `composer.lock`, `.env`, `vendor/` and Gradus's folder are put back. Where the agent's CLI supports it, it is denied reading `.env` and Gradus's folder. Every change is verified before it is committed.
