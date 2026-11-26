---
title: Privacy
description: What personal data Gradus and getgradus.dev handle, why, and your rights.
prev: false
next: false
---

_Last updated: 26 November 2026_

Gradus is built to keep your code and your clients' data on your machine. This page covers the software, this website,
the Enterprise waitlist and the messages you send us.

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

## The Enterprise waitlist

The waitlist form on the home page asks for your email address and, if you want, how many apps you look after, how
many people are in your team, which planned features you would use and what is missing.

- **Where it goes**: the form is sent to our own address on getgradus.dev (a Cloudflare function), which passes it
  to **Brevo** (Sendinblue SAS, France), our processor for the waitlist. Brevo stores the data in the EU and sends the
  emails. No script from Brevo or anyone else runs on this site.
- **Double opt-in**: you are added only after you click the link in the confirmation email.
- **Why**: to tell you when Gradus Enterprise is ready. Your answers help decide what to build.
- **Legal basis**: your consent (art. 6(1)(a) GDPR), given with the checkbox and confirmed by email. You can withdraw
  it at any time with the link in every email, or by writing to us.
- **How long**: until Enterprise is released and you have been told, or until you leave the list, whichever comes
  first; then your data is deleted.

## Messages

When you write to info@getgradus.dev, we receive your email address, your name if you include it, and what you
write, and use them only to answer you (art. 6(1)(b) GDPR), for as long as that takes. Only the provider that hosts
our mailbox sees them, as our processor.

We never sell or share your data, and never add you to a newsletter you did not ask for.

## Your rights

You can ask to see, correct or delete your data, to restrict or object to its use, to receive it in a portable form,
and to withdraw your consent. Write to info@getgradus.dev. You can also lodge a complaint with a data protection
authority; in Italy, the [Garante per la protezione dei dati personali](https://www.garanteprivacy.it).

## Changes

If this page changes, the date at the top changes too. Significant changes are noted in the
[changelog](https://github.com/gradusphp/gradus/blob/main/CHANGELOG.md).
