---
title: Decisioni
description: Quando Gradus si ferma a chiedere, cosa vogliono dire le opzioni, e come rispondere in anticipo.
sidebar:
  order: 3
---

Alcuni upgrade non hanno un'unica risposta giusta: un pacchetto senza release per il nuovo Laravel, due pacchetti che vogliono major diverse di un terzo, una release sicura che richiede un PHP più recente di quello del passo. Gradus non sceglie al posto tuo. Si ferma, spiega cosa ha trovato, elenca le opzioni con cosa cambia ognuna per l'app, i suoi utenti e la sua sicurezza, e ne consiglia una dicendo perché.

```text
Decision needed: intervention/image 2 (no release since May 2022) or its current major

The packages for the new Laravel (laravolt/avatar) need intervention/image ^4.0; the app is on 2.x …

Options:
  * upgrade: Move to intervention/image ^4.0 and adapt the code that uses it
      · The app's Image:: calls are rewritten for the new API (by the coding agent, verified by tests and baseline)
      · Generated images (resized photos, avatars) can differ in bytes: the baseline will show those pages
  - stay: Stay on intervention/image 2: the packages that need a newer one are kept as local forks
      · intervention/image 2 gets no more fixes, and it decodes the images users upload

Recommended: upgrade — security first: intervention/image 2 no longer gets fixes and it decodes files users upload.
Choose with: gradus upgrade --resume --decide=intervention-image=upgrade
```

Gradus scrive in inglese; qui sopra c'è un esempio reale, da Monica.

## Rispondere

- **In un terminale**, la domanda arriva lì per lì, con l'opzione consigliata come predefinita.
- **Con `-n`, in CI o da un agente**, l'esecuzione si ferma e scrive la stessa decisione in `.gradus/decision.json`. Rispondi con `--decide=<id>=<opzione>`, anche più d'una insieme quando un passo ne ha diverse.
- **In anticipo**: `audit` elenca le decisioni che può prevedere, così un'esecuzione non sorvegliata non si ferma su quelle.

Ogni risposta viene conservata per `--resume`, scritta nel commit del passo ("Decided by the owner") ed elencata nel riepilogo finale accanto a ciò che era consigliato.

## Come si sceglie la raccomandazione

Sempre in quest'ordine:

1. **Prima la sicurezza**: niente codice non mantenuto che gestisce input degli utenti.
2. Pacchetti mantenuti dai loro autori piuttosto che fork.
3. Meno cambiamenti visibili ai tuoi utenti.
4. Meno codice da cambiare.

## Cosa possono fare le opzioni

- tenere un pacchetto come **fork locale** in `packages/`, con i vincoli su Laravel e Symfony allargati, verificato da test e baseline (ciò che richiede passa alla versione principale successiva, o diventa un fork anch'esso quando non ha release per il nuovo Laravel);
- **rimuoverlo**, oppure **sostituirlo** con il suo successore;
- **richiedere una nuova major**;
- eseguire il passo su un **PHP più recente** (i server cambiano con quel deploy);
- **tenere un pacchetto senza release sicure**: tutte le sue release hanno vulnerabilità note, e l'app ne usa già una. Quegli avvisi vengono scritti in `composer.json` come accettati (uno nuovo blocca di nuovo Composer), e il pacchetto finisce fra quelli da sostituire;
- **aspettare** una release corretta, quando a bloccare un pacchetto è un avviso di sicurezza appena pubblicato (vedi sotto);
- passare **indicazioni all'agente** per il codice.

## Un avviso di sicurezza appena pubblicato

Composer rifiuta le release con vulnerabilità note. Quando un avviso è uscito da poche ore, questo può bloccare un pacchetto usato da metà delle app Laravel solo perché la release corretta non è ancora uscita. Per gli avvisi pubblicati negli **ultimi 30 giorni**, senza una release corretta che il passo possa usare, Gradus non propone mai di rimuovere il pacchetto. Mostra l'avviso, quando è stato segnalato, e due opzioni:

- **wait**, aspettare (consigliata): l'aggiornamento si ferma lì, ogni passo finito resta sul suo branch, e `gradus upgrade --resume` prosegue da solo quando la release corretta è uscita;
- **accept**, accettare: proseguire subito, conoscendo il rischio. Leggi prima l'avviso e verifica se la tua app è esposta. In `composer.json` viene scritto solo quell'avviso (`policy.advisories.ignore-id`), uno nuovo blocca di nuovo Composer, e il riepilogo ti ricorda di toglierlo quando esce la correzione.

Dopo 30 giorni non si può più contare su una correzione: Gradus offre le soluzioni abituali (rimuovere o sostituire il pacchetto, con il codice riscritto dal tuo agente AI), e accettare l'avviso resta possibile.

`--fork-unmaintained` risponde "fork" per ogni pacchetto senza release, per le esecuzioni non sorvegliate. I casi noti sono in [Regole e dati](/it/docs/reference/rules/#decisioni-note).
