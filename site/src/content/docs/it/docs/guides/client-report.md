---
title: Audit e report per il cliente
description: L'audit in sola lettura, e un report per i clienti che non leggono codice, con stima dell'impegno.
sidebar:
  order: 7
---

```bash
lockstep audit ~/code/myapp-upgrade --php=8.1
```

L'audit è in sola lettura: non scrive mai nel progetto e non ne esegue il codice. Mostra il piano di upgrade, ogni pacchetto controllato rispetto all'arrivo, le vulnerabilità note (`composer audit`) e un punteggio di rischio. Esce come `console` (predefinito), `markdown`, oppure `json` per CI e agenti (un formato stabile e versionato).

## Un report per il tuo cliente

```bash
lockstep audit ~/code/myapp-upgrade --php=8.1 -f pdf -o report.pdf \
  --lang=it --prepared-by="La tua agenzia" --client="La sua azienda" --logo=logo.png --rate=80
```

Scritto per chi non legge codice: l'urgenza in parole semplici, perché conta, i passi proposti con una forbice di impegno e, con `--rate`, gli importi. Il conteggio delle vulnerabilità nel riepilogo include solo i pacchetti che vanno in produzione; gli strumenti di sviluppo sono elencati a parte. Un'appendice tecnica elenca ogni pacchetto e ogni advisory. Disponibile in italiano e in inglese.

I coefficienti di stima sono in `data/estimate.json`. Adattane una copia allo storico del tuo team e passala con `--estimate-config`. La stima è un punto di partenza per un preventivo, da rivedere da una persona.
