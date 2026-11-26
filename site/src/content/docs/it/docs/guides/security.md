---
title: Sicurezza e privacy
description: Cosa legge Gradus, cosa non tocca mai, e cosa esce dal tuo computer.
sidebar:
  order: 8
---

## Il tuo progetto viene solo letto

`init` clona il progetto con git; ogni modifica avviene nella copia. Il push dalla copia è disattivato, e Gradus non fa mai push, pull né accede ai remote. `.env`, i file di deploy degli editor (`sftp-config.json`) e i file non tracciati non vengono copiati.

I comandi lanciati per sbaglio sul progetto lavorano invece sulla sua copia, e lo dicono; `upgrade` rifiuta qualsiasi cartella che non sia una copia fatta da `init`.

## La copia non può raggiungere il mondo esterno

Il `.env` della copia manda le mail nel log, esegue le code nel processo, usa database Redis suoi e ha vuote tutte le chiavi, i segreti e i token dei servizi esterni: non può addebitare una carta, mandare un messaggio o sincronizzare niente. Il database è una copia; quello del progetto viene solo letto, e un database esistente non viene mai sovrascritto. I valori del `.env` non vengono mai stampati.

## Le release sono firmate

Ogni release viene costruita e firmata sul computer di un manutentore, con una chiave che non arriva mai su GitHub. Gli installer e `self-update` installano una release solo se porta una firma valida di una delle chiavi scritte al loro interno. Un account GitHub rubato o un server di build compromesso non possono pubblicare un Gradus che si installi.

Viene controllato anche lo SHA-256 accanto a ogni release, ma quello rileva solo un download rovinato: chi può cambiare una release può cambiare anche il suo checksum. Le automazioni del repository seguono la stessa attenzione: action fissate a commit precisi, token con i permessi minimi, aggiornamenti delle dipendenze solo dopo una settimana dalla loro uscita.

Hai trovato una vulnerabilità? Segnalala in privato, mai in una issue pubblica, come descritto in
[SECURITY.md](https://github.com/gradusphp/gradus/blob/main/SECURITY.md).

## Cosa esce dal tuo computer

- **I metadati dei pacchetti**: Packagist e i suoi advisory di sicurezza, per controllare pacchetti e vulnerabilità.
- **Le date di rilascio**, da endoflife.date, solo con `data:sync`.
- **Ciò che il tuo agente manda al suo fornitore**, se usi `--agent`: l'agente lavora sulla copia come farebbe per te, con il tuo piano e alle condizioni del suo fornitore. Gradus non legge, non salva e non inoltra mai le tue credenziali AI.
- **Una proposta di regola**, solo se la invii tu con [`propose-rule`](/it/docs/guides/contributing-rules/): una issue pubblica su GitHub che leggi, e puoi modificare, prima di dire sì.

Nient'altro. Niente telemetria, niente account.

## L'utente di test

Una copia di un utente con privilegi, con una password casuale salvata con permessi 0600 e fuori da git, mai stampata e mai data all'agente. Viene rimosso quando l'upgrade finisce. Gradus si rifiuta di crearlo quando `APP_ENV=production`.

## Cosa può toccare l'agente

Solo i file dell'app. Le modifiche a `composer.json`, `composer.lock`, `.env`, `vendor/` e alla cartella di Gradus vengono ripristinate. Dove la CLI dell'agente lo consente, gli è vietato leggere `.env` e la cartella di Gradus. Ogni modifica viene verificata prima del commit.
