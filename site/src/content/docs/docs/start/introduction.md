---
title: What Gradus does
description: Gradus upgrades a Laravel app and its PHP version together, one verified step at a time, on your machine.
sidebar:
  order: 1
---

**Gradus PHP** takes a Laravel app from the version it is on to the current one, and its PHP with it. It works on a copy, on your machine, and checks after every step that the app still behaves the way it did.

## The problem

An old Laravel app is a security problem that grows every month. Laravel 10 stopped getting security fixes in February 2025, and every Laravel major also needs a newer PHP. Getting from Laravel 8 to 13 means crossing five majors, raising PHP three times in the right order, and replacing packages that were abandoned along the way. Most of those apps have few tests, so nobody can say whether the result still works.

## What it does

1. **Plans the path.** Which Laravel majors to cross, when to raise PHP, which packages block, which known vulnerabilities the app has today. Majors that have no release free of vulnerabilities are crossed in one step: they would never be deployed anyway.
2. **Records how the app behaves.** Every page it can safely open, signed in as a test user, before anything changes: the *baseline*.
3. **Upgrades one step at a time**, on a new branch, one commit per change: dependencies with Composer, deterministic code rules (Rector and its own), and your coding agent for what is specific to your code.
4. **Verifies every step**: the tests, compared by name with the run before the upgrade, and every page of the baseline. It stops at the first regression.
5. **Leaves you a branch to review**, like a colleague's pull request, with a list of what to look at.

## What makes it different

- **It runs locally.** Your code is never uploaded. Nothing pushes, pulls or touches your remotes.
- **It proves the app still works.** Tests and the baseline after every step, not a pull request you have to trust.
- **Laravel and PHP together.** Every lock it writes installs on both the PHP the servers run and the next one, so you deploy the code first and switch PHP after.
- **Your AI agent, your plan.** Claude Code, Codex, Gemini CLI or OpenCode, on your own subscription or API key. Gradus never sees your credentials, and never takes the agent's word: every fix is verified like any other change.
- **It asks when the choice is yours.** A package with no release for the new Laravel, a feature the agent cannot keep identical: it explains the options, recommends one, and waits.

## What it is not

- Not a service: there is no account, no upload, no cloud.
- Not magic: rules cover what is mechanical, the agent what is specific, and some changes are yours to make or approve. Gradus tells you which is which.
- Not for production: it works on a copy and never touches the original project.
- Not finished: 0.1 is a public preview. [Known limits](/docs/start/known-limits/) lists what it does not do yet.

Next: [what you need on your machine](/docs/start/requirements/).
