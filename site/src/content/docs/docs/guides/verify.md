---
title: Verify a change made elsewhere
description: Run the same checks on an upgrade made by Laravel Shift, a colleague or a manual composer update.
sidebar:
  order: 6
---

```bash
git checkout shift-12345            # a Laravel Shift pull request, a colleague's branch, a manual composer update
lockstep verify . --base=main -o verify.md
```

`verify` checks a change the tool did not make, with the same checks as `upgrade`:

1. installs the base's lock and runs the tests there;
2. installs the change's lock and compares the tests by name: new failures, and tests that stopped running;
3. compares the baseline recorded on the base (pages that already differ on the base are not blamed on the change);
4. looks for code still using an API the change's packages removed, and for errors the app logged;
5. checks that the lock installs on the PHP the change claims to support.

Nothing is committed; the copy ends on the branch it was on. `-o` writes the report as Markdown, ready to paste into the pull request.

It works well alongside other upgrade tools: they make the change, Lockstep shows whether the app still behaves the same.
