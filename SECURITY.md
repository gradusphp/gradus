# Security policy

Gradus runs on your machine, reads your project and works on a copy of it. A security bug in Gradus can reach your
clients' code, so reports are welcome and taken seriously.

## Reporting a vulnerability

Please **do not open a public issue**. Instead, either:

- use GitHub's private reporting: **Security → Report a vulnerability** on
  [gradusphp/gradus](https://github.com/gradusphp/gradus/security/advisories/new), or
- write to **info@getgradus.dev** with "Security" in the subject.

Include what you can: the Gradus version (`gradus --version`), your operating system and PHP version, the command,
what happened and what you expected, and the smallest way to reproduce it. Never send real credentials, `.env`
files or a client's code: a made-up example is enough.

## What happens next

Gradus is maintained by one person, so these are commitments, not a service level:

- an acknowledgement within **7 days**;
- an assessment and, for a confirmed issue, a plan and a date for the fix;
- a fixed release, with a GitHub security advisory that credits you (unless you prefer not);
- public details only once a fixed release is out, or after 90 days if no fix is possible, agreed with you.

## Supported versions

Gradus is in public preview (0.x): fixes go into the latest release only. `gradus self-update` installs it.

## In scope

Anything that breaks one of Gradus's promises:

- Gradus writes to, or runs code from, the project it was pointed at (it only reads it), or overwrites a database it
  did not create;
- values from `.env` files, database credentials, your AI credentials or other secrets are printed, logged, stored
  or sent anywhere;
- the working copy reaches outside services (mail, payments, APIs) despite the `.env` Gradus writes for it;
- something in an app (file names, `composer.json`, route names, test output) makes Gradus run a command it should
  not (command injection), or makes your AI agent act outside the copy;
- `install.sh`, `install.ps1` or `self-update` accept a file that a Gradus release key did not sign;
- `propose-rule` sends something without your confirmation.

## Out of scope

- Vulnerabilities in the apps Gradus upgrades: `gradus audit` lists the ones it knows about.
- Vulnerabilities in third-party packages, Composer, Rector or your AI agent: please report them to their
  maintainers. If Gradus pins an affected version (`data/composer.json`, `data/rector/composer.lock`), tell us too.

## Verifying a release

Every release is signed on a maintainer's machine, with a key that never reaches GitHub. The installers and
`self-update` check the signature and refuse a release without a valid one. The trusted public keys are in
[`data/release-keys.json`](data/release-keys.json) and inside both installers. To check a downloaded
`gradus.phar` by hand, from a checkout of this repository: `bin/release-key verify gradus.phar` (with
`gradus.phar.sig` next to it).
