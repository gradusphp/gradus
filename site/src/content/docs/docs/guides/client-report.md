---
title: Audit and client report
description: The read-only audit, and a report for clients who do not read code, with an effort estimate.
sidebar:
  order: 7
---

```bash
lockstep audit ~/code/myapp-upgrade --php=8.1
```

The audit is read-only: it never writes to the project or runs its code. It shows the upgrade plan, every package checked against the target, the known vulnerabilities (`composer audit`) and a risk score. Output as `console` (default), `markdown`, or `json` for CI and agents (a stable, versioned format).

## A report for your client

```bash
lockstep audit ~/code/myapp-upgrade --php=8.1 -f pdf -o report.pdf \
  --lang=en --prepared-by="Your agency" --client="Their company" --logo=logo.png --rate=80
```

Written for readers who do not read code: urgency in plain words, why it matters, the proposed steps and, when you ask for it, the effort estimate. Vulnerability counts in the summary only include packages that are deployed; dev-only tools are listed apart. A technical appendix lists every package and advisory. Available in English and Italian.

**The hours estimate is off by default**, since a report is often shown to a client before a quote is agreed. `--estimate` adds it: a range of hours per phase. `--rate` also adds amounts (and turns the estimate on by itself), as does `--estimate-config`. The same goes for `-f json`: without `--estimate`, `estimate` is `null`.

The effort coefficients are in `data/estimate.json`. Tune a copy to your team's history and pass it with `--estimate-config`. The estimate is a starting point for a quote, to be reviewed by a person.
