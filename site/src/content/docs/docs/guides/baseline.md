---
title: The baseline
description: How Gradus records what your app shows today, and compares every page after each step.
sidebar:
  order: 4
---

Most old apps have few tests. The baseline is the safety net that covers the rest: every page the app answers today, recorded before anything changes, compared after every step.

## What is recorded

`init` records it for you. Gradus lists the routes with `artisan route:list`, requests every GET route that is safe to call, and stores the normalized responses in `.gradus/baseline`. Logout, delete and debug routes are skipped, and so are pages whose code empties or refills the database (`migrate:fresh`, `db:wipe`, a seeder…), whatever their address. Routes with parameters (`/invoices/{invoice}`) take the first row of their table, or the value you give with `--param=invoice=31`, on `init` or `baseline:record`. In an app where every address starts with the company (`/{company_id}/invoices`), `--param=company_id=3` records that company's pages. In a Filament panel every resource calls its parameter `{record}`: Gradus takes each one's from the table of its own model, so the edit and view pages are recorded too. For one of them, give the address: `--param='admin/posts/{record}=12'`. A page whose record the test user may not open is left out. When the app sends every address to the one with the language (`/admin` → `/it/admin`), that page is recorded too. A page that signs the test user out is found, and the recording starts again without it.

**Pages on a domain of their own.** An admin panel at `admin.example.com` (Filament's `domain()`, Laravel's `Route::domain()`) does not answer on the address Gradus serves the copy on. Gradus asks for those pages by that name, from the copy's own server: nothing leaves your machine. Pages on a domain that changes (`{tenant}.example.com`) cannot be opened, and `init` and `upgrade` list them.

**Apps that ask to choose something first.** Some apps show nothing until you choose the company or team to work in, and keep it in the session. Give it to them with `--session=company_id=1`, on `init` or `baseline:record`. When most pages send the test user to the same page, Gradus says so and names the option. Links that change the choice (`/change-company`, `/switch-team`) and lock screens are skipped.

**Signed in, as a test user.** Gradus copies an existing active user with the most permissions, so the copy inherits whatever roles and flags the app relies on. It gets a standard identity (`gradus@sandbox.invalid`, or `gradus-test-user@` your domain when the Filament panel lets in only emails of that domain), a **random** password stored in `.gradus/test-user.json` (mode 0600, kept out of git), no personal data and no two-factor secret. It is removed when the upgrade completes. A published default password would be an open admin login wherever a test user survived: that is why there is none. When the login form cannot be passed by a program (a captcha, a second factor, a Livewire form), the app signs the test user in itself, on the copy only. It has no records of its own: in an app where each person sees only their own data (personal finance, a social network), sign in as a user who has some with `--sign-in-as=<id, email or username>`. That user's email and password change in the copy's database only, and are given back at the end.

**The login page, as a guest too.** Someone signed in is sent away from the login page, so Gradus also opens it without the session and compares that: it appears as `/login?gradus-guest`.

**API routes the app's own pages call.** With Laravel Passport's `CreateFreshApiToken`, the session also opens the API: Gradus sends the cookie and the CSRF token as the app's JavaScript does, so the data behind tables and lists is recorded too. API routes that accept only a token of their own answer with a redirect or a 401, and only that is compared.

Spreadsheet exports (`.xlsx`) are recorded cell by cell. Other files (PDFs, images) are only checked for their type, because they embed their creation time.

## What is compared

By default (`--baseline=full`) every page must show what it showed before: status code, redirect and content. That is what finds the silent breakage tests miss: a number Carbon 3 now computes differently, a mail text Laravel reworded, JSON escaped another way.

What changes on its own is left out: CSRF tokens, nonces, asset hashes, clocks, relative times ("3 minutes ago"), dates derived from today (this week's Monday, the first of the month), counters of days, and pages that differ between two reads. Lists that come back in another order are reported as a warning, not an error.

**Recorded again before the first step.** A baseline recorded days earlier differs today wherever the date or the data moved, without any change to the code. So Gradus records it again on the current version, a minute before anything changes. `--recorded-baseline` compares with the earlier one instead.

`--baseline=status` compares status codes, redirects and errors only: less noise for apps full of content that moves on its own, but silent changes go unseen. Use it only when the full comparison cannot be made stable.

## Results

After each step, removed routes, new server errors and status changes are errors, and so is a page a package added by itself and its new version does not (an admin panel's plugin that must now be registered); changed content is a difference to review, with a line diff in `.gradus/review/`. `gradus page /the/page` shows any page as the test user, with the errors it logged.

**What is gone from every page.** A page can answer and still have lost its logo. When most pages showed an image, a link or a short text before the upgrade and none shows it now, `upgrade` lists it at the end, under *Good to know*. It is something to look at, not an error: a new version may show it another way. Gradus reads the pages, it does not look at them: a color or a layout that changed is for your eyes.

## When the baseline proves little

A page recorded as a redirect, a 404 or an error compares as "the same" without having shown anything. When fewer than half of the recorded pages showed their content, `doctor` says so before you start, with the likely cause, and `upgrade` repeats it at the end: *"This upgrade is barely verified"* if the app's tests did not run either. The usual remedies: a database with real data, or `--sign-in-as` a user who has some.

## Before recording: real data can reach real people

Recording visits every safe GET page, and old apps sometimes send mail or call APIs from GET routes. `init` writes a `.env` with mail to the log, queues in the process and external keys blank. If you prepare a copy by hand, do the same.
