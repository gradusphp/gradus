---
title: Stop e ripresa
description: Perché un'esecuzione si ferma, cosa viene tenuto, e come continuare.
sidebar:
  order: 5
---

Un'esecuzione si ferma quando non può andare avanti con sicurezza. Dice sempre perché, e ogni commit fatto fin lì resta sul branch.

| Perché si è fermata | Cosa fare |
|---|---|
| Serve una [decisione](/it/docs/guides/decisions/) | `--resume --decide=<id>=<opzione>` |
| L'agente ha finito i tentativi, o l'uso del tuo piano | I progressi sono committati. `--resume` quando il piano è di nuovo disponibile |
| Qualcosa che Gradus non sa correggere | Correggilo a mano nella copia, committato o no, poi `--resume`: le tue modifiche vengono verificate come correzione |
| Manca un binario PHP o un'estensione | `gradus php:install --for=<copia>`, poi `--resume` |
| Senza `--agent`, il codice va cambiato | Cambialo, oppure aggiungi `--agent=…` alla ripresa |

```bash
gradus upgrade ~/code/myapp-upgrade --resume [--agent=claude]
```

Quando il codice va cambiato, Gradus chiede nel terminale se il tuo agente AI deve correggerlo e proseguire: basta rispondere sì, senza copiare niente. Se rispondi no, o dove nessuno può rispondere (CI, `-n`), finisce con i comandi per proseguire. L'agente riceve i file segnalati e li corregge, poi Gradus verifica il risultato e continua. Lavora solo nella copia, con il tuo piano o la tua chiave API. Quando si è fermato senza progressi, Gradus chiede prima di dargli altri tentativi. Tieni la copia e non avviare un nuovo upgrade: tutto quello che è stato fatto finora è lì.

## Cosa ti dice uno stop

- **Le pagine che si sono rotte**: l'indirizzo, l'errore e cosa è cambiato.
- **Il codice che si è rotto, anche dove nessuna pagina lo mostra**: una classe che non si carica più, o un file che usa ancora un pacchetto che hai scelto di rimuovere. Sotto ogni file, le pagine e le azioni che lo usano, e quali la baseline non controlla:

```text
nexmo/laravel was removed, and the app still uses its classes in:
  - app/Http/Controllers/AppointmentController.php
    used at least by: POST /appointments
    not checked by the baseline, try it by hand once the file is fixed
```

Le pagine vengono dalle rotte dell'app: Gradus risale da un file alle sue rotte direttamente, o attraverso un controller. Per ciò che è più lontano (una classe usata da un'altra classe, un job in coda) dice che non può indicarle.

## Da dove riprende

Il punto dell'esecuzione è salvato in `.gradus/upgrade-state.json`. Se lo stop era nella verifica, le modifiche non committate vengono verificate come correzione, committate, e l'esecuzione continua con il passo successivo. Se era nelle dipendenze, il passo ricomincia. Vengono tenuti anche le decisioni, il PHP a cui è stato alzato un passo e la baseline dell'esecuzione.

Due esecuzioni non lavorano mai insieme sulla stessa copia: la seconda viene rifiutata finché la prima è in corso.
