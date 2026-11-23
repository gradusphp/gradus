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
| Something Lockstep cannot fix | Fix it by hand in the copy, committed or not, then `--resume`: your changes are verified as the fix |
| A PHP binary or extension is missing | `lockstep php:install --for=<copy>`, then `--resume` |
| Without `--agent`, code needs changes | Make them, or add `--agent=…` to the resume |

```bash
lockstep upgrade ~/code/myapp-upgrade --resume [--agent=claude]
```

The run's position is kept in `.lockstep/upgrade-state.json`. If the stop was in verification, the uncommitted changes are verified as the fix, committed, and the run continues with the next step. If it was in dependencies, the step starts again. Decisions, the PHP a step was raised to, and the baseline of the run are kept too.

Two runs never work on the same copy at once: a second one is refused while the first is running.
