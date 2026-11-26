# Contributing to Gradus

Every rule in Gradus was found on a real app. Yours will find new ones, and every user can make Gradus better for
everyone else. Thank you for helping.

## Ways to contribute

**Propose a rule.** This is the most useful contribution. When your AI agent fixes something that any app on the same
versions would need, Gradus keeps a short proposal in the working copy. `gradus propose-rule <copy>` shows it, with
whatever in it looks private, and sends it as an issue only when you say yes. You can also
[open one by hand](https://github.com/gradusphp/gradus/issues/new?template=rule-proposal.yml). A good rule keeps the
app's behavior the same: see [Propose a rule](https://getgradus.dev/docs/guides/contributing-rules/).

**Report a bug.** Open an issue with:
- `gradus --version`, your operating system and PHP version;
- the command you ran, what happened and what you expected;
- the output, with `-v` if you can.

Leave out anything private: `.env` values, credentials, your clients' code, hostnames. A made-up example is enough.

**Report a vulnerability** privately, never in a public issue: see [SECURITY.md](SECURITY.md).

**Improve the documentation or a translation.** The site is in English and Italian (`site/`); both languages change
together.

**Send code.** For anything bigger than a small fix, open an issue first, so we agree on the approach before you
spend time on it.

## Pull requests

Before your first pull request is merged, a bot asks you to agree to the
[Contributor License Agreement](CLA.md). You keep the copyright of your work. The agreement lets Gradus include it
under its license and in its paid edition.

What a change needs:

- **Tests pass**: `composer install`, then `vendor/bin/phpunit`. New behavior comes with its test.
- **Gradus's rules hold** (details in [AGENTS.md](AGENTS.md)):
  - the project Gradus is pointed at is only read; changes happen on the working copy;
  - a rule changes code only where it keeps the app's behavior the same, and lists for review what it cannot change
    safely;
  - facts about versions and packages belong in `data/` rather than in PHP code;
  - output stays in English;
  - the code also works from the `.phar`: never write into Gradus's own folder;
  - your AI credentials are never read, stored or forwarded.
- **A new code rule** has its entry in `data/code-rules.json` (when it runs, what it changes, why the behavior stays the
  same; a test checks this) and is tried on a real app if you have one.
- **The documentation follows**: README, `docs/first-run.md`, the site in both languages (`site/src/content/docs`), and
  the Italian CLI strings in `site/src/i18n/cli.it.json` when a command or option changes. `cd site && npm run build`
  regenerates the reference pages.
- **No secrets** in commits, fixtures or test output.

## Development

```sh
composer install
bin/gradus audit tests/fixtures/laravel10-minimal --php=8.3
vendor/bin/phpunit
php -d phar.readonly=0 bin/build-phar        # build/gradus.phar
GRADUS_ALLOW_UNSIGNED=1 GRADUS_DOWNLOAD_URL="file://$PWD/build" sh install/install.sh   # install your build
```

The site: `cd site && npm install && npm run dev`.

## Licensing

Gradus is released under the [Functional Source License 1.1, Apache 2.0 Future License](LICENSE.md). Contributions
are accepted under the [CLA](CLA.md).
