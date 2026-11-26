---
title: Proponi una regola
description: Ogni regola di Gradus è nata su un'app vera. Quando il tuo agente corregge qualcosa che servirebbe a ogni app, puoi inviarlo, e tutti lo ricevono con la release successiva.
sidebar:
  order: 9
---

Ogni regola di Gradus è nata su un'app vera. Un upgrade si è fermato su un errore che nessuna regola copriva, l'agente l'ha corretto, e la correzione si è rivelata necessaria a qualunque app su quelle versioni. Il `rehashPasswordIfRequired()` di Laravel 11 è nato da un upgrade di BookStack, le regole per Carbon 3 e `dispatch_now()` da upgrade di altre app vere.

Anche i tuoi upgrade trovano casi così. Chiunque usi Gradus può inviare quello che trova, e ogni regola inviata rende più facile il prossimo upgrade a tutti gli altri.

## Cosa rende una correzione una regola

Una correzione è una regola quando **servirebbe a qualunque app sulle stesse versioni**, non solo alla tua:

- un metodo aggiunto a un contratto di Laravel (serve a ogni classe che lo implementa);
- un'API rinominata o rimossa da un pacchetto, con un sostituto che fa la stessa cosa;
- un default cambiato da una major nuova, che l'app può mantenere con una riga.

Non è una regola una correzione che ha senso solo per la tua app: la tua logica, l'API di un tuo pacchetto, i tuoi dati di test.

Un esempio: un solo upgrade di BookStack da Laravel 8 a 13 ha prodotto 11 proposte. Cinque sono diventate regole: i metodi rinominati dei dischi di Flysystem 3, `Util::normalizePath()`, il `loadPaths()` del loader delle traduzioni, la facade spostata di laravel-dompdf e i selettori dei test di DomCrawler. Le altre sono rimaste all'agente. Alcune dipendevano da come è fatta BookStack, come le sue estensioni CommonMark o il suo handler Whoops. Altre non potevano mantenere identico il comportamento in ogni app: `Schema::hasIndex()` aggiunge il prefisso delle tabelle, mentre Doctrine no.

Una regola deve anche **lasciare il comportamento dell'app uguale**. È questo che permette a Gradus di applicarla senza chiedere.

## Come funziona

1. **Durante l'upgrade**, quando corregge qualcosa di generale, il tuo agente scrive anche una breve proposta. La scrive in termini generali: le versioni, l'errore, la correzione, e perché il comportamento non cambia. Lascia fuori il tuo codice. Gradus la tiene nella copia di lavoro (`.gradus/rule-proposals/`), e alla fine di `upgrade` te lo dice.
2. **La leggi**:

   ```sh
   gradus propose-rule ~/code/shop-upgrade
   ```

   Ogni proposta viene mostrata insieme a ciò che in essa sembra privato: indirizzi email, host e indirizzi IP, token, i namespace della tua app, percorsi di file. Puoi modificarla, inviarla o lasciarla lì.
3. **La invii**, se vuoi. Con la [GitHub CLI](https://cli.github.com) collegata, Gradus crea la issue per te. Senza, si apre nel browser il modulo della issue già compilato, e la invii tu da lì.
4. **Viene verificata**: è generale, lascia il comportamento uguale, è sicura? Poi diventa una regola, con i suoi test. Dove si può diventa un dato invece che codice, perché è più facile da controllare.
5. **Arriva a tutti** con la release successiva: `gradus self-update`.

L'agente ha corretto qualcosa di generale senza proporlo, o l'hai trovato tu? Scrivi la proposta a mano:

```sh
gradus propose-rule ~/code/shop-upgrade --new
```

## Cosa viene inviato, e cosa no

- **Niente parte da solo.** Gradus non manda telemetria, e una proposta lascia il tuo computer solo quando dici sì, come issue su GitHub. `--yes` invia senza chiedere, e solo con la GitHub CLI. Rifiuta le proposte che sembrano contenere dati privati.
- **Le issue sono pubbliche.** Prima di inviare, togli tutto ciò che appartiene alla tua app o al tuo cliente. Il controllo ti mostra cosa sembra privato, ma chi conosce il codice sei tu.
- **Le regole arrivano solo con le release.** Una proposta non cambia mai direttamente il Gradus di nessuno: le regole sono codice che modifica i progetti di altri, quindi ognuna viene verificata, testata e rilasciata in una release.

Puoi anche aprire una [proposta di regola](https://github.com/gradusphp/gradus/issues/new?template=rule-proposal.yml) direttamente su GitHub. Le regole già presenti in Gradus sono elencate in [Regole e dati](/it/docs/reference/rules/).
