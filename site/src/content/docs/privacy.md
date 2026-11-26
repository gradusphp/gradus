---
title: Privacy
description: What personal data Gradus and getgradus.dev handle, why, and your rights.
prev: false
next: false
---

_Last updated: 26 November 2026_

Gradus is built to keep your code and your clients' data on your machine. This page covers the software, this website,
and the messages you send us.

## Who is responsible

Nicola Paola, maintainer of Gradus, is the controller of the personal data described here. Contact:
**info@getgradus.dev**.

## The Gradus software

Gradus runs on your computer. It has no account, sends no telemetry, and never uploads your code, your database or
your `.env` files to us. We receive nothing from it.

It connects only to the services listed in
[what Gradus downloads and connects to](/docs/start/requirements/#what-gradus-downloads-and-what-it-connects-to):
Packagist, getcomposer.org, GitHub (only for `self-update`, and for `propose-rule` when you send a proposal), and your
package manager when you ask it to install PHP. Those services see the connection (your IP address) under their own
terms. If you use `--agent`, your AI agent talks to its own provider under your account and that provider's terms: Gradus
never reads, stores or forwards your AI credentials.

## Rule proposals and issues

A rule proposal or a bug report you send becomes a **public** GitHub issue, under your GitHub account and
[GitHub's privacy statement](https://docs.github.com/site-policy/privacy-policies/github-general-privacy-statement).
Gradus shows you what looks private before anything is sent, and sends nothing without your yes. If you want an
issue of yours removed, write to us.

## This website

getgradus.dev has no cookies, no analytics and no tracking, and loads no fonts or scripts from other sites. Your
browser remembers your light or dark theme choice locally; it is never sent to us.

The site is served by Cloudflare. To deliver pages and protect them from attacks, Cloudflare processes technical data
such as your IP address and browser type, under
[Cloudflare's privacy policy](https://www.cloudflare.com/privacypolicy/). We do not use that data to identify you.

## Messages and the Enterprise waitlist

When you write to info@getgradus.dev, including to join the Gradus Enterprise waitlist, we receive your email
address, your name if you include it, and what you write.

- **Why**: to answer you, and, for the waitlist, to tell you when Gradus Enterprise is ready. Your answers about
  your team and the features you would use help decide what to build.
- **Legal basis**: your request (art. 6(1)(b) GDPR) and, for the waitlist, your consent (art. 6(1)(a)), which you can
  withdraw at any time.
- **How long**: as long as needed to answer you; waitlist addresses until Enterprise is released and you have been
  told, or until you ask us to remove them, whichever comes first.
- **Who else**: only the provider that hosts our mailbox, as our processor. We never sell or share your data, and
  never add you to a newsletter you did not ask for.

## Your rights

You can ask to see, correct or delete your data, to restrict or object to its use, to receive it in a portable form,
and to withdraw your consent. Write to info@getgradus.dev. You can also lodge a complaint with a data protection
authority; in Italy, the [Garante per la protezione dei dati personali](https://www.garanteprivacy.it).

## Changes

If this page changes, the date at the top changes too. Significant changes are noted in the
[changelog](https://github.com/gradusphp/gradus/blob/main/CHANGELOG.md).
