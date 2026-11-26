---
title: Privacy
description: Quali dati personali trattano Gradus e getgradus.dev, perché, e quali sono i tuoi diritti.
prev: false
next: false
---

_Ultimo aggiornamento: 26 novembre 2026_

Gradus è fatto per tenere il tuo codice e i dati dei tuoi clienti sul tuo computer. Questa pagina riguarda il
software, questo sito, la lista d'attesa di Enterprise e i messaggi che ci invii.

## Chi è il titolare

Nicola Paola, manutentore di Gradus, è il titolare del trattamento dei dati personali descritti qui. Contatto:
**info@getgradus.dev**.

## Il software Gradus

Gradus gira sul tuo computer. Non ha account, non invia telemetria e non ci trasmette mai il tuo codice, il tuo
database o i tuoi file `.env`. Da lui non riceviamo niente.

Si collega solo ai servizi elencati in
[cosa scarica Gradus e a cosa si collega](/it/docs/start/requirements/#cosa-scarica-gradus-e-a-cosa-si-collega):
Packagist, getcomposer.org, GitHub (solo per `self-update`, e per `propose-rule` quando invii una proposta) e il tuo
gestore di pacchetti quando gli chiedi di installare PHP. Quei servizi vedono la connessione (il tuo indirizzo IP)
secondo le loro condizioni. Se usi `--agent`, il tuo agente AI comunica con il suo fornitore con il tuo account e
secondo le condizioni di quel fornitore: Gradus non legge, non conserva e non inoltra mai le tue credenziali AI.

## Proposte di regola e issue

Una proposta di regola o una segnalazione di bug che invii diventa una issue **pubblica** su GitHub, con il tuo
account GitHub e secondo la
[privacy di GitHub](https://docs.github.com/site-policy/privacy-policies/github-general-privacy-statement).
Prima dell'invio Gradus ti mostra ciò che sembra privato, e non invia niente senza il tuo sì. Se vuoi che una tua
issue venga rimossa, scrivici.

## Questo sito

getgradus.dev non usa cookie, statistiche né tracciamento, e non carica caratteri o script da altri siti. Il tuo
browser ricorda in locale la scelta del tema chiaro o scuro, che non ci viene mai inviata.

Il sito è servito da Cloudflare. Per consegnare le pagine e proteggerle dagli attacchi, Cloudflare tratta dati
tecnici come il tuo indirizzo IP e il tipo di browser, secondo la
[sua informativa privacy](https://www.cloudflare.com/privacypolicy/). Non usiamo quei dati per identificarti.

## La lista d'attesa di Enterprise

Il modulo della lista d'attesa nella pagina principale chiede il tuo indirizzo email e, se vuoi, quante app segui,
quante persone siete in squadra, quali funzioni previste useresti e cosa manca.

- **Dove vanno**: il modulo viene inviato a un nostro indirizzo su getgradus.dev (una funzione di Cloudflare), che lo
  passa a **Brevo** (Sendinblue SAS, Francia), nostro responsabile del trattamento per la lista d'attesa. Brevo
  conserva i dati nell'UE e invia le email. Su questo sito non gira nessuno script di Brevo o di altri.
- **Doppia conferma**: vieni aggiunto solo dopo aver cliccato il link nell'email di conferma.
- **Perché**: per avvisarti quando Gradus Enterprise sarà pronta. Le tue risposte aiutano a decidere cosa costruire.
- **Base giuridica**: il tuo consenso (art. 6(1)(a) GDPR), dato con la casella e confermato via email. Puoi revocarlo
  in qualsiasi momento con il link presente in ogni email, oppure scrivendoci.
- **Per quanto tempo**: fino all'uscita di Enterprise e al relativo avviso, o fino a quando esci dalla lista, se
  succede prima; poi i dati vengono cancellati.

## Messaggi

Quando scrivi a info@getgradus.dev, riceviamo il tuo indirizzo email, il tuo nome se lo indichi e ciò che scrivi, e
li usiamo solo per risponderti (art. 6(1)(b) GDPR), per il tempo necessario. Li vede solo il fornitore che ospita la
nostra casella di posta, come responsabile del trattamento.

Non vendiamo né condividiamo i tuoi dati, e non ti iscriviamo a newsletter che non hai chiesto.

## I tuoi diritti

Puoi chiedere di accedere ai tuoi dati, correggerli o cancellarli, limitarne o contestarne l'uso, riceverli in un
formato portabile e revocare il consenso. Scrivi a info@getgradus.dev. Puoi anche presentare un reclamo al
[Garante per la protezione dei dati personali](https://www.garanteprivacy.it).

## Modifiche

Se questa pagina cambia, cambia anche la data in alto. Le modifiche importanti sono indicate nel
[changelog](https://github.com/gradusphp/gradus/blob/main/CHANGELOG.md).
