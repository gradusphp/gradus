# Releasing Gradus

Releases are built and signed on the maintainer's machine, with an offline release key (`bin/release-key`). CI never
builds or signs a release: `.github/workflows/release.yml` only verifies each published one.

Replace `0.1.1` with the version you release, and `/Volumes/KEY` with where `main.key` is.

## 1. Prepare

```sh
cd ~/Desktop/Progetti/WEB/laravel-upgrader
git switch main && git pull
git status                          # must be clean
grep "VERSION = " src/Console/Application.php   # must be '0.1.1-dev'
```

In `CHANGELOG.md`, turn `## [Unreleased]` (or `## [0.1.1] - Unreleased`) into `## [0.1.1] - YYYY-MM-DD`, then:

```sh
vendor/bin/phpunit
git commit -am "Gradus 0.1.1"
git push origin main
```

## 2. Tag

```sh
git tag -a v0.1.1 -m "Gradus v0.1.1"
git push origin v0.1.1
```

## 3. Build, sign and publish

Plug in the drive that holds `main.key`, then:

```sh
bin/release v0.1.1 --key=/Volumes/KEY/main.key   # asks for the key's passphrase
diskutil eject /Volumes/KEY
```

It runs the tests, builds `gradus.phar` for that version, writes its SHA-256, signs it, and creates the GitHub release
with the phar, its `.sha256` and `.sig`, and the two installers.

## 4. Check

```sh
gh run list --workflow=release.yml --limit 1     # the verification must pass
gh release view v0.1.1 --web
curl -fsSL https://github.com/gradusphp/gradus/releases/latest/download/install.sh | sh
gradus --version                                  # gradus 0.1.1
```

## 5. Open the next version

In `src/Console/Application.php` set `VERSION = '0.1.2-dev'` (or the next minor), and add `## [Unreleased]` at the
top of `CHANGELOG.md`:

```sh
git commit -am "Open 0.1.2-dev"
git push origin main
```

## If something goes wrong

- **Before `bin/release`**, a wrong tag: `git tag -d v0.1.1 && git push origin :refs/tags/v0.1.1`, fix, tag again.
- **A published release is broken**: never replace its files. Delete it (`gh release delete v0.1.1 --cleanup-tag`)
  only if nobody can have installed it yet; otherwise publish a fixed `0.1.2`.
- **`main.key` is lost or its passphrase forgotten**: sign with the backup key (`--key=…/backup.key`), then
  `bin/release-key generate main` again, commit the new public key and release: installs of older releases keep
  working, because they trust the backup key too.
- **A key may have been stolen**: release at once with the other key a version that no longer lists the stolen one
  in `data/release-keys.json` and both installers, and say so in a security advisory.
