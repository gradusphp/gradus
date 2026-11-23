---
title: Requisiti
description: Cosa installare prima del primo upgrade, e come controllare tutto con doctor.
sidebar:
  order: 2
---

| | A cosa serve | |
|---|---|---|
| **PHP 8.3+** | esegue Lockstep | obbligatorio |
| **Ogni versione di PHP del percorso** (es. 8.1 → 8.3 → 8.5) | ogni passo gira, e viene verificato, sul suo PHP | obbligatorio: `audit` mostra il piano |
| **Le estensioni PHP che servono all'app, su ognuna** (redis, gd, intl, imagick…) | senza, l'app non parte su quel PHP | obbligatorio |
| **Composer 2.2+** e **git** | dipendenze, e un commit per ogni modifica | obbligatorio |
| **Il server di database dell'app, in locale** (MySQL/MariaDB, PostgreSQL o SQLite) | la copia gira sulla sua copia del database | obbligatorio |
| `mysqldump` e `mysql` | `init --copy-database` su MySQL/MariaDB | per copiare il database |
| Redis, se l'app lo usa | l'app ci si collega (la copia usa database Redis suoi) | se l'app lo usa |
| La CLI di un agente, con login fatto: Claude Code, Codex, Gemini CLI o OpenCode | le correzioni di codice che le regole non sanno fare | consigliato |
| Node e npm | per ricompilare gli asset front-end dopo l'upgrade | facoltativo |

## Non servono Valet, Herd, Docker né un web server

Per registrare la baseline e controllarla dopo ogni passo, Lockstep serve la copia da solo con il server integrato di PHP (`php -S` su una porta locale libera, con il PHP del passo), un processo alla volta, fermato quando il controllo finisce. I test girano con `vendor/bin/phpunit`, anche loro sul PHP del passo. Valet o Herd servono solo per aprire la copia nel tuo browser.

## Installare le versioni di PHP

Su macOS con Homebrew:

```bash
brew install shivammathur/php/php@8.1 shivammathur/php/php@8.3 shivammathur/php/php@8.5 mysql composer
```

Lockstep trova da solo i binari di Homebrew, Herd e Valet, e i pacchetti `php8.x` di Debian/Ubuntu. Altrove, indicagli il binario: `--php-binary=8.3=/percorso/di/php`. Le estensioni sono per ogni PHP: lancia `pecl install redis` con il `pecl` di quel PHP.

## Installare Lockstep

Scarica `lockstep.phar` dall'ultima release, controllalo con il suo `.sha256` e mettilo nel `PATH`:

```bash
chmod +x lockstep.phar && sudo mv lockstep.phar /usr/local/bin/lockstep
lockstep --version
```

Al primo avvio si estrae una volta sola in `~/.cache/lockstep/`.

## Controllare tutto

`init` controlla git, Composer e gli strumenti del database prima di iniziare. Alla fine lancia `doctor`, che controlla, per **ogni PHP del piano**, che il binario esista e abbia le estensioni che servono all'app (quelle richieste dai pacchetti in `composer.lock`, il driver del database, phpredis quando Redis gestisce cache, sessioni o code), più Composer, il `.env` della copia, la connessione al database, i test e la baseline. Puoi rilanciarlo quando vuoi:

```bash
lockstep doctor ~/code/myapp-upgrade --php=8.1
```

Una ✗ va sistemata prima dell'upgrade; un avviso è qualcosa da sapere.
