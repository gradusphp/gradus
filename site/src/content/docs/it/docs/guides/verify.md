---
title: Verificare una modifica fatta altrove
description: Gli stessi controlli su un upgrade fatto da Laravel Shift, da un collega o con un composer update a mano.
sidebar:
  order: 6
---

```bash
git checkout shift-12345            # una pull request di Laravel Shift, il branch di un collega, un composer update a mano
gradus verify . --base=main -o verify.md
```

`verify` controlla una modifica che Gradus non ha fatto, con gli stessi controlli di `upgrade`:

1. installa il lock della base ed esegue lì i test;
2. installa il lock della modifica e confronta i test per nome: nuovi fallimenti, e test che hanno smesso di girare;
3. confronta la baseline registrata sulla base (le pagine che differiscono già sulla base non vengono attribuite alla modifica);
4. carica tutte le classi dell'app e segnala quelle che sulla base si caricavano e ora non più, anche se nessun test e nessuna pagina le usa (le classi dei test vengono solo annotate);
5. cerca codice che usa ancora un'API rimossa dai pacchetti della modifica, ed errori registrati dall'app;
6. controlla che il lock si installi sul PHP che la modifica dichiara di supportare.

Non viene committato niente; la copia finisce sul branch su cui era. `-o` scrive il report in Markdown, pronto da incollare nella pull request.

Funziona bene accanto ad altri strumenti di upgrade: loro fanno la modifica, Gradus mostra se l'app si comporta ancora allo stesso modo.
