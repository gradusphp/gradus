// Labels of src/components/TestedApps.astro. Error messages stay as Gradus and PHP print them, in English.
type Cause = Record<string, { name: string; text: string }>;

export const copy = {
  en: {
    main: (n: number, of: number) => `of the runs finished on Laravel 13 with rules alone: ${n} of ${of} app versions.`,
    once: (n: number, of: number, pct: string) => `Some apps were tried at more than one version. Counting each project once: ${n} of ${of} (${pct}).`,
    completed: 'Completed', completedWeak: 'Completed, few pages to check', stopped: 'Stopped', stoppedAt: (s: string) => `Stopped at ${s}`,
    causes: {
      pages: { name: 'A page breaks', text: 'A page, or signing in, no longer works after the step.' },
      classes: { name: 'Classes no longer load', text: 'A class of the app does not fit the new version of a package or of Laravel.' },
      removed: { name: 'Removed API or package still used', text: 'The app’s code uses something a new major dropped, and no rule can rewrite it safely.' },
      dependencies: { name: 'Dependencies do not resolve', text: 'Composer finds no set of packages that fits the next version.' },
      mirror: { name: 'Composer mirror out of date', text: 'The app takes its packages from a mirror that lacks the new releases.' },
    } as Cause,
    app: 'App', from: 'Started from', result: 'Result', pages: 'Pages with content', of: (n: number, all: number) => `${n} of ${all}`,
    weak: 'Few pages to check: weaker proof', accepted: 'Went on by accepting a recent advisory:', acceptedFilter: 'Accepted a recent advisory', newer: 'newer code',
    withAgent: 'With an agent', agentMain: 'of the stopped apps we gave to the agent reached Laravel 13.', chosen: 'chosen', drawn: 'drawn', fewPages: 'few pages to check', agentTable: 'Runs with an AI agent', effort: 'Agent’s work', rounds: 'Rounds', minutes: 'Minutes', files: 'Files changed',
    levels: { rules: 'Not needed', little: 'Little', medium: 'Medium', much: 'Much', none: 'Not completed' } as Record<string, string>,
    search: 'Search', searchHint: 'App, package or error', all: 'All', count: 'Showing {n} of {total}', more: 'Show {n} more', empty: 'No app matches: change the search or the filters.',
  },
  it: {
    main: (n: number, of: number) => `delle prove è arrivato a Laravel 13 con le sole regole: ${n} versioni di app su ${of}.`,
    once: (n: number, of: number, pct: string) => `Alcune app sono state provate in più versioni. Contando ogni progetto una volta sola: ${n} su ${of} (${pct}).`,
    completed: 'Completata', completedWeak: 'Completata, poche pagine da verificare', stopped: 'Ferma', stoppedAt: (s: string) => `Ferma a ${s}`,
    causes: {
      pages: { name: 'Una pagina si rompe', text: 'Una pagina, o l’accesso, non funziona più dopo il passo.' },
      classes: { name: 'Classi che non si caricano più', text: 'Una classe dell’app non è compatibile con la nuova versione di un pacchetto o di Laravel.' },
      removed: { name: 'API o pacchetto rimosso ancora in uso', text: 'Il codice dell’app usa qualcosa che una nuova major ha tolto, e nessuna regola può riscriverlo in sicurezza.' },
      dependencies: { name: 'Dipendenze che non si risolvono', text: 'Composer non trova un insieme di pacchetti adatto alla versione successiva.' },
      mirror: { name: 'Mirror di Composer non aggiornato', text: 'L’app prende i pacchetti da un mirror a cui mancano le nuove release.' },
    } as Cause,
    app: 'App', from: 'Partenza', result: 'Esito', pages: 'Pagine con contenuto', of: (n: number, all: number) => `${n} su ${all}`,
    weak: 'Poche pagine da verificare: prova più debole', accepted: 'Andata avanti accettando un avviso recente:', acceptedFilter: 'Con un avviso recente accettato', newer: 'codice più recente',
    withAgent: 'Con un agente', agentMain: 'delle app ferme affidate all’agente sono arrivate a Laravel 13.', chosen: 'scelta', drawn: 'sorteggiata', fewPages: 'poche pagine da verificare', agentTable: 'Prove con un agente AI', effort: 'Lavoro dell’agente', rounds: 'Giri', minutes: 'Minuti', files: 'File modificati',
    levels: { rules: 'Non è servito', little: 'Poco', medium: 'Medio', much: 'Tanto', none: 'Non completata' } as Record<string, string>,
    search: 'Cerca', searchHint: 'App, pacchetto o errore', all: 'Tutte', count: 'Mostrate {n} su {total}', more: 'Mostra altre {n}', empty: 'Nessuna app trovata: cambia la ricerca o i filtri.',
  },
};
