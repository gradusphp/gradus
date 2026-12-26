---
title: Your AI agent
description: What the agent does, what it is allowed to touch, and how Gradus keeps its usage small.
sidebar:
  order: 2
---

```bash
gradus upgrade ~/code/myapp-upgrade --php=8.1 --agent=claude      # or codex, gemini, opencode
```

With `--agent`, what rules cannot do goes to your own agent, through its official CLI, on your plan or API key. `gradus agents` lists the agents it finds; `gradus agents --test=claude` sends one a one-line prompt.

## What it gets

- **Known migrations** a step crosses (Livewire 2 → 3): the migration instructions and every place known to break.
- **Regressions after a step**: what broke, the page diffs, the errors the app logged, the failing tests, and the packages that moved.
- **The packages' own upgrade notes**: for every package moved across a major, the sections of its `UPGRADE.md` between the two majors, so the agent follows the authors' list instead of guessing.

## What it may do

Your AI agent only edits files. Where its CLI lets Gradus allow single commands, it may also run the app's tests (with the step's PHP) and `gradus page /the/page`, which shows a page as the test user (its status now and before the upgrade, the errors it logged) without the agent ever seeing the password.

Anything it changes in `composer.json`, `composer.lock`, `.env`, `vendor/` or Gradus's folder is put back, and its commits are undone. Changes to tests and migrations are listed for review. Where the agent's CLI supports it, reading `.env` and Gradus's folder is denied too.

**The agent's word is never taken.** After every attempt the step is verified again: tests, baseline, code left to migrate.

## How it works through a step

- **One cause at a time.** Hundreds of broken tests usually come from a handful of causes. Gradus groups the problems by cause and gives the agent the biggest one first, with the others listed for context.
- **Progress, not a fixed number of tries.** An attempt that leaves fewer problems and no new one is committed ("progress: 140 → 60 problems left"), so a later attempt cannot spoil it. One that does not is taken back, and the next attempt works on another cause.
- **Quick checks.** After an attempt, the tests that failed run first; when none of them passes yet, the whole suite is not run again for nothing.
- **Limits.** The run stops after `--agent-patience` attempts in a row without progress (default 2), or `--agent-attempts` in all (default 10). `--resume` picks up from the last progress.

On Monica, an open-source CRM, the first Laravel step went from 1,637 problems to 0 in a series of progress commits, each one verified.

## Keeping your plan's usage small

Each attempt is one session of your agent, so Gradus keeps it lean:

- the task holds only the cause to fix and one line per other problem;
- the full report and the packages' notes are reference files in `.gradus-brief/`, opened only when needed;
- the agent runs without your MCP servers, plugins, hooks and slash commands where its CLI allows it, since in our measurements they more than doubled the context of every turn;
- every attempt prints its time and tokens, and the run ends with the total.

The model is your agent's own setting: Gradus never chooses one.

## If something needs you

When the agent finds that keeping a feature identical is not possible (an API removed with no equivalent), it says so in a "Decision needed" section, and the run pauses like any other [decision](/docs/guides/decisions/). If you choose a package that Composer then refuses, the agent is told why and solves the problem without it.

When a fix it made is one every app on the same versions would need (a method a Laravel contract added, an API a package renamed), the agent also writes a "Rule proposal": in general terms, without your code. Gradus keeps it in the copy and tells you at the end; nothing is sent. You can read it and send it with [`propose-rule`](/docs/guides/contributing-rules/), so the next upgrade, yours or anyone's, gets it as a rule.
