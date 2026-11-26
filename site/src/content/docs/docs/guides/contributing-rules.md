---
title: Propose a rule
description: Every rule in Gradus was found on a real app. When your agent fixes something every app would need, you can send it, and everyone gets it with the next release.
sidebar:
  order: 9
---

Every rule in Gradus was found on a real app: an upgrade stopped on an error no rule covered, the agent fixed it, and the fix turned out to be one any app on those versions needs. Laravel 11's `rehashPasswordIfRequired()` came from an upgrade of BookStack, the Carbon 3 and `dispatch_now()` rules from upgrades of other real apps.

Your upgrades find these too. Anyone who uses Gradus can send what they find, and every rule sent makes the next upgrade easier for everyone else.

## What makes a rule

A fix is a rule when **any app on the same versions would need it**, not just yours:

- a method a Laravel contract added (every class that implements the contract needs it);
- an API a package renamed or removed, with a replacement that does the same thing;
- a default a new major changed, which the app can keep with one line.

A fix that only makes sense for your app is not a rule: your own business logic, your own package's API, your test data.

An example: one upgrade of BookStack from Laravel 8 to 13 produced 11 proposals. Five became rules: Flysystem 3's renamed disk methods, `Util::normalizePath()`, the translation loader's `loadPaths()`, laravel-dompdf's moved facade, and the DomCrawler test selectors. The others stayed with the agent. Some depended on how BookStack itself is built, such as its CommonMark extensions or its Whoops handler. Others could not keep the behavior identical in every app: `Schema::hasIndex()` adds the table prefix, where Doctrine did not.

A rule must also **keep the app's behavior the same**. That is what lets Gradus apply it without asking.

## How it works

1. **During the upgrade**, when your agent fixes something general, it also writes a short proposal. It writes it in general terms: the versions, the error, the fix, and why the behavior stays the same. It leaves out your code. Gradus keeps the proposal in the working copy (`.gradus/rule-proposals/`), and the end of `upgrade` tells you about it.
2. **You read it**:

   ```sh
   gradus propose-rule ~/code/shop-upgrade
   ```

   Each proposal is shown with whatever in it looks private: e-mail addresses, hosts and IP addresses, tokens, your app's own namespaces, file paths. You can edit it, send it or leave it.
3. **You send it**, if you want to. With the [GitHub CLI](https://cli.github.com) signed in, Gradus creates the issue for you. Without it, your browser opens the issue form, already filled in, and you submit it there.
4. **It is reviewed**: is it general, does it keep the behavior the same, is it safe? Then it becomes a rule, with its tests. Where it can, it becomes data rather than code, which is easier to check.
5. **Everyone gets it** with the next release: `gradus self-update`.

Did the agent fix something general without proposing it, or did you find one yourself? Write the proposal by hand:

```sh
gradus propose-rule ~/code/shop-upgrade --new
```

## What is sent, and what is not

- **Nothing is sent on its own.** Gradus sends no telemetry, and a proposal leaves your machine only when you say yes, as a GitHub issue. `--yes` sends without asking, and only with the GitHub CLI. It refuses a proposal that looks private.
- **Issues are public.** Before sending, remove anything that belongs to your app or your client. The check shows what looks private, but you are the one who knows your code.
- **Rules arrive only through releases.** A proposal never changes anyone's Gradus directly: rules are code that edits other people's projects, so each one is reviewed, tested and shipped in a release.

You can also open a [rule proposal](https://github.com/gradusphp/gradus/issues/new?template=rule-proposal.yml) on GitHub directly. The rules already in Gradus are listed in [Rules and data](/docs/reference/rules/).
