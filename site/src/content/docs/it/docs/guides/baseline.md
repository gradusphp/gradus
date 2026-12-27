---
title: La baseline
description: Come Gradus registra cosa mostra oggi la tua app, e confronta ogni pagina dopo ogni passo.
sidebar:
  order: 4
---

La maggior parte delle app vecchie ha pochi test. La baseline è la rete di sicurezza che copre il resto: ogni pagina che l'app risponde oggi, registrata prima di cambiare qualsiasi cosa, confrontata dopo ogni passo.

## Cosa viene registrato

La registra già `init`. Gradus elenca le rotte con `artisan route:list`, richiede ogni rotta GET che si può chiamare senza rischi e salva le risposte normalizzate in `.gradus/baseline`. Le rotte di logout, cancellazione e debug vengono saltate, e così le pagine il cui codice svuota o riempie di nuovo il database (`migrate:fresh`, `db:wipe`, un seeder…), qualunque sia il loro indirizzo. Le rotte con parametri (`/invoices/{invoice}`) prendono la prima riga della loro tabella, oppure il valore che indichi con `--param=invoice=31`, su `init` o `baseline:record`. In un'app dove ogni indirizzo comincia con l'azienda (`/{company_id}/invoices`), `--param=company_id=3` registra le pagine di quell'azienda. In un pannello Filament ogni risorsa chiama il suo parametro `{record}`: Gradus prende quello di ciascuna dalla tabella del suo modello, così vengono registrate anche le pagine di modifica e di dettaglio. Per una sola di loro indica l'indirizzo: `--param='admin/posts/{record}=12'`. Una pagina il cui record non può essere aperto dall'utente di test viene lasciata fuori. Se l'app rimanda ogni indirizzo a quello con la lingua (`/admin` → `/it/admin`), viene registrata anche quella pagina. Una pagina che fa uscire l'utente di prova viene individuata, e la registrazione riparte senza.

**Pagine su un dominio proprio.** Un pannello su `admin.example.com` (il `domain()` di Filament, `Route::domain()` di Laravel) non risponde all'indirizzo su cui Gradus serve la copia. Gradus chiede quelle pagine con quel nome, al server della copia: niente esce dal tuo computer. Le pagine su un dominio variabile (`{tenant}.example.com`) non si possono aprire, e `init` e `upgrade` le elencano.

**App che chiedono prima di scegliere qualcosa.** Alcune app non mostrano niente finché non scegli l'azienda o il team su cui lavorare, e lo tengono nella sessione. Indicalo con `--session=company_id=1`, su `init` o `baseline:record`. Se quasi tutte le pagine rimandano l'utente di test alla stessa pagina, Gradus lo dice e suggerisce l'opzione. I link che cambiano la scelta (`/change-company`, `/switch-team`) e le schermate di blocco vengono saltati.

**Con il login, come utente di test.** Gradus copia un utente attivo esistente con il massimo dei permessi, così la copia eredita ruoli e flag su cui l'app si basa. Riceve un'identità standard (`gradus@sandbox.invalid`, oppure `gradus-test-user@` il tuo dominio quando il pannello Filament fa entrare solo le email di quel dominio), una password **casuale** salvata in `.gradus/test-user.json` (permessi 0600, fuori da git), nessun dato personale e nessun segreto per l'autenticazione a due fattori. Viene rimosso quando l'upgrade finisce. Una password predefinita pubblicata sarebbe un login da amministratore aperto ovunque un utente di test restasse in giro: per questo non c'è. Quando un programma non può superare il form di login (un captcha, un secondo fattore, un form Livewire), è l'app stessa a far entrare l'utente di test, solo nella copia. Non ha dati suoi: in un'app dove ognuno vede solo le proprie cose (finanza personale, un social network) entra come un utente che ne ha, con `--sign-in-as=<id, email o username>`. Email e password di quell'utente cambiano solo nel database della copia, e alla fine gli vengono restituite.

**La pagina di login, anche da ospite.** Chi è già entrato viene mandato via dalla pagina di login, quindi Gradus la apre anche senza sessione e confronta quella: compare come `/login?gradus-guest`.

**Le rotte API chiamate dalle pagine dell'app.** Con il `CreateFreshApiToken` di Laravel Passport la sessione apre anche le API: Gradus manda il cookie e il token CSRF come fa il JavaScript dell'app, quindi vengono registrati anche i dati di tabelle ed elenchi. Le rotte API che accettano solo un token proprio rispondono con un redirect o un 401, e viene confrontato solo quello.

Gli export di fogli di calcolo (`.xlsx`) vengono registrati cella per cella. Gli altri file (PDF, immagini) vengono controllati solo nel tipo, perché contengono la data in cui sono stati creati.

## Cosa viene confrontato

Per default (`--baseline=full`) ogni pagina deve mostrare quello che mostrava prima: codice di stato, redirect e contenuto. È così che si trovano le rotture silenziose che i test non vedono: un numero che Carbon 3 ora calcola in modo diverso, un testo di mail riformulato da Laravel, un JSON con escape diversi.

Ciò che cambia da solo viene ignorato: token CSRF, nonce, hash degli asset, orologi, tempi relativi ("3 minuti fa"), date ricavate da oggi (il lunedì di questa settimana, il primo del mese), contatori di giorni, e pagine che differiscono tra due letture consecutive. Le liste che tornano in un altro ordine vengono segnalate come avviso, non come errore.

**Registrata di nuovo prima del primo passo.** Una baseline registrata giorni prima oggi differisce ovunque la data o i dati si siano spostati, senza nessuna modifica al codice. Per questo Gradus la registra di nuovo sulla versione attuale, un minuto prima di cambiare qualsiasi cosa. `--recorded-baseline` confronta invece con quella precedente.

`--baseline=status` confronta solo codici di stato, redirect ed errori: meno rumore per le app piene di contenuti che si muovono da soli, ma i cambiamenti silenziosi non si vedono. Usalo solo quando il confronto completo non si riesce a rendere stabile.

## Risultati

Dopo ogni passo, rotte rimosse, nuovi errori del server e cambi di stato sono errori, e lo è anche una pagina che un pacchetto aggiungeva da solo e la sua nuova versione non aggiunge più (il plugin di un pannello, che ora va registrato); il contenuto cambiato è una differenza da rivedere, con un diff per righe in `.gradus/review/`. `gradus page /la/pagina` mostra qualsiasi pagina come la vede l'utente di test, con gli errori che ha registrato.

**Che cosa è sparito da tutte le pagine.** Una pagina può rispondere e aver perso comunque il suo logo. Quando la maggior parte delle pagine mostrava un'immagine, un link o un breve testo prima dell'upgrade e adesso nessuna lo mostra, `upgrade` lo elenca alla fine, sotto *Good to know*. È qualcosa da guardare, non un errore: una nuova versione può mostrarlo in un altro modo. Gradus legge le pagine, non le guarda: un colore o un'impaginazione cambiati spettano ai tuoi occhi.

## Quando la baseline prova poco

Una pagina registrata come redirect, 404 o errore risulta "uguale" senza aver mostrato niente. Quando meno di metà delle pagine registrate ha mostrato il suo contenuto, `doctor` lo dice prima di partire, con la causa probabile, e `upgrade` lo ripete alla fine: *"This upgrade is barely verified"* se non sono girati nemmeno i test dell'app. I rimedi più comuni: un database con dati veri, oppure `--sign-in-as` con un utente che ne ha.

## Prima di registrare: i dati reali possono raggiungere persone reali

La registrazione visita ogni pagina GET sicura, e le app vecchie a volte mandano mail o chiamano API da rotte GET. `init` scrive un `.env` con le mail nel log, le code nel processo e le chiavi esterne vuote. Se prepari una copia a mano, fai lo stesso.
