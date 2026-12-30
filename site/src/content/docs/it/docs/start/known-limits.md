---
title: Limiti noti
description: Cosa Gradus 0.1 non fa ancora, dove serve il tuo agente o servi tu, e su cosa è stato provato.
sidebar:
  order: 4
---

Gradus 0.1 è un'anteprima pubblica. Non tocca mai il tuo progetto, solo una sua copia, e quando non è sicuro si ferma invece di tirare a indovinare. Questi sono i limiti che conosciamo, così puoi capire prima di iniziare se riguardano la tua app.

## Quali app aggiorna

- **Da Laravel 8 in poi.** Un'app su Laravel 5, 6 o 7 deve prima arrivare a Laravel 8, seguendo la [guida di upgrade ufficiale](https://laravel.com/docs/8.x/upgrade). Da lì Gradus la porta fino a Laravel 13, insieme al suo PHP.
- **Solo app Laravel.** Lumen e i progetti che usano soltanto alcuni componenti `illuminate/*` non vengono aggiornati.
- **Solo la parte PHP.** Le dipendenze del front-end (npm, Laravel Mix, Vite) non vengono aggiornate. La copia mantiene gli asset compilati che ha, quindi le pagine si vedono come prima. Il passaggio da Mix a Vite in Laravel è facoltativo e resta a te.

## Dove serve il tuo agente, o servi tu

Le regole gestiscono ciò che si può cambiare con la garanzia dello stesso comportamento. Coprono 38 delle 149 voci delle guide di upgrade ufficiali da Laravel 9 a 13, e rector-laravel, Composer e i dati di Gradus coprono la maggior parte delle altre ([la tabella completa](/it/docs/reference/upgrade-guides/)). Ciò che nessuna regola può cambiare in modo sicuro va al [tuo agente AI](/it/docs/guides/agent/) con `--agent`, e il risultato viene verificato come ogni altra modifica:

- **Doctrine DBAL rimosso in Laravel 11**: i controlli su tabelle, colonne e indici passano da soli alla facade `Schema`. Il codice che usa gli oggetti di Doctrine (colonne, tipi, chiavi esterne) va riscritto.
- **Livewire 2 → 3**: i campi (`wire:model`, `@entangle`) e i vecchi valori predefiniti vengono convertiti dalle regole. Anche gli eventi (`emit()`, `dispatchBrowserEvent()`, `Livewire.on()` in JavaScript), tranne dove il codice non dice che cosa trasportano: quei punti restano al tuo agente, che riceve le istruzioni di migrazione, o a te, e Gradus controlla che non resti nessuna API rimossa.
- **Errori che trovano solo i tuoi test**: qualsiasi cosa cambiata da una libreria che nessuna regola copre ancora. Quando il tuo agente ne corregge uno, Gradus propone di [inviarlo come nuova regola](/it/docs/guides/contributing-rules/).

Senza `--agent`, l'upgrade si ferma al primo di questi casi, conservando tutti i commit fatti fino a lì. Lo correggi nella copia e riprendi con `--resume`. Tutte e quattro le app pubbliche su cui facciamo le prove (BookStack, Koel, Monica e Akaunting) si fermano a Laravel 8 → 12 senza un agente.

Alcune cose vengono **elencate da rivedere, mai modificate**:

- I form aperti tra le celle di una riga di tabella, nelle app i cui test inviano form: i browser li gestiscono, ma da PHP 8.4 in poi i test non ne trovano più i campi.
- I comportamenti che Laravel ha cambiato di proposito, come il timeout predefinito del client HTTP o le migration con `->change()`. Compaiono sotto "Review before merging".
- I parametri opzionali dichiarati prima di quelli obbligatori, deprecati da PHP 8. Correggerli cambia l'ordine dei parametri, e quindi tutte le chiamate.

## Cosa vedono i controlli

- **Le pagine che rispondono a richieste GET.** Il [baseline](/it/docs/guides/baseline/) confronta ogni pagina GET sicura, con l'accesso di un utente di test. I form che inviano dati, i job in background, i comandi pianificati e le email che mandano sono controllati solo dai tuoi test.
- **I dati che appartengono a un solo utente.** L'utente di test ha i permessi dell'utente che copia, non i suoi dati. In un'app dove ognuno vede solo le proprie cose (finanza personale, un social network) le pagine sui dati di altri rispondono 404 e gli elenchi sono vuoti: vengono confrontate, ma dimostrano poco. Lì passa a `init` l'opzione `--sign-in-as=<id, email o username>`.
- **App con un sottodominio per cliente.** Le pagine su un dominio fisso (`admin.tuaapp.it`) vengono aperte, ma quelle che esistono solo sul sottodominio di un cliente (`acme.tuaapp.it`, come con stancl/tenancy) non si possono aprire né confrontare. Registra le altre con `init --no-login` e per il resto affidati ai test dell'app.
- **I servizi esterni sono spenti nella copia.** Le email finiscono nel log, le code girano nel processo e le chiavi di pagamenti, mappe e notifiche push sono vuote. Le pagine che ne dipendono differiscono dalla produzione allo stesso modo prima e dopo l'upgrade: vengono confrontate, ma non dimostrano che l'integrazione funziona.
- **I test che svuotano il database** (`RefreshDatabase`) girano solo su un database in memoria, oppure con `--test-db-is-disposable` se il database della copia è uno che puoi perdere. Altrimenti Gradus si rifiuta di partire (`doctor` lo segnala prima), quindi configura un database di test in `phpunit.xml`.

## Non ancora: pulizia e impostazioni del database

Gradus sostituisce i pacchetti abbandonati e rimuove quelli assorbiti da Laravel, ma non cerca ancora ciò che un'app vecchia non usa più.

Queste sono le prossime cose previste:
- **Route rotte e pacchetti inutilizzati.** Le route che puntano a codice che non esiste più vengono elencate, e i pacchetti inutilizzati vengono cercati con prudenza. Questi ultimi vengono rimossi prima dell'upgrade solo se lo chiedi, ciascuno verificato.
- **Le impostazioni del database** che riducono la sicurezza o bloccano l'aggiornamento del server vengono segnalate: modalità strict spenta, `utf8` invece di `utf8mb4`, flag di MySQL rimossi.
- **Più avanti**, il codice probabilmente morto viene segnalato e rimosso solo dove scegli tu, e la modalità strict viene provata sulla copia.

L'ordine può cambiare in base ai riscontri: [apri una issue](https://github.com/gradusphp/gradus/issues) per dirci cosa ti serve.

## PHP 8.6

Gli upgrade arrivano a **PHP 8.5**, se non chiedi altro. Gradus sceglie il PHP più recente uscito da almeno sei mesi, perché a molti pacchetti serve quel tempo per supportarlo. PHP 8.6 è uscito a novembre 2026.

Per arrivare già a PHP 8.6, passa `--target-php=8.6` ad `audit`, `doctor` e `upgrade`. A dicembre 2026 lo abbiamo provato sulle 13 app di prova che finiscono senza agente: dieci sono arrivate in fondo, tre sono state fermate da pacchetti non ancora pronti (`ezyang/htmlpurifier`, `brianium/paratest` con il PHPUnit usato dall'app, `hoa/consistency`). Quando un pacchetto lo blocca, Gradus lo nomina, e i commit fino a PHP 8.5 sono già fatti.


## Database

`init --copy-database` copia i database MySQL, MariaDB e SQLite. Per PostgreSQL e SQL Server copia il database tu e indicalo con `--db-database`. Le app di prova usano MySQL e SQLite: PostgreSQL è supportato, ma non è ancora stato provato su un'app reale.

## Piattaforme

- **macOS e Linux** sono le piattaforme provate. Le nove app di prova vengono aggiornate su macOS, e BookStack e Koel ogni settimana su Linux, nella CI.
- **Su Windows, Gradus gira in [WSL 2](https://learn.microsoft.com/it-it/windows/wsl/install)**, cioè Linux dentro Windows, con lo stesso comando di installazione. Lo proviamo su Ubuntu, non dentro WSL. L'esecuzione diretta su Windows (PowerShell) non è ancora supportata: molte regole leggono i percorsi alla maniera di Unix e salterebbero del codice.

## Su cosa è stato provato

Prima di ogni release, Gradus aggiorna nove app reali usando la stessa build che installi (il `.phar`). Cinque sono app private, quattro sono pubbliche: BookStack, Koel, Monica e Akaunting. Partono da Laravel 8–12 e PHP 7.4–8.5. La tua app è diversa da tutte queste. Se Gradus si ferma dove non dovrebbe, o cambia qualcosa che non dovrebbe, [apri una issue](https://github.com/gradusphp/gradus/issues): è così che questa lista si accorcia.

Prima della 0.1.0 lo abbiamo provato, con le sole regole, anche su centinaia di app pubbliche prese da GitHub: [tutti i risultati](/it/docs/reference/tested-apps/), compresi i punti in cui si è fermato e ciò che i numeri non dimostrano.
