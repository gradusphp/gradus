---
title: Il tuo primo upgrade
description: Da zero a un branch da rivedere, in quattro comandi.
sidebar:
  order: 3
---

Per un'app tipica conta un'ora o due; per la maggior parte del tempo Gradus lavora da solo.

## 1. Crea la copia di lavoro

```bash
gradus init ~/code/myapp --copy-database --php=8.1
```

**In `--php` devi dichiarare la versione di PHP che gira attualmente in produzione** (`php -v` sul server: per PHP 8.1.27 scrivi `8.1`). Non è la versione a cui vuoi arrivare: quella la sceglie Gradus, ed è la più recente supportata dal Laravel di arrivo tra quelle uscite da almeno sei mesi; se ne vuoi un'altra, la indichi con `--target-php` su `audit` e `upgrade`.

`--php` è **facoltativo ma consigliato**. Senza, Gradus usa la versione più bassa che il `composer.json` dell'app ammette: se in produzione hai una versione più alta, il piano partirebbe da un PHP che i tuoi server non usano. Usa lo stesso valore anche in `audit` e `upgrade`.

Puoi anche lanciarlo dalla cartella del progetto, senza percorso:

```bash
cd ~/code/myapp
gradus init --copy-database --php=8.1
```

La copia viene creata comunque accanto al progetto, in `~/code/myapp-upgrade`. **Da qui in poi si lavora nella copia**: alla fine `init` stampa i comandi da lanciare, a partire da `cd ~/code/myapp-upgrade`.

Se per sbaglio lanci un comando dalla cartella del progetto, Gradus se ne accorge: avvisa che quello è il progetto reale e lavora sulla sua copia. `upgrade` non parte mai su una cartella che non è una copia fatta da `init`. Gradus ricorda le copie in `.gradus/copy.json` dentro la copia e in `~/.config/gradus/copies.json`, mai nel progetto.

`init` **legge soltanto** `~/code/myapp`, e fa questo:

| Passo | Cosa succede |
|---|---|
| Copia | `git clone` in `~/code/myapp-upgrade` (`--into` per scegliere), sul branch su cui è il progetto. Il push dalla copia è disattivato. `.env`, `sftp-config.json` e i file non tracciati **non** vengono copiati; `composer.lock` e gli asset front-end compilati (`public/build`, `public/mix-manifest.json`) sì, e anche il piccolo file che lascia un installer web (`storage/installed`, `storage/install.lock`), senza il quale ogni pagina rimanderebbe all'installer. Una cartella `vendor/` tenuta in git viene tolta da git nella copia, con un commit a parte: dopo il merge, i server devono lanciare `composer install`. Vale lo stesso per le cache compilate di Laravel (`bootstrap/cache`): i server che le usavano lanciano `php artisan optimize`. Un progetto senza git: [vengono copiati i suoi file](#un-progetto-senza-git).|
| `.env` | Scritto per la copia: il suo database, `MAIL_MAILER=log`, `QUEUE_CONNECTION=sync`, i database Redis 14/15 con un prefisso proprio, `APP_URL` su una porta locale. Chiavi, segreti e token dei servizi esterni (Stripe, AWS, Pusher, Sentry…) sono **vuoti**, così la copia non può addebitare, inviare o sincronizzare niente. `JWT_SECRET` riceve un valore nuovo, solo suo. `APP_KEY` resta: i dati cifrati devono restare leggibili. Resta anche la password di un database separato per i test (`DB_TEST_PASSWORD`, `TEST_DB_PASSWORD`), se quel database è su questa macchina: senza, i test non potrebbero girare. I test della copia usano quindi, e svuotano, lo stesso database dei test del progetto: non lanciarli insieme. Restano anche i semplici numeri come `PASSWORD_CONFIRM_TIMEOUT`, che sono impostazioni e non segreti. I valori non vengono mai stampati. |
| Chiavi di Passport | Le app con Laravel Passport ricevono una coppia nuova in `storage/oauth-*.key`, solo per la copia e mai in un commit. La chiave privata del progetto non viene copiata, quindi i token di accesso emessi dal progetto non funzionano nella copia. |
| Database | Con `--copy-database`, il database del progetto viene esportato e caricato in `<database>_upgrade` (`--db-database` per dargli un nome). Il database del progetto viene solo letto; un database esistente non viene mai sovrascritto. Senza l'opzione, passa `--db-database=<una copia esistente>`. |
| Dipendenze | `composer install` dal lock del progetto, con il PHP che hai indicato. Se quel PHP non è installato, `init` propone prima di installarlo (vedi [Requisiti](/it/docs/start/requirements/#lasciale-installare-a-gradus)). |
| Migrazioni | Se il database copiato ha migration non ancora eseguite, `init` propone di lanciarle sul database della copia (`--migrate` le lancia senza chiedere). Altrimenti le pagine che usano quelle tabelle falliscono nella baseline e non vengono mai verificate. Il database del progetto non viene toccato. |
| Baseline | Le pagine che l'app risponde oggi. `init` trova la pagina di login (`/login`, oppure `--login-url`), crea un **utente di test** (`gradus@sandbox.invalid`) copiando un utente con privilegi del database copiato, con una password casuale salvata in `.gradus/test-user.json`, e fa login con quello. Quando la pagina di login è solo dedotta dal codice dell'app e lì non riesce a entrare nessuno, vengono registrate le pagine aperte a tutti, e `init` lo dice. I parametri delle rotte (`/contacts/{contact}`) prendono la prima riga della loro tabella. Dove ognuno vede solo i propri dati, usa [`--sign-in-as`](#app-dove-ognuno-vede-solo-i-propri-dati). |
| Controlli | Parte `doctor`, che propone di installare le versioni di PHP e le estensioni che servono ancora al piano. Sistema ciò che segna con ✗ prima dell'upgrade. |

La copia resta sul branch del progetto (`main`, `master`…) senza commit nuovi: la baseline registra l'app com'è **prima** dell'upgrade. Il branch dell'upgrade lo crea `upgrade`, al passo 3.

Lanciato in seguito, anche `doctor` propone di eseguire le migration in sospeso della copia (`--migrate` senza chiedere). Dopo non serve registrare di nuovo la baseline: `upgrade` la registra di nuovo sulla versione attuale prima di cambiare qualsiasi cosa.

Se un passo fallisce, `init` dice perché e tiene ciò che ha fatto; sistema la causa e rilancialo su una cartella nuova.

### App dove ognuno vede solo i propri dati

Finanza personale, social network, aree riservate: lì l'utente di test di Gradus non ha dati, quindi quasi tutte le pagine sarebbero vuote o risponderebbero 404, e la baseline proverebbe poco. Di' a `init` di entrare come un utente che ne ha, con id, email o username:

```bash
gradus init ~/code/myapp --copy-database --php=8.1 --sign-in-as=1
gradus init ~/code/myapp --copy-database --php=8.1 --sign-in-as=anna@example.com
```

Email e password di quell'utente cambiano solo nel database della copia, e gli vengono restituite quando l'upgrade finisce. Su una copia che esiste già, la stessa opzione funziona con `gradus baseline:record`.

## 2. Guarda il piano

```bash
gradus audit ~/code/myapp-upgrade --php=8.1
```

Sola lettura. Mostra i passi, i pacchetti che bloccano, le vulnerabilità note e le **decisioni** che vede già. Puoi rispondere subito: l'audit stampa le opzioni `--decide`.

## 3. Aggiorna

```bash
gradus upgrade ~/code/myapp-upgrade --php=8.1 --agent=claude
```

Su un nuovo branch, `gradus/laravel-<arrivo>`: `<arrivo>` è la major di Laravel a cui arrivi (`--target`, di default l'ultima), quindi da Laravel 10 a 12 nasce `gradus/laravel-12`. C'è **un solo branch per tutta l'esecuzione**, non uno per major: le major intermedie (10 → 11 → 12) sono passi su quel branch, ognuno con i suoi commit. `--branch` gli dà un altro nome. Il branch su cui era la copia resta com'è.

Un commit per ogni modifica. Per ogni passo:

1. **Dipendenze.** I pacchetti passano alla major che supporta l'arrivo, quelli abbandonati vengono sostituiti dal loro successore.
2. **Regole.** Modifiche al codice deterministiche, ognuna con il suo commit.
3. **Verifica.** I test, confrontati per nome con l'esecuzione prima dell'upgrade, e la baseline, pagina per pagina.
4. **L'agente**, solo quando qualcosa si è rotto: una causa alla volta, con le note di upgrade dei pacchetti stessi. Un tentativo che lascia meno problemi viene committato; uno che non lo fa viene annullato.

`--agent` è facoltativo ma consigliato: le sole regole bastano a molte app ([i nostri risultati](/it/docs/reference/tested-apps/)), ma non per il codice che ha solo la tua. Senza, l'esecuzione si ferma dove il codice va cambiato e dice cosa; lo sistemi tu e fai `--resume`.

### Mentre lavora

Una riga in fondo al terminale dice cosa sta girando (`Step 3/6 · Running the tests 41% · 32s`), con la percentuale quando si conosce (test, Composer, pagine, pacchetti) e l'ultima riga scritta dal programma. `-v` elenca anche ogni programma che Gradus lancia, con la sua durata; `-vv` ne mostra anche l'output (mai la password dell'utente di test). Lo stesso vale per `init`, `doctor` e `audit`. In CI o in una pipe non viene disegnato niente.

### Quando si ferma per una decisione

Alcune scelte spettano a te. Gradus spiega cosa ha trovato, elenca le opzioni con cosa cambia ognuna e ne consiglia una. In un terminale chiede lì per lì; altrimenti rispondi e riprendi:

```bash
gradus upgrade ~/code/myapp-upgrade --resume --decide=intervention-image=upgrade
```

Vedi [Decisioni](/it/docs/guides/decisions/).

### Quando si ferma

Dice perché, quali file cambiare e quali pagine li usano, e ogni commit fatto fin lì resta sul branch. In un terminale chiede se il tuo agente deve correggerli e proseguire; altrimenti finisce con il comando per farlo, `gradus upgrade … --resume --agent=…`. Vedi [Stop e ripresa](/it/docs/guides/resume/).

## 4. Rivedi e portalo nel tuo progetto

Alla fine il riepilogo elenca i commit, poi cosa rivedere prima del merge (in giallo): le decisioni prese, i pacchetti in fork, i commit dell'agente, le modifiche proposte ma non applicate, le differenze delle pagine (`.gradus/review/`), le migration nuove da eseguire in produzione. Poi **Good to know**: cosa ha fatto Gradus da solo e cosa tenere a mente più avanti (le deprecazioni rimaste per il prossimo PHP, quando alzare `config.platform.php`), niente che sia fallito. In fondo, tre passi: provalo, tienilo, fai pulizia.

**Finché il suo branch non è nel tuo progetto, l'upgrade esiste solo nella copia.** La copia è un clone del progetto, quindi il branch si porta con git, senza copiare file. Dal progetto:

```bash
cd ~/code/myapp
git fetch ~/code/myapp-upgrade gradus/laravel-12:gradus/laravel-12   # aggiunge il branch; i tuoi file e main non vengono toccati
git log --oneline main..gradus/laravel-12                              # leggilo commit per commit, come la pull request di un collega
git merge gradus/laravel-12                                            # oppure fai push e apri una pull request
```

Scrivi il nome del branch due volte (`nome:nome`): senza, git tiene i commit solo fino alla sua prossima pulizia, e `cleanup` non li considera salvati. Poi fai il deploy del codice, esegui le migration nuove indicate dal riepilogo (`php artisan migrate`), svuota le pagine compilate (`php artisan view:clear`: Blade non si accorge che un pacchetto è cambiato) e cambia il PHP dei server con quel deploy, come indica il riepilogo.

## 5. Fai pulizia

```bash
gradus cleanup   # nella copia, o nel progetto: trova la copia
```

Rimuove la cartella della copia, il database che `init` ha creato per lei (mai quello del progetto, né uno passato con `--db-database`; `--keep-database` lo tiene) e la voce della copia in `~/.config/gradus/copies.json`. Elenca tutto e chiede prima.

**Si rifiuta** finché la copia contiene lavoro che il progetto non ha: un branch il cui ultimo commit non è su nessun branch o tag del progetto, modifiche non committate, uno stash. In quel caso stampa il `git fetch` da lanciare (per un progetto senza git, `gradus export`) e non rimuove niente. Per rinunciare apposta a un upgrade, `gradus cleanup --discard-upgrade` chiede di scrivere il nome della cartella. Con `-n` non rimuove mai niente.

## Più app insieme

Puoi lanciare più upgrade insieme, un terminale per ogni app. Ogni copia ha la sua cartella, il suo database, il suo utente di test, il suo indirizzo locale e il suo prefisso Redis, quindi non si toccano tra loro. Un secondo lancio sulla **stessa** copia viene rifiutato finché il primo è al lavoro.

Tre cose da sapere:
- **Test che falliscono già.** Non vengono attribuiti all'aggiornamento. Se più della metà fallisce prima di ogni modifica, Gradus ti avvisa e mostra l'errore più comune: spesso manca solo un'impostazione nella copia, e senza i test l'aggiornamento è verificato molto meno.
- **Database dei test.** Se due app eseguono i test sullo stesso database (quello in `phpunit.xml`), i test di una lo svuotano mentre l'altra lo usa. Danne uno a ciascuna, oppure aggiornale una dopo l'altra.
- **Velocità.** Composer, i test e le pagine usano processore e memoria: oltre tre o quattro upgrade insieme si rallentano a vicenda, e una pagina che risponde troppo tardi può sembrare rotta.
- **Il tuo agente AI.** Ogni upgrade con `--agent` consuma il tuo piano per conto suo: due insieme raggiungono i limiti in metà tempo.

## Un progetto senza git

Le app vecchie spesso non sono mai state messe in git. **Mettere prima il progetto in git è la strada migliore**: un minuto di lavoro, e da lì in poi hai lo storico, un branch da unire e deploy sicuri. Controlla che `.gitignore` tenga fuori `.env`, i dump del database e i backup, poi:

```bash
cd ~/code/myapp
git init && git add -A && git commit -m "Prima dell'upgrade"
```

**Oppure lascia che Gradus copi i file.** `init` dice che il progetto non è in git, spiega quanto sopra e chiede se copiare i file e creare git solo nella copia (`--without-git` risponde sì negli script):

```bash
gradus init ~/code/myapp --copy-database --php=7.4 --without-git
```

Il progetto resta com'è. Restano fuori dalla copia, ed elencati dopo: `vendor` e `node_modules`, i file `.env` (i modelli come `.env.example` restano), i dump del database e i file SQLite, archivi e backup, chiavi e certificati, `storage/` (upload, log, cache: le cartelle vengono ricreate), le impostazioni di editor e di deploy (`.idea`, `.vscode`, `sftp-config.json`, `auth.json`), i link simbolici e i file oltre i 50 MB. La lista completa è in `.gradus/left-out.txt` nella copia. Da lì tutto funziona come con un progetto clonato: un commit per modifica, `--resume`, gli stessi controlli.

**Alla fine, esporta l'upgrade** invece di fare fetch del branch:

```bash
gradus export   # nella copia, o nel progetto: trova la copia
```

Scrive i file del branch di upgrade in `~/code/myapp-upgraded` (`--to` per sceglierla; non sovrascrive mai), senza `vendor/` né `.env`, e accanto `myapp-upgraded.diff` (il diff completo dal progetto com'era) e `myapp-upgraded.md`: i commit, e i file aggiunti, cambiati, rinominati e **cancellati**. Copiare una cartella sopra quella del server non cancella niente, quindi rimuovi anche lì quei file, poi lancia `composer install --no-dev` e le migration nuove. `cleanup` considera poi l'export come salvato; un commit fatto dopo no, finché non esporti di nuovo. `export` funziona anche sulla copia di un progetto con git, per un deploy caricando i file.

## Aprire la copia nel browser

Gradus serve la copia solo mentre registra o verifica, sull'indirizzo del suo `APP_URL` (`http://127.0.0.1:<porta>`, stampato da `init`), poi la spegne: negli altri momenti quell'indirizzo non risponde. `init` e `upgrade` finiscono dicendo come aprire la copia.

**Meglio: come fai girare l'app ogni giorno** (Valet, Herd, Docker…). La copia è una normale app Laravel in `~/code/myapp-upgrade`, per esempio `valet link myapp-upgrade && valet isolate php@8.5`. Imposta `APP_URL` nel suo `.env` per quell'indirizzo, insieme a ogni altra impostazione di host che la tua app legge (un `APP_DOMAIN` personalizzato, il dominio della sessione), e **rimettili com'erano prima di rilanciare Gradus**: la baseline è stata registrata con quelli, e link e redirect verso un altro indirizzo risulterebbero differenze.

**Oppure con il server di PHP**, sull'indirizzo che usa Gradus, con il PHP su cui è adesso la copia; fermalo prima di `upgrade`, `baseline:compare` o `verify`, che servono la copia da sé:

```bash
cd ~/code/myapp-upgrade
php artisan serve --port=60330   # la porta dell'APP_URL della copia
```

**Differenze che non dipendono dall'upgrade.** Su qualsiasi indirizzo: le chiavi dei servizi esterni che `init` ha svuotato (mappe, pagamenti, push… elencate da `init`) e la mail che finisce nel log. Per provare quelle pagine metti nel `.env` della copia una chiave **di test**, mai una che addebita o invia davvero. Su `127.0.0.1` in più: http invece di https (i servizi e le funzioni del browser che richiedono https vengono bloccati), e le impostazioni dell'app che non sono Laravel standard, come un dominio letto da una variabile diversa da `APP_URL`. Gradus non le cambia: controllale prima di dare la colpa all'upgrade.

Gli asset front-end compilati sono quelli del progetto; ricompilali (`npm run build`) se l'upgrade ha spostato pacchetti front-end.
