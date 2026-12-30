---
title: Requisiti
description: Cosa serve per il primo upgrade, cosa controlla e installa init per te, e come ricontrollare tutto con doctor.
sidebar:
  order: 2
---

| | A cosa serve | |
|---|---|---|
| **PHP 8.3+**, con l'estensione `sodium` (inclusa su macOS e Linux) | esegue Gradus; `sodium` verifica la firma di ogni release | obbligatorio |
| **Ogni versione di PHP del percorso** (es. 8.1 → 8.3 → 8.5) | ogni passo gira, e viene verificato, sul suo PHP | obbligatorio: `audit` mostra il piano |
| **Le estensioni PHP che servono all'app, su ognuna** (redis, gd, intl, imagick…) | senza, l'app non parte su quel PHP | obbligatorio |
| **git** | un commit per ogni modifica (il progetto può anche non essere in git: [vedi qui](/it/docs/start/first-upgrade/#un-progetto-senza-git)). Composer non serve: Gradus usa il suo, alla versione con cui è stato testato | obbligatorio |
| **Il server di database dell'app, in locale** (MySQL/MariaDB, PostgreSQL o SQLite) | la copia gira sulla sua copia del database | obbligatorio |
| `mysqldump` e `mysql` | `init --copy-database` su MySQL/MariaDB | per copiare il database |
| Redis, se l'app lo usa | l'app ci si collega (la copia usa database Redis suoi) | se l'app lo usa |
| La CLI di un agente, con login fatto: Claude Code, Codex, Gemini CLI o OpenCode | le correzioni di codice che le regole non sanno fare | consigliato |
| Node e npm | per ricompilare gli asset front-end dopo l'upgrade | facoltativo |

**In breve: [installa Gradus](#installare-gradus), poi lancia `init`.** Il resto non devi prepararlo a mano: `init` lo controlla e propone di installare le versioni di PHP e le estensioni che servono all'upgrade.

```bash
gradus init ~/code/myapp --copy-database --php=8.1   # --php: la versione di PHP attualmente in produzione
```

Il resto di questa pagina è il dettaglio, per quando manca qualcosa o preferisci installarlo tu. Cosa fa `init` passo per passo è in [Il primo upgrade](/it/docs/start/first-upgrade/).

## Non servono Valet, Herd, Docker né un web server

Per registrare la baseline e controllarla dopo ogni passo, Gradus serve la copia da solo con il server integrato di PHP (`php -S` su una porta locale libera, con il PHP del passo), un processo alla volta, fermato quando il controllo finisce. I test girano con `vendor/bin/phpunit`, anche loro sul PHP del passo. Valet o Herd servono solo per aprire la copia nel tuo browser.

## Cosa scarica Gradus, e a cosa si collega

Tutto gira sul tuo computer. Gradus non invia telemetria e non carica mai da nessuna parte il tuo codice o il tuo database.

| Cosa | Quando | Dove finisce |
|---|---|---|
| Le sue librerie (Symfony Console, Process e client HTTP, nikic/php-parser, composer/semver, Dompdf per i report PDF) | dentro `gradus.phar` | estratte una volta in `~/.cache/gradus/` |
| [Composer](https://getcomposer.org) 2.11.3, la versione con cui è stata testata ogni release di Gradus (`data/composer.json`), verificata con il suo SHA-256 | la prima volta che serve a Gradus (`init`, `doctor`, `audit`, `upgrade`) | `~/.cache/gradus/composer/` |
| [Rector](https://getrector.com) e [rector-laravel](https://github.com/driftingly/rector-laravel), alle versioni esatte con cui è stata testata ogni release di Gradus | la prima volta che un upgrade li usa, con Composer | `~/.cache/gradus/rector/`, mai nell'app |
| I pacchetti dell'app, alle versioni nuove | durante `upgrade`, da Composer, come farebbe `composer update` | la `vendor/` della copia |

| Servizio | A cosa serve |
|---|---|
| Packagist (`repo.packagist.org`, `packagist.org`) | versioni dei pacchetti, compatibilità con PHP e Laravel, vulnerabilità note (`audit`, `doctor`, `upgrade`) |
| GitHub | solo `self-update`, quando lo lanci; `propose-rule`, quando invii una proposta |
| getcomposer.org | il Composer di Gradus, scaricato una volta (`--composer=/percorso` usa il tuo, per una rete che non lo raggiunge) |
| Il tuo gestore di pacchetti (Homebrew, apt, dnf) | `php:install`, dopo averti mostrato i comandi |
| Il servizio del tuo agente AI | quello che l'agente legge nella copia va al suo fornitore, con il tuo account e alle sue condizioni. Gradus non vede mai le tue credenziali |

Dietro un proxy o un firewall, sono questi gli host da consentire. Le impostazioni di Composer (`COMPOSER_AUTH`, repository privati, mirror) vengono usate così come sono. La baseline e i test parlano solo con `127.0.0.1`.

## Installare Gradus

Un solo comando. Controlla che ci siano PHP 8.3+ e git (e propone di installare ciò che manca, dopo averti mostrato il comando), scarica `gradus.phar` dall'ultima release, ne verifica lo SHA-256 e [la firma](/it/docs/guides/security/#le-release-sono-firmate) e mette il comando `gradus` nel PATH. Non servono permessi di amministratore. Per PHP usa i pacchetti del sistema quando sono abbastanza recenti (Ubuntu 24.04+, Debian 13+, Homebrew su macOS) e aggiunge il PPA di Ondřej Surý sulle versioni di Ubuntu più vecchie. Composer non serve: Gradus scarica il suo al primo utilizzo.

```bash
curl -fsSL https://github.com/gradusphp/gradus/releases/latest/download/install.sh | sh
```

### Windows

Su Windows, Gradus gira dentro [WSL 2](https://learn.microsoft.com/it-it/windows/wsl/install), cioè Linux in una finestra del tuo PC. In PowerShell, come amministratore:

```powershell
wsl --install
```

Riavvia se richiesto, apri Ubuntu e lancia lì il comando di installazione qui sopra. Tieni il progetto nelle cartelle di Linux (`~/code/myapp`), non sotto `/mnt/c`: è molto più veloce. L'uso diretto da PowerShell non è ancora supportato.

Puoi leggere lo script prima di eseguirlo: [install.sh](https://github.com/gradusphp/gradus/blob/main/install/install.sh). Arriva con ogni release, accanto a `gradus.phar`, quindi l'installazione non dipende mai da questo sito. Per installare a mano, scarica `gradus.phar`, il suo `.sha256` e il suo `.sig` dall'ultima release, controlla il checksum e metti il file nel PATH come `gradus`; la firma la verificano l'installer e `self-update`, e a mano `bin/release-key verify gradus.phar` dal repository. Al primo avvio si estrae una volta sola in `~/.cache/gradus/`.

## Aggiornare Gradus

```bash
gradus self-update            # l'ultima release
gradus self-update --check    # dice solo se ce n'è una nuova
gradus self-update --rollback # torna alla versione di prima
```

Scarica la release da GitHub, ne verifica lo SHA-256 e la firma, la avvia una volta e solo allora la mette al posto del file vecchio, che viene conservato per `--rollback`. `--to=0.2.0` installa una release precisa, anche più vecchia. Gradus non controlla mai da solo se ci sono aggiornamenti: va online per questo solo quando lanci il comando. `gradus --version` mostra la versione che hai.

## Installare le versioni di PHP che servono all'app

`audit` mostra da quali versioni di PHP passa l'upgrade, e `doctor` dice quali mancano su questo computer, con le estensioni che servono all'app su ognuna. Entrambi seguono il piano che eseguirà `upgrade` (le major di Laravel senza una release sicura vengono attraversate insieme, e questo cambia le versioni di PHP lungo la strada) e, su una copia fatta da `init`, partono dal PHP che gli hai indicato.

### Lasciale installare a Gradus

```bash
gradus php:install --for=~/code/myapp-upgrade      # ciò che serve al piano della copia: versioni di PHP ed estensioni
gradus php:install 8.1 8.5 --ext=redis              # oppure indicale tu
```

Gradus prepara i comandi per il gestore di pacchetti del tuo sistema (Homebrew su macOS, apt con i pacchetti di Ondřej Surý su Ubuntu e Debian, dnf con quelli di Remi su Fedora e RHEL), **te li mostra e li esegue solo se dici sì**. Una versione di PHP installata così arriva con le estensioni che servono all'app. Versioni ed estensioni già presenti non vengono toccate; su un PHP delle formule ufficiali di Homebrew le estensioni vengono compilate con il suo `pecl`, così non si installa un secondo PHP della stessa versione accanto. Su Linux usano `sudo`, che chiede la password da solo: Gradus non la vede mai. Aggiungi `--dry-run` per vederli soltanto, `--yes` per gli script.

Di rado serve lanciarlo a mano: quando `init`, `doctor` o `upgrade` trovano mancante una versione di PHP o un'estensione, propongono la stessa cosa lì per lì, e `upgrade` riprende da dove si era fermato appena è installata. Ciò che non ha un pacchetto (per esempio un'estensione che nessun repository distribuisce) viene elencato da fare a mano.

Gradus trova da solo le versioni installate (Homebrew, Herd, Valet, `php8.x` su Debian/Ubuntu, `/opt/remi` di Remi); altrove, indicagli il binario con `--php-binary=8.1=/percorso/di/php`.

### Oppure installale tu

**macOS** (Homebrew):

```bash
brew install shivammathur/php/php@8.1 shivammathur/php/php@8.3 shivammathur/php/php@8.5
```

Il PHP più recente è un caso a parte: per Homebrew `php@8.6` è il suo `php` principale, quindi installarlo **sostituisce** la versione che hai lì, anche per il terminale e per Valet. Prima installa quella con il suo nome (`brew install php@8.5`). `gradus php:install` lo fa per te, e te lo dice prima di chiedere conferma.

**Ubuntu** ([PPA di Ondřej Surý](https://launchpad.net/~ondrej/+archive/ubuntu/php), tutte le versioni affiancate):

```bash
sudo add-apt-repository ppa:ondrej/php && sudo apt update
sudo apt install php8.1-cli php8.1-mysql php8.1-mbstring php8.1-xml php8.1-curl php8.1-zip php8.1-gd php8.1-intl
```

**Debian**: gli stessi pacchetti da [packages.sury.org](https://packages.sury.org/php/).

**Fedora, RHEL, Rocky, Alma** ([repository di Remi](https://rpms.remirepo.net/), affiancate in `/opt/remi`):

```bash
sudo dnf install php81-php-cli php81-php-mysqlnd php81-php-mbstring php81-php-xml php81-php-gd php81-php-intl
```

Ripeti per ogni versione del piano, e aggiungi le estensioni che usa l'app (redis, imagick…): su macOS con il `pecl install redis` di quel PHP, su Linux con il pacchetto `php8.1-redis` o equivalente. Chi usa Valet o Herd ha già le sue versioni di PHP: Gradus le trova.

## Partire, e controllare tutto

`init` è il primo comando di ogni upgrade. Controlla git, Composer e gli strumenti del database prima di iniziare e, se manca il PHP su cui gira oggi la tua app, propone di installarlo:

```bash
gradus init ~/code/myapp --copy-database --php=8.1
```

Alla fine lancia `doctor`, che controlla, per **ogni PHP del piano**, che il binario esista e abbia le estensioni che servono all'app (quelle richieste dai pacchetti in `composer.lock`, il driver del database, phpredis quando Redis gestisce cache, sessioni o code), più Composer, il `.env` della copia, la connessione al database, i test e la baseline. `doctor` non cambia niente senza chiedere: puoi rilanciarlo quando vuoi, per esempio dopo aver installato qualcosa a mano:

```bash
gradus doctor ~/code/myapp-upgrade --php=8.1
```

Una ✗ va sistemata prima dell'upgrade; un avviso è qualcosa da sapere. In un terminale, per le versioni di PHP e le estensioni mancanti propone anche di installarle (`--install-php` lo fa senza chiedere), e per le migration non ancora eseguite sul database della copia propone di lanciarle (`--migrate` senza chiedere; `upgrade` registra poi di nuovo la baseline prima di cambiare qualsiasi cosa). Poi: [Il primo upgrade](/it/docs/start/first-upgrade/).
