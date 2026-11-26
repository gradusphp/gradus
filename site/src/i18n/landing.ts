// Copy of the landing page, one object per language. The numbers in `apps` are real runs (sandbox copies of each
// project's public release, upgraded by Gradus with an AI agent for the code rules could not fix): keep them in sync with the runs.
export type Lang = 'en' | 'it';

export const apps = [
  { name: 'BookStack', url: 'https://github.com/BookStackApp/BookStack', release: 'v21.12', date: '2021-12', laravel: '8', php: '8.1', tests: 750, commits: 8, agent: 2 },
  { name: 'Koel', url: 'https://github.com/koel/koel', release: 'v5.1.0', date: '2021', laravel: '8', php: '7.4', tests: 158, commits: 6, agent: 1 },
  { name: 'Monica', url: 'https://github.com/monicahq/monica', release: 'v3.7.0', date: '2022', laravel: '8', php: '8.1', tests: 1636, commits: 33, agent: 22 },
  { name: 'Akaunting', url: 'https://github.com/akaunting/akaunting', release: '2.1.0', date: '2021', laravel: '8', php: '7.4', tests: 140, commits: 25, agent: 9 },
];

// The hero's diagram: BookStack's actual steps.
export const steps = [
  { laravel: ['8', '10'], php: ['8.1', '8.1'], via: '9' },
  { laravel: ['10', '12'], php: ['8.1', '8.2'], via: '11' },
  { laravel: ['12', '13'], php: ['8.2', '8.3'] },
  { laravel: ['13', '13'], php: ['8.3', '8.5'] },
];

export const copy = {
  en: {
    htmlLang: 'en',
    title: 'Gradus PHP: upgrade Laravel and PHP together, verified',
    description: 'Gradus upgrades a Laravel app and its PHP version one step at a time, on your machine, and checks every page and test after each step.',
    nav: { docs: 'Docs', github: 'GitHub', language: 'Language' },
    hero: {
      title: 'Upgrade Laravel and PHP, step by step.',
      lead: 'Gradus moves an old Laravel app to the current release, and its PHP with it, one step at a time. After every step it runs your tests and opens every page the app had, signed in, and compares them with before. It runs on your machine and never pushes.',
      primary: 'Start your first upgrade',
      primaryHref: '/docs/start/first-upgrade/',
      secondary: 'How it works',
      secondaryHref: '/docs/guides/how-it-works/',
      diagramCaption: 'BookStack v21.12, as Gradus upgraded it: four steps, each one verified before the next. A shortened replay of the real run.',
      replay: 'Replay',
      theme: { dark: 'Dark theme', light: 'Light theme' },
      rails: { laravel: 'Laravel', php: 'PHP' },
      via: 'via',
      checked: 'tests and pages checked',
      done: '750 tests pass. Every page compared.',
    },
    install: {
      title: 'Install',
      tabs: { unix: 'macOS and Linux', windows: 'Windows' },
      unix: 'curl -fsSL https://getgradus.dev/install.sh | sh',
      windows: 'irm https://getgradus.dev/install.ps1 | iex',
      note: 'Needs PHP 8.3 or newer and git: the installer checks them and offers to install what is missing. Composer comes with Gradus, at the version it was tested with. No Valet, Docker or web server: init prepares the working copy and offers to install the PHP versions the upgrade needs.',
      versions: 'From Laravel 8 on PHP 7.3 to Laravel 13 on PHP 8.5.',
      read: 'Read the script first',
    },
    noTests: {
      title: 'Works even if your app has no tests',
      text: 'Before the first step, Gradus signs in as a test user and records how every page of the app behaves. After every step it opens them all again and compares. Tests add more checks; without them the upgrade is still verified page by page.',
    },
    decisions: {
      title: 'When the choice is yours, it asks',
      text: 'Some upgrades have no single right answer: a package with no release for the new Laravel, two packages that need different majors of a third. Gradus does not pick for you.',
      items: [
        'It explains what it found and what each option changes for the app, its users and its security.',
        'It recommends one and says why: security first, then maintained packages, then fewer visible changes, then less code to change.',
        'You answer in the terminal, or in advance with --decide, so an unattended run does not stop. Every answer is written in the step\'s commit.',
      ],
    },
    audit: {
      title: 'Know the risk before you start',
      items: [
        { title: 'Security audit', text: 'Read-only: the Laravel majors to cross, when PHP moves, every package checked against the target, the known vulnerabilities and the versions past their end of life, with a risk score.', cmd: 'gradus audit ~/code/shop --php=8.1' },
        { title: 'A report for your client', text: 'A PDF for people who do not read code: how urgent it is and why, the proposed steps and, if you want it, an effort estimate with the amounts at your hourly rate. Your name and logo in the header, in English or Italian.', cmd: 'gradus audit ~/code/shop --php=8.1 -f pdf -o report.pdf --prepared-by="Your agency" --rate=80' },
      ],
    },
    faq: {
      title: 'Questions',
      items: [
        ['Is it free?', 'Yes. Gradus is source-available under the Functional Source License: free for any use, including paid upgrade work for your clients. Each version becomes Apache 2.0 after two years.'],
        ['Does my code leave my machine?', 'Gradus sends nothing on its own: no account, no upload, no telemetry. Package data comes from Packagist. A rule proposal leaves only if you read it and send it yourself. Your AI agent works as it always does with its own provider, on your plan; without --agent, nothing goes to a model at all.'],
        ['Which AI agent do I need?', 'Claude Code, Codex, Gemini CLI or OpenCode, signed in with your plan or API key. The agent is optional: rules do the mechanical work, and where code needs changing Gradus stops and tells you exactly what failed.'],
        ['Does it touch my project or my database?', 'No. Your project is only read: Gradus works on a copy with its own database copy, a .env with mail, queues and external keys turned off, and a test user it creates. It never pushes and never deploys.'],
        ['What if it stops halfway?', 'Every change is a commit on its own branch. Fix what it reported, or answer its question, and run the same command with --resume: it verifies your fix and goes on from there.'],
        ['What does my machine need?', 'PHP 8.3+ and git, on macOS or Linux (on Windows, WSL 2 is the tested route). MySQL, MariaDB, PostgreSQL or SQLite for the app. The PHP versions the upgrade passes through can be installed by Gradus, after asking.'],
        ['Which versions does it support?', 'Laravel 8 to 13, and PHP 7.3 to 8.5. Each step lands on versions that still get security fixes, and the code works on both the PHP your servers run and the next one.'],
        ['What does it not do yet?', 'Gradus 0.1 is a public preview. It upgrades the PHP side, not npm, Mix or Vite. It compares GET pages, while forms, jobs and mails are checked by your tests. Windows native is in preview. Doctrine DBAL code and Livewire 2 → 3 need your agent or you. The documentation has the full list of known limits.'],
        ['Will Gradus stay free?', 'Yes. Everything that makes an upgrade safe stays in the free version, under the same license. A paid Enterprise edition is coming for agencies and teams that look after many apps: a portfolio dashboard, branded and monthly client reports, alerts. It adds to the free version and takes nothing away from it.'],
        ['I already upgraded with another tool.', 'Run gradus verify on that branch: the same tests, pages and removed-API checks, whoever made the change.'],
      ],
    },
    proof: {
      title: 'Four open-source apps, from Laravel 8 to 13',
      lead: 'We took an old public release of each app, from the days they ran Laravel 8, and let Gradus take it to Laravel 13 and PHP 8.5. Where rules were not enough, an AI agent fixed the code, and Gradus verified every change.',
      cols: { app: 'App', from: 'Started from', php: 'PHP', tests: 'Tests passing', commits: 'Commits', agent: 'by the agent' },
      to: 'Laravel 13, PHP 8.5',
      note: 'Their maintainers made the same journey by hand, over years, and the current releases are already modern. These are sandbox copies; the projects are not affiliated with Gradus.',
      recording: {
        title: 'One of them, recorded',
        caption: 'BookStack v21.12, from Laravel 8 on PHP 8.1 to Laravel 13 on PHP 8.5, in one run: init, audit, upgrade. 31 minutes, 10 of them your agent fixing what rules could not; shown sped up, with the real output.',
        alt: 'A terminal recording: gradus init, gradus audit with the upgrade plan, then gradus upgrade applying rules and agent fixes until Laravel 13, and the git log of the commits.',
        credit: 'BookStack is an open-source project by Dan Brown (MIT). Not affiliated with Gradus.',
      },
    },
    run: {
      title: 'A run, from start to branch',
      steps: [
        { title: 'Make a working copy', text: 'Your project is only read. The copy gets its own database, a .env with mail, queues and external keys off, and a test user with a random password.', cmd: 'gradus init ~/code/shop --copy-database --php=8.1' },
        { title: 'Read the plan', text: 'The Laravel majors to cross, when PHP moves, the packages that block, the known vulnerabilities, and the decisions ahead.', cmd: 'gradus audit ~/code/shop-upgrade --php=8.1' },
        { title: 'Upgrade', text: 'One commit per change on a new branch. Rules do the mechanical work; your agent fixes what is specific to your code, one cause at a time.', cmd: 'gradus upgrade ~/code/shop-upgrade --php=8.1 --agent=claude' },
        { title: 'Review the branch', text: 'Like a colleague\'s pull request, with a list of what to look at: decisions, forks, agent commits, pages that changed.', cmd: 'git log --oneline main..gradus/laravel-13' },
      ],
    },
    checks: {
      title: 'Checked after every step',
      items: [
        ['Tests, by name', 'Compared with the run before the upgrade: only new failures count, and tests that silently stopped running are caught.'],
        ['Every page', 'Status, redirects and content of every page the app had, signed in. Tokens, clocks and today\'s dates are left out, so what is left is real.'],
        ['Code on removed APIs', 'Code still calling what a package removed, even on pages no test or baseline reaches.'],
        ['Both PHP versions', 'Every lock installs on the PHP your servers run and the next one: deploy the code first, switch PHP after.'],
      ],
    },
    trust: {
      title: 'Your code stays on your machine',
      items: [
        'No account, no upload, no telemetry. Package data comes from Packagist.',
        'Your own agent, on your plan or API key: Claude Code, Codex, Gemini CLI or OpenCode. Gradus never sees your credentials.',
        'The agent only edits files, and its work is verified like any other change.',
      ],
    },
    shift: {
      title: 'Already upgraded with another tool?',
      text: 'Run the same checks on any branch, whoever made it: a Laravel Shift pull request, a colleague, a composer update.',
      cmd: 'gradus verify . --base=main -o verify.md',
    },
    enterprise: {
      title: 'Gradus Enterprise, for agencies and teams',
      status: 'Coming soon',
      principle: 'The free version stays complete: everything that makes an upgrade safe is free. Enterprise adds what you need when you look after many apps and many clients, and it stays local like the rest.',
      items: [
        ['Portfolio dashboard', 'Every client app on one page: versions, end-of-support dates, vulnerabilities, where each upgrade stands. Shared with your team, read-only for project managers.'],
        ['Reports with your brand', 'Client reports and estimates with your logo, your rates and your client\'s language.'],
        ['Monthly maintenance report', 'For each client, what was checked and what needs attention: a ready-made basis for maintenance contracts.'],
        ['Alerts', 'Email, Slack or Teams when an app loses PHP or Laravel support, or a new vulnerability affects it. Sent from your machine.'],
        ['Audits in bulk', 'Thirty apps in one command, compared side by side.'],
        ['Agent costs per client', 'Time and tokens your AI agent spent on each app, with a cap per project, ready for your invoices.'],
      ],
      invite: 'Interested, want more information, or want to help make Gradus better? Write to',
      email: 'info@getgradus.dev',
    },
    community: {
      title: 'Every upgrade can make Gradus better',
      text: 'Every rule in Gradus was found on a real app. When your agent fixes something every app on those versions would need, it writes it down as a rule proposal. You read it, remove anything private, and send it with one command, or not at all. Once reviewed, the rule ships to everyone with the next release.',
      cmd: 'gradus propose-rule ~/code/shop-upgrade',
      link: 'How proposing a rule works',
      href: '/docs/guides/contributing-rules/',
    },
    footer: {
      license: 'Source-available under the Functional Source License (FSL-1.1-ALv2): free for any use, including paid upgrade work for your clients. Each version becomes Apache 2.0 after two years.',
      trademark: 'Laravel is a trademark of Laravel Holdings Inc. Gradus is an independent project, not affiliated with or endorsed by Laravel.',
      docs: 'Documentation',
      commands: 'Commands',
      security: 'Security',
    },
    copyLabel: 'Copy',
    copied: 'Copied',
  },
  it: {
    htmlLang: 'it',
    title: 'Gradus PHP: aggiorna Laravel e PHP insieme, con verifica',
    description: 'Gradus aggiorna un\'app Laravel e la sua versione di PHP un passo alla volta, sul tuo computer, e controlla ogni pagina e ogni test dopo ogni passo.',
    nav: { docs: 'Documentazione', github: 'GitHub', language: 'Lingua' },
    hero: {
      title: 'Aggiorna Laravel e PHP allo stesso passo.',
      lead: 'Gradus porta un\'app Laravel vecchia alla release attuale, e il suo PHP insieme a lei, un passo alla volta. Dopo ogni passo esegue i tuoi test, apre con il login ogni pagina che l\'app aveva e la confronta con prima. Gira sul tuo computer e non fa mai push.',
      primary: 'Inizia il primo upgrade',
      primaryHref: '/it/docs/start/first-upgrade/',
      secondary: 'Come funziona',
      secondaryHref: '/it/docs/guides/how-it-works/',
      diagramCaption: 'BookStack v21.12, come l\'ha aggiornato Gradus: quattro passi, ognuno verificato prima del successivo. Una replica accorciata dell\'esecuzione reale.',
      replay: 'Rivedi',
      theme: { dark: 'Tema scuro', light: 'Tema chiaro' },
      rails: { laravel: 'Laravel', php: 'PHP' },
      via: 'via',
      checked: 'test e pagine controllati',
      done: '750 test passano. Ogni pagina confrontata.',
    },
    install: {
      title: 'Installa',
      tabs: { unix: 'macOS e Linux', windows: 'Windows' },
      unix: 'curl -fsSL https://getgradus.dev/install.sh | sh',
      windows: 'irm https://getgradus.dev/install.ps1 | iex',
      note: 'Serve PHP 8.3 o superiore e git: l\'installer li controlla e propone di installare ciò che manca. Composer arriva con Gradus, alla versione con cui è stato testato. Niente Valet, Docker o server web: init prepara la copia di lavoro e propone di installare le versioni di PHP che servono all\'upgrade.',
      versions: 'Da Laravel 8 su PHP 7.3 a Laravel 13 su PHP 8.5.',
      read: 'Leggi prima lo script',
    },
    noTests: {
      title: 'Funziona anche se la tua app non ha test',
      text: 'Prima del primo passo, Gradus entra con un utente di test e registra come si comporta ogni pagina dell\'app. Dopo ogni passo le riapre tutte e le confronta. I test aggiungono controlli; senza test l\'upgrade viene comunque verificato pagina per pagina.',
    },
    decisions: {
      title: 'Quando la scelta è tua, te la chiede',
      text: 'Alcuni upgrade non hanno un\'unica risposta giusta: un pacchetto senza release per il nuovo Laravel, due pacchetti che vogliono major diverse di un terzo. Gradus non sceglie al posto tuo.',
      items: [
        'Spiega cosa ha trovato e cosa cambia ogni opzione per l\'app, per i suoi utenti e per la sicurezza.',
        'Ne consiglia una e dice perché: prima la sicurezza, poi i pacchetti mantenuti, poi meno cambiamenti visibili, poi meno codice da cambiare.',
        'Rispondi nel terminale, oppure in anticipo con --decide, così un\'esecuzione senza presidio non si ferma. Ogni risposta finisce nel commit del passo.',
      ],
    },
    audit: {
      title: 'Conosci il rischio prima di iniziare',
      items: [
        { title: 'Audit di sicurezza', text: 'In sola lettura: le major di Laravel da attraversare, quando si sposta PHP, ogni pacchetto controllato rispetto al target, le vulnerabilità note e le versioni a fine vita, con un punteggio di rischio.', cmd: 'gradus audit ~/code/shop --php=8.1' },
        { title: 'Un report per il tuo cliente', text: 'Un PDF per chi non legge codice: quanto è urgente e perché, i passi proposti e, se vuoi, una stima dell\'impegno con gli importi alla tua tariffa oraria. Il tuo nome e il tuo logo nell\'intestazione, in italiano o in inglese.', cmd: 'gradus audit ~/code/shop --php=8.1 -f pdf -o report.pdf --lang=it --prepared-by="La tua agenzia" --rate=80' },
      ],
    },
    faq: {
      title: 'Domande',
      items: [
        ['È gratis?', 'Sì. Gradus è a sorgente disponibile con la Functional Source License: gratis per qualsiasi uso, compresi gli upgrade a pagamento per i tuoi clienti. Ogni versione diventa Apache 2.0 dopo due anni.'],
        ['Il mio codice esce dal computer?', 'Gradus non invia niente da solo: niente account, niente upload, niente telemetria. I dati dei pacchetti vengono da Packagist. Una proposta di regola parte solo se la leggi e la invii tu. Il tuo agente AI lavora come sempre con il suo fornitore, sul tuo piano; senza --agent non arriva niente a nessun modello.'],
        ['Quale agente AI mi serve?', 'Claude Code, Codex, Gemini CLI o OpenCode, con il tuo piano o la tua chiave API. L\'agente è facoltativo: le regole fanno il lavoro meccanico e, dove il codice va cambiato, Gradus si ferma e ti dice esattamente cosa non va.'],
        ['Tocca il mio progetto o il mio database?', 'No. Il tuo progetto viene solo letto: Gradus lavora su una copia con la sua copia del database, un .env con mail, code e chiavi esterne spente, e un utente di test creato da lui. Non fa mai push e non fa mai deploy.'],
        ['E se si ferma a metà?', 'Ogni modifica è un commit sul suo branch. Correggi ciò che ha segnalato, o rispondi alla sua domanda, e rilancia lo stesso comando con --resume: verifica la tua correzione e riparte da lì.'],
        ['Cosa serve sul mio computer?', 'PHP 8.3+ e git, su macOS o Linux (su Windows la strada testata è WSL 2). MySQL, MariaDB, PostgreSQL o SQLite per l\'app. Le versioni di PHP attraversate dall\'upgrade può installarle Gradus, dopo averti chiesto il permesso.'],
        ['Quali versioni supporta?', 'Da Laravel 8 a 13, e da PHP 7.3 a 8.5. Ogni passo arriva su versioni che ricevono ancora correzioni di sicurezza, e il codice funziona sia sul PHP dei tuoi server sia sul successivo.'],
        ['Cosa non fa ancora?', 'Gradus 0.1 è un\'anteprima pubblica. Aggiorna la parte PHP, non npm, Mix o Vite. Confronta le pagine GET, mentre form, job ed email li controllano i tuoi test. Windows nativo è in anteprima. Per il codice su Doctrine DBAL e per Livewire 2 → 3 servono il tuo agente o il tuo intervento. La documentazione ha l\'elenco completo dei limiti noti.'],
        ['Gradus resterà free?', 'Sì. Tutto ciò che rende un upgrade sicuro resta nella versione free, con la stessa licenza. Per le agenzie e i team che seguono tante app arriverà un\'edizione Enterprise a pagamento: dashboard del portfolio, report con il tuo marchio e mensili per i clienti, avvisi. Si aggiunge alla versione free e non le toglie niente.'],
        ['Ho già aggiornato con un altro strumento.', 'Lancia gradus verify su quel branch: gli stessi controlli su test, pagine e API rimosse, chiunque abbia fatto la modifica.'],
      ],
    },
    proof: {
      title: 'Quattro app open source, da Laravel 8 a 13',
      lead: 'Abbiamo preso una vecchia release pubblica di ogni app, di quando giravano su Laravel 8, e Gradus l\'ha portata a Laravel 13 e PHP 8.5. Dove le regole non bastavano, un agente AI ha corretto il codice e Gradus ha verificato ogni modifica.',
      cols: { app: 'App', from: 'Partenza', php: 'PHP', tests: 'Test che passano', commits: 'Commit', agent: 'dell\'agente' },
      to: 'Laravel 13, PHP 8.5',
      note: 'I loro manutentori hanno fatto lo stesso percorso a mano, in anni, e le release attuali sono già moderne. Queste sono copie in sandbox; i progetti non sono affiliati a Gradus.',
      recording: {
        title: 'Una di queste, registrata',
        caption: 'BookStack v21.12, da Laravel 8 su PHP 8.1 a Laravel 13 su PHP 8.5, in un solo passaggio: init, audit, upgrade. 31 minuti, 10 dei quali del tuo agente che corregge ciò che le regole non potevano; accelerato, con l\'output reale.',
        alt: 'Una registrazione del terminale: gradus init, gradus audit con il piano di upgrade, poi gradus upgrade che applica regole e correzioni dell\'agente fino a Laravel 13, e il git log dei commit.',
        credit: 'BookStack è un progetto open source di Dan Brown (MIT). Non affiliato a Gradus.',
      },
    },
    run: {
      title: 'Un\'esecuzione, dall\'inizio al branch',
      steps: [
        { title: 'Crea una copia di lavoro', text: 'Il tuo progetto viene solo letto. La copia ha il suo database, un .env con mail, code e chiavi esterne spente, e un utente di test con password casuale.', cmd: 'gradus init ~/code/shop --copy-database --php=8.1' },
        { title: 'Leggi il piano', text: 'Le major di Laravel da attraversare, quando si sposta PHP, i pacchetti che bloccano, le vulnerabilità note e le decisioni da prendere.', cmd: 'gradus audit ~/code/shop-upgrade --php=8.1' },
        { title: 'Aggiorna', text: 'Un commit per ogni modifica, su un branch nuovo. Le regole fanno il lavoro meccanico; il tuo agente corregge ciò che è specifico del tuo codice, una causa alla volta.', cmd: 'gradus upgrade ~/code/shop-upgrade --php=8.1 --agent=claude' },
        { title: 'Rivedi il branch', text: 'Come la pull request di un collega, con l\'elenco di cosa guardare: decisioni, fork, commit dell\'agente, pagine cambiate.', cmd: 'git log --oneline main..gradus/laravel-13' },
      ],
    },
    checks: {
      title: 'Controllato dopo ogni passo',
      items: [
        ['I test, per nome', 'Confrontati con l\'esecuzione prima dell\'upgrade: contano solo i nuovi fallimenti, e i test che hanno smesso di girare senza dirlo vengono scoperti.'],
        ['Ogni pagina', 'Stato, redirect e contenuto di ogni pagina che l\'app aveva, con il login. Token, orologi e date di oggi vengono tolti, così ciò che resta è reale.'],
        ['Codice su API rimosse', 'Codice che chiama ancora ciò che un pacchetto ha rimosso, anche su pagine che nessun test e nessuna baseline raggiungono.'],
        ['Entrambe le versioni di PHP', 'Ogni lock si installa sul PHP dei tuoi server e sul successivo: prima il deploy del codice, poi il cambio di PHP.'],
      ],
    },
    trust: {
      title: 'Il tuo codice resta sul tuo computer',
      items: [
        'Niente account, niente upload, niente telemetria. I dati dei pacchetti vengono da Packagist.',
        'Il tuo agente, sul tuo piano o sulla tua chiave API: Claude Code, Codex, Gemini CLI o OpenCode. Gradus non vede mai le tue credenziali.',
        'L\'agente modifica solo file, e il suo lavoro viene verificato come qualsiasi altra modifica.',
      ],
    },
    shift: {
      title: 'Hai già aggiornato con un altro strumento?',
      text: 'Esegui gli stessi controlli su qualsiasi branch, chiunque l\'abbia fatto: una pull request di Laravel Shift, un collega, un composer update.',
      cmd: 'gradus verify . --base=main -o verify.md',
    },
    enterprise: {
      title: 'Gradus Enterprise, per agenzie e team',
      status: 'In arrivo',
      principle: 'La versione free resta completa: tutto ciò che rende un upgrade sicuro è free. Enterprise aggiunge ciò che serve quando segui tante app e tanti clienti, e resta locale come il resto.',
      items: [
        ['Dashboard del portfolio', 'Tutte le app dei clienti in una pagina: versioni, date di fine supporto, vulnerabilità, a che punto è ogni upgrade. Condivisa con la squadra, in sola lettura per i project manager.'],
        ['Report con il tuo marchio', 'Report e stime per i clienti con il tuo logo, le tue tariffe e la lingua del cliente.'],
        ['Report mensile di manutenzione', 'Per ogni cliente, cosa è stato controllato e cosa richiede attenzione: una base pronta per i contratti di manutenzione.'],
        ['Avvisi', 'Email, Slack o Teams quando un\'app perde il supporto di PHP o Laravel, o quando esce una vulnerabilità che la riguarda. Partono dal tuo computer.'],
        ['Audit in blocco', 'Trenta app con un comando, confrontate tra loro.'],
        ['Costi dell\'agente per cliente', 'Tempo e token che il tuo agente AI ha usato su ogni app, con un tetto per progetto, pronti per le fatture.'],
      ],
      invite: 'Ti interessa, vuoi maggiori informazioni o vuoi aiutare a migliorare Gradus? Scrivi a',
      email: 'info@getgradus.dev',
    },
    community: {
      title: 'Ogni upgrade può migliorare Gradus',
      text: 'Ogni regola di Gradus è nata su un\'app vera. Quando il tuo agente corregge qualcosa che servirebbe a ogni app su quelle versioni, lo scrive come proposta di regola. Tu la leggi, togli ciò che è privato e la invii con un comando, oppure no. Una volta verificata, la regola arriva a tutti con la release successiva.',
      cmd: 'gradus propose-rule ~/code/shop-upgrade',
      link: 'Come funziona una proposta di regola',
      href: '/it/docs/guides/contributing-rules/',
    },
    footer: {
      license: 'Sorgente disponibile con la Functional Source License (FSL-1.1-ALv2): gratis per qualsiasi uso, compresi gli upgrade a pagamento per i tuoi clienti. Ogni versione diventa Apache 2.0 dopo due anni.',
      trademark: 'Laravel è un marchio di Laravel Holdings Inc. Gradus è un progetto indipendente, non affiliato né approvato da Laravel.',
      docs: 'Documentazione',
      commands: 'Comandi',
      security: 'Sicurezza',
    },
    copyLabel: 'Copia',
    copied: 'Copiato',
  },
} as const;

// The hero's console: a shortened replay of Gradus upgrading BookStack v21.12 (the real run's steps, commits and
// numbers; output condensed). `lock` locks the bar of that step in the track when the line appears; `wait` is the
// pause before the line, in ms. CLI output is English in every language, like the tool.
export type DemoLine = { t: string; c?: 'h' | 'dim' | 'ok' | 'warn' | 'l' | 'p' | 'sha'; wait?: number; lock?: number };
// The agent id in the command changes at every replay: any supported agent works, and the output names none.
export const demo: { command: string; agents: string[]; lines: DemoLine[] } = {
  command: 'gradus upgrade ~/code/bookstack-upgrade --php=8.1 --agent={agent}',
  agents: ['claude', 'codex', 'gemini', 'opencode'],
  lines: [
    { t: 'Gradus — upgrade', c: 'h', wait: 500 },
    { t: '  From   Laravel 8.76 on PHP 8.1', c: 'dim' },
    { t: '  To     Laravel 13 on PHP 8.5', c: 'dim' },
    { t: '  Agent  your AI agent, on your own plan', c: 'dim' },
    { t: 'Tests on the current version: 750 tests, all passing.', c: 'ok', wait: 900 },
    { t: 'Baseline recorded again: 116 pages, signed in as the test user.', c: 'ok', wait: 900 },
    { t: 'Working on branch gradus/laravel-13. Nothing is pushed.', c: 'dim' },
    { t: 'Laravel 8 → 10 (via 9)', c: 'l', wait: 900 },
    { t: '  Constraints: laravel/framework ^10.0, php ^8.1, barryvdh/laravel-dompdf ^3.0 …', wait: 700 },
    { t: '  vendor-return-types: 2 file(s)' },
    { t: '  Tests failing after the step: asking your agent to fix one cause (attempt 1/10)…', c: 'warn', wait: 900 },
    { t: '  The agent changed 18 files. Gradus verifies them…', wait: 1600 },
    { t: '  Tests: 750 run, no new failures.', c: 'ok', wait: 900 },
    { t: '  Baseline: same behavior.', c: 'ok', lock: 0 },
    { t: 'Laravel 10 → 12 (via 11)', c: 'l', wait: 800 },
    { t: '  Constraints: laravel/framework ^12.0, php ^8.2, laravel/tinker ^2.10.1 …', wait: 700 },
    { t: '  Pages changed after the step: asking your agent to fix one cause (attempt 1/10)…', c: 'warn', wait: 900 },
    { t: '  The agent changed 6 files. Gradus verifies them…', wait: 1500 },
    { t: '  Tests: 750 run, no new failures.', c: 'ok', wait: 800 },
    { t: '  Baseline: same behavior.', c: 'ok', lock: 1 },
    { t: 'Laravel 12 → 13', c: 'l', wait: 800 },
    { t: '  Constraints: laravel/framework ^13.0, php ^8.3, laravel/tinker ^3.0, phpunit/phpunit ^12.0', wait: 700 },
    { t: '  Tests: 750 run, no new failures.', c: 'ok', wait: 900 },
    { t: '  Baseline: same behavior.', c: 'ok', lock: 2 },
    { t: 'PHP 8.3 → 8.5', c: 'p', wait: 800 },
    { t: '  php85-pdo-mysql-constants: 1 file(s)', wait: 600 },
    { t: '  Tests: 750 run, no new failures.', c: 'ok', wait: 800 },
    { t: '  Baseline: same behavior.', c: 'ok', lock: 3 },
    { t: 'Done', c: 'h', wait: 700 },
    { t: '  028e659 Laravel 8 → 10 (via 9): agent fix, verified by Gradus', c: 'sha' },
    { t: '  d4d1abf Laravel 10 → 12 (via 11): agent fix, verified by Gradus', c: 'sha' },
    { t: '  9cf6de7 PHP 8.5: PDO::MYSQL_ATTR_* → Pdo\\Mysql::ATTR_*', c: 'sha' },
    { t: '  … 8 commits on gradus/laravel-13, ready to review.', c: 'sha' },
  ],
};

// The decisions section's console: how a real decision prints (BookStack's intervention/image case), English like the CLI.
export const decisionExample: DemoLine[] = [
  { t: 'Decision needed: intervention/image 2 (no release since May 2022) or its current major', c: 'h' },
  { t: '' },
  { t: 'The packages for the new Laravel (laravolt/avatar) need intervention/image ^4.0; the app is on 2.x …', c: 'dim' },
  { t: '' },
  { t: 'Options:' },
  { t: '  * upgrade: Move to intervention/image ^4.0 and adapt the code that uses it', c: 'ok' },
  { t: '      · The app\'s Image:: calls are rewritten for the new API (by the coding agent, verified)', c: 'dim' },
  { t: '      · Generated images can differ in bytes: the baseline will show those pages', c: 'dim' },
  { t: '  - stay: Stay on intervention/image 2, the packages that need a newer one kept as local forks' },
  { t: '      · intervention/image 2 gets no more fixes, and it decodes the images users upload', c: 'dim' },
  { t: '' },
  { t: 'Recommended: upgrade — security first: version 2 no longer gets fixes and it decodes files users upload.', c: 'warn' },
  { t: 'Choose with: gradus upgrade --resume --decide=intervention-image=upgrade', c: 'dim' },
];
