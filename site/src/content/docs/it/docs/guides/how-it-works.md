---
title: Come funziona un upgrade
description: Come si costruisce il piano, cosa succede in ogni passo, e le regole che Gradus applica da solo.
sidebar:
  order: 1
---

## Il piano

Una major di Laravel alla volta. PHP viene alzato solo quando la major successiva lo richiede, alla versione più alta supportata da entrambe le major, così ogni stato intermedio è una combinazione supportata. Alla fine PHP arriva alla versione più recente supportata dal Laravel di arrivo, oppure a `--target-php` se ne scegli una (deve ricevere ancora patch di sicurezza). Le date di rilascio sono in [Versioni supportate](/it/docs/reference/versions/).

Le major intermedie che non hanno nessuna release priva di vulnerabilità note vengono attraversate nello stesso passo della successiva, per esempio `Laravel 8 → 12 (via 9, 10, 11)`: Composer si rifiuta di installarle, e tanto non andrebbero mai in produzione. Le modifiche al codice vengono comunque applicate una major alla volta, un commit ciascuna, così una regressione si può far risalire alla sua major. Per verificare ogni major da sola, in una sandbox, passa `--allow-insecure-intermediate`.

I controlli sui pacchetti usano i metadati di Packagist di ogni pacchetto: i vincoli su `illuminate/*` e PHP, i conflitti, e le dipendenze che condivide con la release del framework di arrivo. I conflitti che emergono solo risolvendo l'intero albero vengono presi da una prova a vuoto di Composer. Un pacchetto con una parte JavaScript installata tramite npm resta a una major che quel JavaScript sa leggere: con un client Inertia 1 o 2, `inertia-laravel` va alla 2 e non alla 3, che lascerebbe bianca ogni pagina nel browser. Un pacchetto esteso da altri, come Filament, va alla major più bassa a cui arrivano tutti i plugin dell'app: non alla più recente, se un plugin si ferma prima.

Un'app può anche usare un pacchetto che non ha mai dichiarato, perché lo portava con sé un altro. Quando un aggiornamento lo farebbe sparire, da quel momento lo richiede l'app stessa, e il report finale lo segnala tra le cose da rivedere.

## Ogni passo

1. **Le regole che hanno bisogno della versione vecchia**, prima che si muova qualcosa (i nomi di rotta duplicati continuano a puntare alla rotta a cui puntano oggi).
2. **Dipendenze.** `laravel/framework`, i pacchetti trovati incompatibili e le versioni degli strumenti dello skeleton, poi un solo `composer update -W`. Composer non gira mai con `--no-security-blocking`.
3. **Regole di codice** per ogni major attraversata. Modificano i punti esatti trovati attraverso l'albero sintattico di PHP, così i diff restano minimi; ciò che trovano ma non possono cambiare con sicurezza viene elencato da rivedere.
4. **I passi PHP** risolvono il lock per il PHP più basso del passo e controllano che si installi su entrambe le versioni, così il codice può andare in produzione prima che i server cambino PHP. Quando nessun insieme di pacchetti copre entrambe le versioni (ogni release di `openspout/openspout` o `lcobucci/clock` gira solo su alcune versioni di PHP), il passo viene diviso: PHP 8.2 → 8.5 diventa 8.2 → 8.3 → 8.5.
5. **Verifica**: le migration portate dal passo (di un pacchetto, o scritte dal tuo agente) girano prima sul solo database della copia, e il riepilogo le elenca da eseguire in produzione con il deploy; poi vengono caricate tutte le classi dell'app (una che non si carica più viene segnalata anche se nessuna pagina e nessun test la usa; una classe dei test viene solo elencata da rivedere), test per nome, baseline pagina per pagina, codice rimasto su API rimosse, errori registrati dall'app.
6. **Il tuo agente AI**, se qualcosa si è rotto e c'è `--agent`. Vedi [Il tuo agente AI](/it/docs/guides/agent/).

L'esecuzione si ferma alla prima regressione che non riesce a correggere e lascia il branch con tutti i commit fatti fin lì. I test che svuotano il database (`RefreshDatabase`) girano solo su un database in memoria oppure con `--test-db-is-disposable`.

## Cosa cambia Gradus da solo

Le regole fanno modifiche deterministiche che non cambiano il comportamento, ognuna con il suo commit. Ogni regola è nata su un'app reale. Leggono le cartelle di Laravel e quelle che `composer.json` carica: i moduli in `packages/`, `Modules/` o altrove sono anch'essi codice dell'app. Vale anche per un'app divisa in pacchetti locali (repository `path`, come `packages/*` o `app-modules/*`): ciò che ognuno richiede si aggiorna nel suo `composer.json` (anche i file dei moduli che aggiunge il merge plugin di Composer, come con nwidart/laravel-modules), e Gradus non propone mai di toglierli.

- **Deprecazioni di PHP con [Rector](https://getrector.com)**, solo regole di compatibilità: parametri implicitamente nullable (8.4), `"${var}"` (8.2), `utf8_encode()` (8.2), backtick (8.5)… Ogni correzione vale anche sul PHP che i server lasciano. Le regole che possono cambiare il comportamento vengono solo proposte, come diff.
- **API di Laravel rimosse con [rector-laravel](https://github.com/driftingly/rector-laravel)**, selezionate: mail da Swift a Symfony (9), `$dates` → `$casts` (10), `$routeMiddleware` → `$middlewareAliases` (10), colonne spaziali (11)… La sua conversione `dispatch_now()` → `dispatch_sync()` è esclusa apposta: `dispatch_sync()` serializza i job in coda, la regola di Gradus li tiene nel processo.
- **Carbon 3**: `diffIn*()` ora restituisce float con segno; le chiamate vengono avvolte per tenere i risultati di Carbon 2. I valori letti da `config()` o `env()` (`addMinutes(config('x'))`) ricevono un `(int)`: Carbon 3 rifiuta le stringhe.
- **PHPUnit 12**: le annotazioni nei commenti diventano attributi, senza duplicare quelli già presenti.
- **PHP 8.5**: `PDO::MYSQL_ATTR_*` → `Pdo\Mysql::ATTR_*`, valido anche sui PHP precedenti.
- **Laravel 9**: `fideloper/proxy` e `fruitcake/laravel-cors` sostituiti dai middleware del framework; `facade/ignition` → `spatie/laravel-ignition`; la regola di validazione `password` → `current_password`; gli eventi Vue come `@selected="…"` protetti dalle nuove direttive Blade; `schema` di Postgres → `search_path`.
- **Sanctum 4, Cashier 15, Cashier Paddle 2, Telescope 5**: `ignoreMigrations()` sparisce, e un'app che lanciava le loro migration da `vendor/` ne riceve una copia sua.
- **Livewire 3**: i vecchi valori predefiniti restano in `config/livewire.php` (componenti in `App\Http\Livewire`), `wire:model` → `wire:model.live`, `.defer` sparisce, `@entangle` allo stesso modo, così i campi continuano ad aggiornarsi; `emit()` e `dispatchBrowserEvent()` → `dispatch()`, insieme ai listener JavaScript che ora ricevono gli argomenti in un'unica lista. Ciò che il codice non dice (dati che potrebbero non essere un array) resta all'agente.
- **Jetstream 3**: i componenti `<x-jet-…>` che l'app usa diventano file suoi, identici a prima.
- **Passport 11**: `Passport::routes()` sparisce, il pacchetto registra le rotte da sé. **Passport 13**: i middleware degli scope hanno nomi nuovi, quelli dell'app impostano le intestazioni in un modo che funziona anche sulle nuove risposte di Passport, i segreti dei client vanno convertiti in hash e le chiavi leggibili da altri utenti sono rifiutate; Gradus sistema quelle della copia e ti dà il comando per i tuoi server.
- **Laravel 10**: `DB::raw()` passato alle chiamate di connessione riceve la stringa SQL; un binding `'path.public'` → `usePublicPath()`; `ulid()` mantiene il nome della sua colonna; `Redirect::home()` → `route('home')`; i formatter e gli handler di log dell'app accettano il `LogRecord` di Monolog 3.
- **Laravel 11**: nomi di rotta duplicati, migrazioni di Passport, `unsignedDecimal()` e simili → `decimal()->unsigned()`, `getDoctrineSchemaManager()` → facade `Schema` (controlli su indici, colonne e tabelle, nomi delle tabelle; `registerDoctrineTypeMapping()` sparisce), codice che usa gli oggetti di Doctrine trovato per l'agente.
- **Laravel 12**: i modelli mantengono chiavi UUIDv4 ordinate (`HasVersion4Uuids as HasUuids`); `route('nome', '')`, che ora è un errore, dà lo stesso indirizzo di prima.
- **Filament 3, 4 e 5**: le modifiche dello script di upgrade ufficiale di Filament (`filament/upgrade`, a versioni fissate e dalla tua cache: nell'app non viene aggiunto nulla), sui file che usano Filament. I valori predefiniti che ha cambiato vengono elencati da rivedere. Per Filament 3 Gradus scrive anche il panel provider a partire da `config/filament.php`, con i plugin che l'app aveva, rinomina `canAccessFilament()` in `canAccessPanel()`, aggiorna nomi delle rotte, testi e notifiche nel codice dell'app e dichiara i pulsanti di creazione, modifica, dettaglio ed eliminazione che Filament 2 aggiungeva da solo; le viste di Filament 2 personalizzate dall'app vengono elencate; un tema personalizzato resta a te o al tuo agente IA.
- **Tipi delle proprietà**: una proprietà che una classe dell'app dichiara di nuovo prende il tipo che ha ora nella libreria (`$navigationIcon` di Filament 4), perché PHP pretende lo stesso. Queste regole sulle firme, e quelle di Filament, valgono anche per le copie locali fatte da Gradus, che poi vengono reinstallate.
- **Jetstream 2 e successivi**: `navigation-dropdown` diventa `navigation-menu`, e le pagine di autenticazione che ora nomina arrivano dai suoi stub.
- **Cashier 13 e 15**: una migration rinomina le colonne come dicono le loro guide (`stripe_plan` → `stripe_price`, `name` → `type`), solo dove ci sono ancora quelle vecchie.
- **Carbon 3**: `formatLocalized('%d %B')` diventa `translatedFormat('d F')`, o `format()` dove l'app non chiama mai `setlocale()`.
- **Laravel 11**: `AuthenticationException::redirectTo()` riceve la richiesta, negli exception handler che avevano copiato `unauthenticated()` di Laravel 10.
- **laravel-permission 5, 6, 7**: i permessi che tiene in cache, nel formato della versione vecchia, vengono svuotati nella copia, e il rapporto dice di lanciare `permission:cache-reset` sui server.
- **Laravel 13**: gli helper `array_first()`/`array_last()` → `Arr::first()`/`Arr::last()` (anche per PHP 8.5); i nuovi nomi delle viste di paginazione Bootstrap 3, con le copie pubblicate mantenute; gli observer che un model registra nel suo `boot()` vengono registrati subito dopo (`whenBooted()`), perché Laravel 13 rifiuta un model creato mentre la sua classe si avvia; dei dischi serviti allo stesso indirizzo solo quello che Laravel 12 serviva tiene `'serve' => true`; `'image'` resta di Intervention Image, dove il nuovo servizio immagini di Laravel ne prenderebbe il posto e romperebbe `Image::make()`.
- **Contratti**: i metodi che Laravel 9, 11 e 13 hanno aggiunto alle sue interfacce vengono aggiunti alle implementazioni dell'app, con la firma installata: un `rehashPasswordIfRequired()` vuoto per i suoi provider di utenti (nessun rehash, come prima), la colonna della password per `getAuthPasswordName()`.
- **Le stringhe del framework** riformulate da una major mantengono la traduzione dell'app.
- **I tipi di ritorno** che le librerie ora dichiarano vengono aggiunti agli override dell'app, altrimenti la classe non si carica più; un metodo che la libreria ha reso pubblico diventa pubblico anche lì.
- **Le costanti in `config/`** che un pacchetto non ha più vengono sostituite dal valore che avevano.
- **Flysystem 3** (Laravel 9): `getMimetype()`, `getTimestamp()` e `getSize()` su un disco Storage diventano `mimeType()`, `lastModified()` e `size()`, `getDriver()->getAdapter()` diventa `getAdapter()`, e `Util::normalizePath()` diventa `WhitespacePathNormalizer`. **Laravel 10**: i loader delle traduzioni che estendono `FileLoader` chiamano `loadPaths()`. **Pacchetti e test**: la `Facade` di laravel-dompdf diventa `Facade\Pdf`, e i selettori dei test come `[checked=checked]` diventano `[checked]` per il parser HTML5 di DomCrawler. Queste regole le ha proposte per primo un agente, durante un upgrade di BookStack.
- **I parametri** che le librerie aggiungono a un metodo che l'app sovrascrive (`createTestResponse($response, $request)` in Laravel 11, `validated($key, $default)`, `touch($attribute)`…) vengono aggiunti all'override, opzionali: il suo codice li ignora, come prima, e ogni chiamata esistente continua a funzionare.
- **I pacchetti** rinominati o abbandonati vengono sostituiti dal loro successore, a meno che l'app li usi e il successore abbia un'API diversa: allora restano a una versione compatibile, oppure decidi tu; i plugin di Composer che il lock usa vengono autorizzati.
- **Livewire 2 → 3**: per ciò che le regole lasciano, istruzioni al tuo agente, e un controllo che non resti nessuna API rimossa.
- **Una rete di sicurezza**: se una regola lasciasse un file PHP che non si legge più, il file torna com'era e viene elencato da rivedere.

L'elenco completo, generato, è in [Regole e dati](/it/docs/reference/rules/). Ogni voce delle guide ufficiali di upgrade di Laravel 9–13, e chi la copre, è in [Guide di upgrade di Laravel](/it/docs/reference/upgrade-guides/): ciò che nessuna regola può cambiare in modo sicuro (un comportamento cambiato, un'API usata in un modo che nessuna regola può riscrivere) viene cercato nel tuo codice dopo ogni passo ed elencato da rivedere, senza fermare l'upgrade. Le regole nuove nascono da upgrade come il tuo: quando il tuo agente corregge qualcosa che servirebbe a ogni app, [puoi proporlo](/it/docs/guides/contributing-rules/).

## Alla fine

Il codice deprecato rimasto per il PHP finale viene cercato con `php -l` (non viene eseguito niente dell'app): funziona oggi e si rompe alla prossima major di PHP. L'utente di test viene rimosso. Il riepilogo elenca tutto ciò che va rivisto.
