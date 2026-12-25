---
title: Stops and resume
description: Why a run stops, what is kept, and how to continue.
sidebar:
  order: 5
---

A run stops when it cannot go on safely. It always says why, and every commit made so far stays on the branch.

| Why it stopped | What to do |
|---|---|
| A [decision](/docs/guides/decisions/) is needed | `--resume --decide=<id>=<option>` |
| The agent ran out of attempts, or your plan's usage | Progress is committed. `--resume` when it is available again |
| Something Gradus cannot fix | Fix it by hand in the copy, committed or not, then `--resume`: your changes are verified as the fix |
| A PHP binary or extension is missing | `gradus php:install --for=<copy>`, then `--resume` |
| Without `--agent`, code needs changes | Make them, or add `--agent=…` to the resume |

```bash
gradus upgrade ~/code/myapp-upgrade --resume [--agent=claude]
```

When code has to change, Gradus asks in the terminal whether your AI agent should fix it and go on: answer yes, and nothing needs to be copied. If you answer no, or where nobody can answer (CI, `-n`), it ends with the commands to go on. Your agent gets the reported files and fixes them, and Gradus verifies the result and continues. It works in the copy only, on your own plan or API key. When it has stopped without progress, Gradus asks before giving it more attempts. Keep the copy, and do not start a new upgrade: everything done so far is there.

## What a stop tells you

- **Pages that broke**: the address, the error, and what changed.
- **Code that broke, even where no page shows it**: a class that no longer loads, or a file still using a package you chose to remove. Under each file, the pages and actions that use it, and which ones the baseline does not check:

```text
nexmo/laravel was removed, and the app still uses its classes in:
  - app/Http/Controllers/AppointmentController.php
    used at least by: POST /appointments
    not checked by the baseline, try it by hand once the file is fixed
```

The pages come from the app's routes: Gradus follows a file to its routes directly, or through one controller. For anything further away (a class used by another class, a queued job) it says that it cannot tell.

## Where it goes on from

The run's position is kept in `.gradus/upgrade-state.json`. If the stop was in verification, the uncommitted changes are verified as the fix, committed, and the run continues with the next step. If it was in dependencies, the step starts again. Decisions, the PHP a step was raised to, and the baseline of the run are kept too.

Two runs never work on the same copy at once: a second one is refused while the first is running.
