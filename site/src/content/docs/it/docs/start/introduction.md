---
title: Cosa fa Gradus
description: Gradus aggiorna un'app Laravel e la sua versione di PHP insieme, un passo verificato alla volta, sul tuo computer.
sidebar:
  order: 1
---

**Gradus PHP** porta un'app Laravel dalla versione su cui è a quella attuale, e il suo PHP insieme a lei. Lavora su una copia, sul tuo computer, e dopo ogni passo controlla che l'app si comporti ancora come prima.

## Il problema

Un'app Laravel vecchia è un problema di sicurezza che cresce ogni mese. Laravel 10 non riceve più patch di sicurezza da febbraio 2025, e ogni major di Laravel richiede anche un PHP più recente. Passare da Laravel 8 a 13 vuol dire attraversare cinque major, alzare PHP tre volte nell'ordine giusto e sostituire i pacchetti abbandonati nel frattempo. La maggior parte di queste app ha pochi test, quindi nessuno può dire se il risultato funziona ancora.

## Cosa fa

1. **Pianifica il percorso.** Quali major di Laravel attraversare, quando alzare PHP, quali pacchetti bloccano, quali vulnerabilità note ha oggi l'app. Le major che non hanno nessuna release priva di vulnerabilità vengono attraversate in un solo passo: tanto non andrebbero mai in produzione.
2. **Registra come si comporta l'app.** Ogni pagina che può aprire senza rischi, con il login di un utente di test, prima di cambiare qualsiasi cosa: la *baseline*.
3. **Aggiorna un passo alla volta**, su un branch nuovo, un commit per ogni modifica: dipendenze con Composer, regole di codice deterministiche (Rector e le sue), e il tuo agente per ciò che è specifico del tuo codice.
4. **Verifica ogni passo**: i test, confrontati per nome con l'esecuzione prima dell'upgrade, e ogni pagina della baseline. Si ferma alla prima regressione.
5. **Ti lascia un branch da rivedere**, come la pull request di un collega, con l'elenco di cosa guardare.

## Cosa lo rende diverso

- **Gira in locale.** Il tuo codice non viene mai caricato da nessuna parte. Nessun push, nessun pull, nessun accesso ai tuoi remote.
- **Dimostra che l'app funziona ancora.** Test e baseline dopo ogni passo, non una pull request di cui fidarsi.
- **Laravel e PHP insieme.** Ogni lock che scrive si installa sia sul PHP dei server sia sul successivo: prima fai il deploy del codice, poi cambi PHP.
- **Il tuo agente AI, il tuo piano.** Claude Code, Codex, Gemini CLI o OpenCode, sul tuo abbonamento o sulla tua chiave API. Gradus non vede mai le tue credenziali e non si fida mai della parola dell'agente: ogni correzione viene verificata come qualsiasi altra modifica.
- **Chiede quando la scelta è tua.** Un pacchetto senza release per il nuovo Laravel, una funzione che l'agente non riesce a mantenere identica: spiega le opzioni, ne consiglia una e aspetta.

## Cosa non è

- Non è un servizio: niente account, niente upload, niente cloud.
- Non è magia: le regole coprono ciò che è meccanico, l'agente ciò che è specifico, e alcune modifiche spetta a te farle o approvarle. Gradus ti dice quali sono.
- Non è per la produzione: lavora su una copia e non tocca mai il progetto originale.
- Non è finito: la 0.1 è un'anteprima pubblica. I [limiti noti](/it/docs/start/known-limits/) elencano cosa non fa ancora.

Prossimo passo: [cosa serve sul tuo computer](/it/docs/start/requirements/).
