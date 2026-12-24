---
title: Decisions
description: When Gradus pauses to ask, what the options mean, and how to answer in advance.
sidebar:
  order: 3
---

Some upgrades have no single right answer: a package with no release for the new Laravel, two packages that need different majors of a third one, a secure release that needs a newer PHP than the step runs on. Gradus does not pick for you. It pauses, explains what it found, lists the options with what each one changes for the app, its users and its security, and recommends one, saying why.

```text
Decision needed: intervention/image 2 (no release since May 2022) or its current major

The packages for the new Laravel (laravolt/avatar) need intervention/image ^4.0; the app is on 2.x …

Options:
  * upgrade: Move to intervention/image ^4.0 and adapt the code that uses it
      · The app's Image:: calls are rewritten for the new API (by the coding agent, verified by tests and baseline)
      · Generated images (resized photos, avatars) can differ in bytes: the baseline will show those pages
  - stay: Stay on intervention/image 2: the packages that need a newer one are kept as local forks
      · intervention/image 2 gets no more fixes, and it decodes the images users upload

Recommended: upgrade — security first: intervention/image 2 no longer gets fixes and it decodes files users upload.
Choose with: gradus upgrade --resume --decide=intervention-image=upgrade
```

## Answering

- **In a terminal**, the question is asked right there, the recommended option as default.
- **With `-n`, in CI or from an agent**, the run pauses and writes the same decision to `.gradus/decision.json`. Answer with `--decide=<id>=<option>`, several at once when a step has several.
- **In advance**: `audit` lists the decisions it can foresee, so an unattended run does not stop on them.

Every answer is kept for `--resume`, written in the step's commit ("Decided by the owner"), and listed in the final summary next to what was recommended.

## How the recommendation is chosen

Always in this order:

1. **Security first**: no unmaintained code that handles user input.
2. Packages maintained by their authors over forks.
3. Fewer changes your users can see.
4. Less code to change.

## What the options can do

- keep a package as a **local fork** in `packages/`, its Laravel and Symfony constraints widened, verified by tests and baseline (what it asks for moves to its next major, or becomes a fork too when it has no release for the new Laravel);
- **remove** it, or **replace** it with its successor;
- **require a new major**;
- run the step on a **newer PHP** (the servers switch with that deploy);
- **keep a package with no safe release**: every release has known vulnerabilities, and the app already runs one. Those advisories are written in `composer.json` as accepted (a new one blocks Composer again), and the package is listed to replace;
- **wait** for a fixed release, when what blocks a package is a security advisory just published (below);
- hand **guidance to the agent** for the code.

## A security advisory just published

Composer refuses releases with known vulnerabilities. When an advisory is a few hours old, that can block a package half of the Laravel apps use, only because the fixed release is not out yet. For advisories published in the **last 30 days**, with no fixed release the step can use, Gradus never proposes to remove the package. It shows the advisory, when it was reported, and two options:

- **wait** (recommended): the upgrade stops there, every finished step stays on its branch, and `gradus upgrade --resume` goes on by itself once the fixed release is out;
- **accept**: go on now, knowing the risk. Read the advisory first, and check whether your app exposes it. Only that advisory is written in `composer.json` (`policy.advisories.ignore-id`), a new one blocks Composer again, and the summary reminds you to take it out when the fix is out.

After 30 days a fix is no longer something to count on: Gradus offers the usual ways out (remove or replace the package, its code rewritten by your AI agent), and accepting the advisory stays possible.

`--fork-unmaintained` answers "fork" for every package without a release, for unattended runs. The known cases are in [Rules and data](/docs/reference/rules/#known-decisions).
