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

Scritto per chi non legge codice: l'urgenza in parole semplici, perché conta, i passi proposti e, se la chiedi, la stima dell'impegno. Il conteggio delle vulnerabilità nel riepilogo include solo i pacchetti che vanno in produzione; gli strumenti di sviluppo sono elencati a parte. Un'appendice tecnica elenca ogni pacchetto e ogni advisory. Disponibile in italiano e in inglese.

**La stima delle ore è spenta di default**, perché spesso il report si mostra al cliente prima di aver concordato un preventivo. `--estimate` la aggiunge: una forbice di ore per fase. `--rate` aggiunge anche gli importi (e accende la stima da solo), così come `--estimate-config`. Lo stesso vale per `-f json`: senza `--estimate`, `estimate` è `null`.

I coefficienti di stima sono in `data/estimate.json`. Adattane una copia allo storico del tuo team e passala con `--estimate-config`. La stima è un punto di partenza per un preventivo, da rivedere da una persona.
