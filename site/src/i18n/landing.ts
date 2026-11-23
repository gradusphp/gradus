// Copy of the landing page, one object per language. The numbers in `apps` are real runs (sandbox copies of each
// project's public release, upgraded by Lockstep with an AI agent for the code rules could not fix): keep them in sync with the runs.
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
    title: 'Lockstep: upgrade Laravel and PHP together, verified',
    description: 'Lockstep upgrades a Laravel app and its PHP version one step at a time, on your machine, and checks every page and test after each step.',
    nav: { docs: 'Docs', github: 'GitHub', other: 'Italiano', otherHref: '/it/' },
    hero: {
      title: 'Upgrade Laravel and PHP in lockstep.',
      lead: 'Lockstep moves an old Laravel app to the current release, and its PHP with it, one step at a time. After every step it runs your tests and opens every page the app had, signed in, and compares them with before. It runs on your machine and never pushes.',
      primary: 'Start your first upgrade',
      primaryHref: '/docs/start/first-upgrade/',
      secondary: 'How it works',
      secondaryHref: '/docs/guides/how-it-works/',
      diagramCaption: 'BookStack v21.12, as Lockstep upgraded it: four steps, each one verified before the next. A shortened replay of the real run.',
      replay: 'Replay',
      theme: { dark: 'Dark theme', light: 'Light theme' },
      rails: { laravel: 'Laravel', php: 'PHP' },
      via: 'via',
      checked: 'tests and pages checked',
      done: '750 tests pass. Every page compared.',
    },
    proof: {
      title: 'Four open-source apps, from Laravel 8 to 13',
      lead: 'We took an old public release of each app, from the days they ran Laravel 8, and let Lockstep take it to Laravel 13 and PHP 8.5. Where rules were not enough, an AI agent fixed the code, and Lockstep verified every change.',
      cols: { app: 'App', from: 'Started from', php: 'PHP', tests: 'Tests passing', commits: 'Commits', agent: 'by the agent' },
      to: 'Laravel 13, PHP 8.5',
      note: 'Their maintainers made the same journey by hand, over years, and the current releases are already modern. These are sandbox copies; the projects are not affiliated with Lockstep.',
    },
    run: {
      title: 'A run, from start to branch',
      steps: [
        { title: 'Make a working copy', text: 'Your project is only read. The copy gets its own database, a .env with mail, queues and external keys off, and a test user with a random password.', cmd: 'lockstep init ~/code/shop --copy-database --php=8.1' },
        { title: 'Read the plan', text: 'The Laravel majors to cross, when PHP moves, the packages that block, the known vulnerabilities, and the decisions ahead.', cmd: 'lockstep audit ~/code/shop-upgrade --php=8.1' },
        { title: 'Upgrade', text: 'One commit per change on a new branch. Rules do the mechanical work; your agent fixes what is specific to your code, one cause at a time.', cmd: 'lockstep upgrade ~/code/shop-upgrade --php=8.1 --agent=claude' },
        { title: 'Review the branch', text: 'Like a colleague\'s pull request, with a list of what to look at: decisions, forks, agent commits, pages that changed.', cmd: 'git log --oneline main..lockstep/laravel-13' },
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
        'Your own agent, on your plan or API key: Claude Code, Codex, Gemini CLI or OpenCode. Lockstep never sees your credentials.',
        'The agent only edits files, and its work is verified like any other change.',
        'When a choice is yours, it stops, explains the options, and recommends one.',
      ],
    },
    shift: {
      title: 'Already upgraded with another tool?',
      text: 'Run the same checks on any branch, whoever made it: a Laravel Shift pull request, a colleague, a composer update.',
      cmd: 'lockstep verify . --base=main -o verify.md',
    },
    footer: {
      license: 'Source-available under the Functional Source License (FSL-1.1-ALv2): free for any use, including paid upgrade work for your clients. Each version becomes Apache 2.0 after two years.',
      trademark: 'Laravel is a trademark of Laravel Holdings Inc. Lockstep is an independent project, not affiliated with or endorsed by Laravel.',
      docs: 'Documentation',
      commands: 'Commands',
      security: 'Security',
    },
    copyLabel: 'Copy',
    copied: 'Copied',
  },
  it: {
    htmlLang: 'it',
    title: 'Lockstep: aggiorna Laravel e PHP insieme, con verifica',
    description: 'Lockstep aggiorna un\'app Laravel e la sua versione di PHP un passo alla volta, sul tuo computer, e controlla ogni pagina e ogni test dopo ogni passo.',
    nav: { docs: 'Documentazione', github: 'GitHub', other: 'English', otherHref: '/' },
    hero: {
      title: 'Aggiorna Laravel e PHP allo stesso passo.',
      lead: 'Lockstep porta un\'app Laravel vecchia alla release attuale, e il suo PHP insieme a lei, un passo alla volta. Dopo ogni passo esegue i tuoi test, apre con il login ogni pagina che l\'app aveva e la confronta con prima. Gira sul tuo computer e non fa mai push.',
      primary: 'Inizia il primo upgrade',
      primaryHref: '/it/docs/start/first-upgrade/',
      secondary: 'Come funziona',
      secondaryHref: '/it/docs/guides/how-it-works/',
      diagramCaption: 'BookStack v21.12, come l\'ha aggiornato Lockstep: quattro passi, ognuno verificato prima del successivo. Una replica accorciata dell\'esecuzione reale.',
      replay: 'Rivedi',
      theme: { dark: 'Tema scuro', light: 'Tema chiaro' },
      rails: { laravel: 'Laravel', php: 'PHP' },
      via: 'via',
      checked: 'test e pagine controllati',
      done: '750 test passano. Ogni pagina confrontata.',
    },
    proof: {
      title: 'Quattro app open source, da Laravel 8 a 13',
      lead: 'Abbiamo preso una vecchia release pubblica di ogni app, di quando giravano su Laravel 8, e Lockstep l\'ha portata a Laravel 13 e PHP 8.5. Dove le regole non bastavano, un agente AI ha corretto il codice e Lockstep ha verificato ogni modifica.',
      cols: { app: 'App', from: 'Partenza', php: 'PHP', tests: 'Test che passano', commits: 'Commit', agent: 'dell\'agente' },
      to: 'Laravel 13, PHP 8.5',
      note: 'I loro manutentori hanno fatto lo stesso percorso a mano, in anni, e le release attuali sono già moderne. Queste sono copie in sandbox; i progetti non sono affiliati a Lockstep.',
    },
    run: {
      title: 'Un\'esecuzione, dall\'inizio al branch',
      steps: [
        { title: 'Crea una copia di lavoro', text: 'Il tuo progetto viene solo letto. La copia ha il suo database, un .env con mail, code e chiavi esterne spente, e un utente di test con password casuale.', cmd: 'lockstep init ~/code/shop --copy-database --php=8.1' },
        { title: 'Leggi il piano', text: 'Le major di Laravel da attraversare, quando si sposta PHP, i pacchetti che bloccano, le vulnerabilità note e le decisioni da prendere.', cmd: 'lockstep audit ~/code/shop-upgrade --php=8.1' },
        { title: 'Aggiorna', text: 'Un commit per ogni modifica, su un branch nuovo. Le regole fanno il lavoro meccanico; il tuo agente corregge ciò che è specifico del tuo codice, una causa alla volta.', cmd: 'lockstep upgrade ~/code/shop-upgrade --php=8.1 --agent=claude' },
        { title: 'Rivedi il branch', text: 'Come la pull request di un collega, con l\'elenco di cosa guardare: decisioni, fork, commit dell\'agente, pagine cambiate.', cmd: 'git log --oneline main..lockstep/laravel-13' },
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
        'Il tuo agente, sul tuo piano o sulla tua chiave API: Claude Code, Codex, Gemini CLI o OpenCode. Lockstep non vede mai le tue credenziali.',
        'L\'agente modifica solo file, e il suo lavoro viene verificato come qualsiasi altra modifica.',
        'Quando la scelta è tua si ferma, spiega le opzioni e ne consiglia una.',
      ],
    },
    shift: {
      title: 'Hai già aggiornato con un altro strumento?',
      text: 'Esegui gli stessi controlli su qualsiasi branch, chiunque l\'abbia fatto: una pull request di Laravel Shift, un collega, un composer update.',
      cmd: 'lockstep verify . --base=main -o verify.md',
    },
    footer: {
      license: 'Sorgente disponibile con la Functional Source License (FSL-1.1-ALv2): gratis per qualsiasi uso, compresi gli upgrade a pagamento per i tuoi clienti. Ogni versione diventa Apache 2.0 dopo due anni.',
      trademark: 'Laravel è un marchio di Laravel Holdings Inc. Lockstep è un progetto indipendente, non affiliato né approvato da Laravel.',
      docs: 'Documentazione',
      commands: 'Comandi',
      security: 'Sicurezza',
    },
    copyLabel: 'Copia',
    copied: 'Copiato',
  },
} as const;

// The hero's console: a shortened replay of Lockstep upgrading BookStack v21.12 (the real run's steps, commits and
// numbers; output condensed). `lock` locks the bar of that step in the track when the line appears; `wait` is the
// pause before the line, in ms. CLI output is English in every language, like the tool.
export type DemoLine = { t: string; c?: 'h' | 'dim' | 'ok' | 'warn' | 'l' | 'p' | 'sha'; wait?: number; lock?: number };
// The agent id in the command changes at every replay: any supported agent works, and the output names none.
export const demo: { command: string; agents: string[]; lines: DemoLine[] } = {
  command: 'lockstep upgrade ~/code/bookstack-upgrade --php=8.1 --agent={agent}',
  agents: ['claude', 'codex', 'gemini', 'opencode'],
  lines: [
    { t: 'Lockstep — upgrade', c: 'h', wait: 500 },
    { t: '  From   Laravel 8.76 on PHP 8.1', c: 'dim' },
    { t: '  To     Laravel 13 on PHP 8.5', c: 'dim' },
    { t: '  Agent  your AI agent, on your own plan', c: 'dim' },
    { t: 'Tests on the current version: 750 tests, all passing.', c: 'ok', wait: 900 },
    { t: 'Baseline recorded again: 116 pages, signed in as the test user.', c: 'ok', wait: 900 },
    { t: 'Working on branch lockstep/laravel-13. Nothing is pushed.', c: 'dim' },
    { t: 'Laravel 8 → 10 (via 9)', c: 'l', wait: 900 },
    { t: '  Constraints: laravel/framework ^10.0, php ^8.1, barryvdh/laravel-dompdf ^3.0 …', wait: 700 },
    { t: '  vendor-return-types: 2 file(s)' },
    { t: '  Tests failing after the step: asking your agent to fix one cause (attempt 1/10)…', c: 'warn', wait: 900 },
    { t: '  The agent changed 18 files. Lockstep verifies them…', wait: 1600 },
    { t: '  Tests: 750 run, no new failures.', c: 'ok', wait: 900 },
    { t: '  Baseline: same behavior.', c: 'ok', lock: 0 },
    { t: 'Laravel 10 → 12 (via 11)', c: 'l', wait: 800 },
    { t: '  Constraints: laravel/framework ^12.0, php ^8.2, laravel/tinker ^2.10.1 …', wait: 700 },
    { t: '  Pages changed after the step: asking your agent to fix one cause (attempt 1/10)…', c: 'warn', wait: 900 },
    { t: '  The agent changed 6 files. Lockstep verifies them…', wait: 1500 },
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
    { t: '  028e659 Laravel 8 → 10 (via 9): agent fix, verified by Lockstep', c: 'sha' },
    { t: '  d4d1abf Laravel 10 → 12 (via 11): agent fix, verified by Lockstep', c: 'sha' },
    { t: '  9cf6de7 PHP 8.5: PDO::MYSQL_ATTR_* → Pdo\\Mysql::ATTR_*', c: 'sha' },
    { t: '  … 8 commits on lockstep/laravel-13, ready to review.', c: 'sha' },
  ],
};
