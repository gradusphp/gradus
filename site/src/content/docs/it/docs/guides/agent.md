---
title: Il tuo agente AI
description: Cosa fa l'agente, cosa può toccare, e come Gradus tiene basso il suo consumo.
sidebar:
  order: 2
---

```bash
gradus upgrade ~/code/myapp-upgrade --php=8.1 --agent=claude      # oppure codex, gemini, opencode
```

Con `--agent`, ciò che le regole non sanno fare passa al tuo agente, attraverso la sua CLI ufficiale, sul tuo piano o sulla tua chiave API. `gradus agents` elenca gli agenti che trova; `gradus agents --test=claude` ne prova uno con un prompt di una riga.

## Cosa riceve

- **Le migrazioni note** che un passo attraversa (Livewire 2 → 3): le istruzioni di migrazione e ogni punto che si sa che si rompe.
- **Le regressioni dopo un passo**: cosa si è rotto, i diff delle pagine, gli errori registrati dall'app, i test che falliscono e i pacchetti che si sono spostati.
- **Le note di upgrade dei pacchetti stessi**: per ogni pacchetto che ha cambiato major, le sezioni del suo `UPGRADE.md` tra le due major, così l'agente segue l'elenco degli autori invece di tirare a indovinare.

## Cosa può fare

Il tuo agente AI modifica solo file. Dove la sua CLI permette a Gradus di autorizzare singoli comandi, può anche eseguire i test dell'app (con il PHP del passo) e `gradus page /la/pagina`, che mostra una pagina come la vede l'utente di test (lo stato ora e prima dell'upgrade, gli errori registrati) senza che l'agente veda mai la password.

Tutto ciò che cambia in `composer.json`, `composer.lock`, `.env`, `vendor/` o nella cartella di Gradus viene ripristinato, e i suoi commit vengono annullati. Le modifiche a test e migrazioni vengono elencate da rivedere. Dove la CLI dell'agente lo consente, gli è vietato anche leggere `.env` e la cartella di Gradus.

**Della parola dell'agente non ci si fida mai.** Dopo ogni tentativo il passo viene verificato di nuovo: test, baseline, codice ancora da migrare.

## Come affronta un passo

- **Una causa alla volta.** Centinaia di test rotti di solito vengono da poche cause. Gradus raggruppa i problemi per causa e dà all'agente prima la più grande, con le altre elencate come contesto.
- **Progressi, non un numero fisso di tentativi.** Un tentativo che lascia meno problemi e nessuno nuovo viene committato ("progress: 140 → 60 problems left"), così un tentativo successivo non può rovinarlo. Uno che non lo fa viene annullato, e il tentativo seguente lavora su un'altra causa.
- **Controlli rapidi.** Dopo un tentativo girano prima i test che fallivano; finché nessuno di loro passa, l'intera suite non viene rieseguita per niente.
- **Limiti.** L'esecuzione si ferma dopo `--agent-patience` tentativi di fila senza progressi (predefinito 2), o `--agent-attempts` in tutto (predefinito 10). `--resume` riparte dall'ultimo progresso.

Su Monica, un CRM open source, il primo passo di Laravel è sceso da 1.637 problemi a zero con una serie di commit di progresso, ognuno verificato.

## Consumare poco del tuo piano

Ogni tentativo è una sessione del tuo agente, quindi Gradus la tiene leggera:

- il compito contiene solo la causa da correggere e una riga per ogni altro problema;
- il report completo e le note dei pacchetti sono file di riferimento in `.gradus-brief/`, aperti solo quando servono;
- l'agente gira senza i tuoi server MCP, plugin, hook e slash command dove la sua CLI lo consente, perché nelle nostre misure più che raddoppiavano il contesto di ogni turno;
- ogni tentativo stampa tempo e token, e l'esecuzione finisce con il totale.

Il modello è un'impostazione del tuo agente: Gradus non lo sceglie mai.

## Se serve il tuo intervento

Quando l'agente scopre che mantenere identica una funzione non è possibile (un'API rimossa senza equivalente), lo dice in una sezione "Decision needed", e l'esecuzione si ferma come per qualsiasi altra [decisione](/it/docs/guides/decisions/). Se scegli un pacchetto che poi Composer rifiuta, l'agente viene informato del motivo e risolve il problema senza.

Quando una correzione che ha fatto servirebbe a ogni app sulle stesse versioni (un metodo aggiunto a un contratto di Laravel, un'API rinominata da un pacchetto), l'agente scrive anche una "Rule proposal": in termini generali, senza il tuo codice. Gradus la tiene nella copia e te lo dice alla fine; non viene inviato niente. Puoi leggerla e inviarla con [`propose-rule`](/it/docs/guides/contributing-rules/), così il prossimo upgrade, tuo o di chiunque, la trova già come regola.
