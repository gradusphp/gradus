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
| Qualcosa che Lockstep non sa correggere | Correggilo a mano nella copia, committato o no, poi `--resume`: le tue modifiche vengono verificate come correzione |
| Manca un binario PHP o un'estensione | `lockstep php:install --for=<copia>`, poi `--resume` |
| Senza `--agent`, il codice va cambiato | Cambialo, oppure aggiungi `--agent=…` alla ripresa |

```bash
lockstep upgrade ~/code/myapp-upgrade --resume [--agent=claude]
```

Il punto dell'esecuzione è salvato in `.lockstep/upgrade-state.json`. Se lo stop era nella verifica, le modifiche non committate vengono verificate come correzione, committate, e l'esecuzione continua con il passo successivo. Se era nelle dipendenze, il passo ricomincia. Vengono tenuti anche le decisioni, il PHP a cui è stato alzato un passo e la baseline dell'esecuzione.

Due esecuzioni non lavorano mai insieme sulla stessa copia: la seconda viene rifiutata finché la prima è in corso.
