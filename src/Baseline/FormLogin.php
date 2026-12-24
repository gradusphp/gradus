<?php

declare(strict_types=1);

namespace Gradus\Baseline;

use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Signs in through the application's own login form, as a browser would:
 * it finds the form that has a password field, fills it (the CSRF token is
 * already in the form), submits it and keeps the session cookies.
 *
 * Works with custom login pages, not just Laravel's default /login.
 * It cannot get past captchas or two-factor authentication.
 */
final class FormLogin
{
    private const MAX_WAITS = 2;
    private const MAX_WAIT = 90;

    /** @var callable(int): void */
    private $sleep;

    /**
     * @param DirectLogin|null $direct for a baseline that signs in through the app, not its form (LoginConfig::$direct)
     * @param (callable(int): void)|null $sleep
     */
    public function __construct(private readonly HttpClientInterface $http, private readonly ?DirectLogin $direct = null, ?callable $sleep = null)
    {
        $this->sleep = $sleep ?? static function (int $seconds): void {
            \Gradus\Console\Activity::status("Waiting {$seconds} s: the app limits how often one may sign in");
            sleep($seconds);
        };
    }

    /** @return string Value for a Cookie header carrying the authenticated session. */
    public function login(string $baseUrl, LoginConfig $config, #[\SensitiveParameter] string $password): string
    {
        return $this->session($baseUrl, $config, $password)['Cookie'];
    }

    /**
     * The headers a browser of this app sends once signed in: the session, and the CSRF token its JavaScript adds to
     * API calls. With both, the API routes an app calls from its own pages answer too: Passport's CreateFreshApiToken
     * puts the user in a cookie, and accepts it only together with that token. The token goes in both usual ways,
     * from the page's meta tag and from the XSRF cookie (axios): Passport cannot read the second in apps that
     * serialize their cookies (Snipe-IT).
     *
     * @return array{Origin: string, Cookie: string, 'X-CSRF-TOKEN'?: string, 'X-XSRF-TOKEN'?: string}
     */
    public function session(string $baseUrl, LoginConfig $config, #[\SensitiveParameter] string $password): array
    {
        // The app's own limit (Fortify: 5 sign-ins a minute), reached by Gradus's checks one after the other on a small,
        // fast app: nothing is broken, wait as told and sign in again.
        for ($waits = 0; ; $waits++) {
            try {
                return $this->answeredSession($baseUrl, $config, $password);
            } catch (LoginFailed $e) {
                if ($e->retryAfter === null || $e->retryAfter > self::MAX_WAIT || $waits >= self::MAX_WAITS) {
                    throw $e;
                }
                ($this->sleep)(max(1, $e->retryAfter));
            }
        }
    }

    /** @return array{Origin: string, Cookie: string, 'X-CSRF-TOKEN'?: string, 'X-XSRF-TOKEN'?: string} */
    private function answeredSession(string $baseUrl, LoginConfig $config, #[\SensitiveParameter] string $password): array
    {
        try {
            return $this->signIn($baseUrl, $config, $password);
        } catch (TransportExceptionInterface) {
            // The first pages of a large app, with nothing compiled or cached yet, can take longer than a request may
            // (Firefly III): the work they did is kept, so the second try is quick.
            try {
                return $this->signIn($baseUrl, $config, $password);
            } catch (TransportExceptionInterface $e) {
                throw new LoginFailed("The app did not answer while signing in, twice: {$e->getMessage()}");
            }
        }
    }

    /** @return array{Origin: string, Cookie: string, 'X-CSRF-TOKEN'?: string, 'X-XSRF-TOKEN'?: string} */
    private function signIn(string $baseUrl, LoginConfig $config, #[\SensitiveParameter] string $password): array
    {
        $baseUrl = rtrim($baseUrl, '/');
        $loginUrl = $baseUrl . '/' . ltrim($config->loginPath, '/');
        $browser = new HttpBrowser($this->http);
        if ($config->direct) {
            return $this->directSession($browser, $baseUrl, $loginUrl, $config);
        }

        $page = $this->open($browser, $loginUrl, $baseUrl);
        $status = $browser->getInternalResponse()->getStatusCode();
        if ($status >= 400) {
            throw new LoginFailed("The login page {$loginUrl} answered HTTP {$status}" . self::pageSays($page) . '.', self::retryAfter($browser));
        }

        $formNode = self::loginForm($page);
        if ($formNode === null) {
            $location = (string) $browser->getInternalResponse()->getHeader('Location');
            if (str_starts_with($location, 'https://') && self::onCopy($location, $baseUrl) !== null) {
                throw new LoginFailed("The app sends {$loginUrl} to https, and the copy is served over http: none of its pages can be read. Turn that off for the copy (a setting in its .env, or a middleware such as ForceHttps that should only act in production), then record the baseline.");
            }
            throw new LoginFailed("No form with a password field found at {$loginUrl}. Pass the page that shows the login form with --login-url.");
        }

        $passwordInputs = self::passwordInputs($formNode);
        $passwordField = $config->passwordField ?? ($passwordInputs->count() > 0 ? $passwordInputs->first()->attr('name') : null);
        $userField = $config->userField ?? self::guessUserField($formNode);
        if ($userField === null || $passwordField === null) {
            throw new LoginFailed('Could not tell which fields hold the username and password. Pass --login-user-field and --login-password-field.');
        }

        $form = $formNode->form();
        foreach ([$userField, $passwordField] as $field) {
            if (!$form->has($field)) {
                throw new LoginFailed("The login form has no field named '{$field}'.");
            }
        }
        $userInput = $formNode->filter('input[name="' . $userField . '"]');
        // A field named "current" can still say what it wants: id="email", placeholder="Enter email address".
        $hints = $userInput->count() > 0 ? strtolower($userInput->attr('id') . ' ' . $userInput->attr('placeholder')) : '';
        $looksLikeEmail = str_contains(strtolower($userField), 'mail') || ($userInput->count() > 0 && strtolower((string) $userInput->attr('type')) === 'email')
            || (!preg_match('/user|login|name/i', $userField) && str_contains($hints, 'mail') && !str_contains($hints, 'user'));
        $form[$userField] = $config->alternateUsername !== null && !$looksLikeEmail ? $config->alternateUsername : $config->username;
        $form[$passwordField] = $password;
        // Terms to accept at every sign-in: a box the form does not go without.
        foreach ($formNode->filter('input[type="checkbox"]') as $input) {
            if (!$input instanceof \DOMElement) {
                continue;
            }
            $box = $input->getAttribute('name');
            if ($box !== '' && !str_ends_with($box, '[]') && $form->has($box) && ($input->hasAttribute('required') || preg_match('/^(?:accept|agree|terms|tos|privacy|consent)/i', $box))) {
                $field = $form->get($box);
                if ($field instanceof \Symfony\Component\DomCrawler\Field\ChoiceFormField) {
                    $field->tick();
                }
            }
        }

        // Judge the login by the form's own response, not by the page it redirects to:
        // a landing page that errors (already broken, or broken by the upgrade) is the
        // baseline's business, not a failed login.
        $browser->followRedirects(false);
        $action = $form->getUri();
        $result = $form->getMethod() === 'POST' && ($own = self::onCopy($action, $baseUrl)) !== null && $own !== $action
            ? $browser->request('POST', $own, $form->getPhpValues())
            : $browser->submit($form);
        $response = $browser->getInternalResponse();
        $status = $response->getStatusCode();

        $loginPath = rtrim((string) parse_url($loginUrl, PHP_URL_PATH), '/');
        if ($status >= 300 && $status < 400) {
            $location = (string) $response->getHeader('Location');
            if (rtrim((string) parse_url($location, PHP_URL_PATH), '/') === $loginPath) {
                throw new LoginFailed('Sent back to the login page: wrong credentials, inactive user, or a user the app does not let in (role, verification).');
            }

            // Accepted by the form, but some apps check more on every page (active flag, role) and
            // log the session out at once. Open the landing page to find out now, not after every route.
            $own = self::onCopy($location, $baseUrl);
            if ($own === null) {
                return self::headers($browser, $baseUrl); // another site: not the copy's to open
            }
            $browser->request('GET', $own);
            $landing = $browser->getInternalResponse();
            if ($landing->getStatusCode() >= 300 && $landing->getStatusCode() < 400
                && rtrim((string) parse_url((string) $landing->getHeader('Location'), PHP_URL_PATH), '/') === $loginPath) {
                throw new LoginFailed("The form accepted the credentials, but the first page ({$location}) sent the user back to the login: the app rejects this user on every page (inactive account, missing role, or a database column/migration the app expects).");
            }
            $this->openFirstPage($browser, $baseUrl);
        } elseif ($status >= 400) {
            throw new LoginFailed("Submitting the login form returned HTTP {$status}" . ($status === 419 ? ' (CSRF/session expired: is SESSION_DOMAIN or APP_URL pointing elsewhere?)' : '') . '.', self::retryAfter($browser));
        } elseif (self::loginForm($result) !== null) {
            // Some apps re-render the form with errors instead of redirecting.
            throw new LoginFailed('Still on a login form after submitting: wrong credentials, inactive user, or the form needs more (captcha, 2FA).');
        }

        return self::headers($browser, $baseUrl);
    }

    /** @return array{Origin: string, Cookie: string, 'X-CSRF-TOKEN'?: string, 'X-XSRF-TOKEN'?: string} */
    private function directSession(HttpBrowser $browser, string $baseUrl, string $loginUrl, LoginConfig $config): array
    {
        if ($this->direct === null) {
            throw new LoginFailed('This baseline signs in through the app itself, which needs its working copy.');
        }
        foreach ($this->direct->cookies($baseUrl, $config) as $name => $value) {
            $browser->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie($name, $value, null, '/', (string) parse_url($baseUrl, PHP_URL_HOST)));
        }
        $browser->followRedirects(false);
        // Someone signed in is sent away from the login page; a guest gets its form.
        $page = $browser->request('GET', $loginUrl);
        if ($browser->getInternalResponse()->getStatusCode() < 300 && self::loginForm($page) !== null && !$this->opensGuardedPage($browser, $baseUrl)) {
            throw new LoginFailed('The app signed the test user in, but its login page still shows the form: the app rejects this user, or keeps sessions where they cannot be read again.');
        }
        $browser->request('GET', $baseUrl . '/');
        $this->openFirstPage($browser, $baseUrl);

        return self::headers($browser, $baseUrl);
    }

    /** A login page can show its form to everyone: a page that shows itself to this session, and not to a guest, settles it. */
    private function opensGuardedPage(HttpBrowser $browser, string $baseUrl): bool
    {
        foreach ($this->direct->guarded ?? [] as $path) {
            $page = $browser->request('GET', $baseUrl . $path);
            if ($browser->getInternalResponse()->getStatusCode() >= 300 || self::loginForm($page) !== null) {
                continue;
            }
            $guest = $this->http->request('GET', $baseUrl . $path, ['max_redirects' => 0]);
            if ($guest->getStatusCode() >= 300) {
                return true;
            }
        }

        return false;
    }

    /** What an error page is about, from its title. */
    /** Seconds until the app takes another sign-in; null when that is not what it answered. */
    private static function retryAfter(HttpBrowser $browser): ?int
    {
        $response = $browser->getInternalResponse();
        if ($response->getStatusCode() !== 429) {
            return null;
        }
        $seconds = (int) $response->getHeader('Retry-After');

        return $seconds > 0 ? $seconds : 60;
    }

    private static function pageSays(Crawler $page): string
    {
        try {
            $title = $page->filter('title');
            $text = $title->count() > 0 ? trim((string) preg_replace('/\s+/', ' ', $title->first()->text(''))) : '';
        } catch (\Throwable) {
            return '';
        }

        return $text !== '' ? ' (' . mb_strimwidth($text, 0, 200, '…') . ')' : '';
    }

    /** @return array{Origin: string, Cookie: string, 'X-CSRF-TOKEN'?: string, 'X-XSRF-TOKEN'?: string} */
    private static function headers(HttpBrowser $browser, string $baseUrl): array
    {
        $cookies = $browser->getCookieJar()->allValues($baseUrl . '/');
        if ($cookies === []) {
            throw new LoginFailed('Signed in, but the application set no session cookie.');
        }

        // Origin: Sanctum opens the API to the session only for requests from the app's own pages.
        $headers = ['Origin' => rtrim($baseUrl, '/'), 'Cookie' => implode('; ', array_map(static fn (string $name, string $value) => "{$name}={$value}", array_keys($cookies), $cookies))];
        $token = self::csrfToken($browser);
        if ($token !== null) {
            $headers['X-CSRF-TOKEN'] = $token;
        }
        // Laravel's own name for it; the cookie jar has already undone the URL encoding, as axios does.
        if (($cookies['XSRF-TOKEN'] ?? '') !== '') {
            $headers['X-XSRF-TOKEN'] = $cookies['XSRF-TOKEN'];
        }

        return $headers;
    }

    /**
     * Follows the landing page's redirects ("/" to "/home") to a page that is one: Passport sets its cookie on pages,
     * not on redirects. Stays on the app's host, and gives up quietly: the login itself already worked.
     */
    private function openFirstPage(HttpBrowser $browser, string $baseUrl): void
    {
        for ($hops = 0; $hops < 3; $hops++) {
            $response = $browser->getInternalResponse();
            $location = (string) $response->getHeader('Location');
            $own = $location === '' ? null : self::onCopy($location, $baseUrl);
            if ($response->getStatusCode() < 300 || $response->getStatusCode() >= 400 || $own === null) {
                return;
            }
            $browser->request('GET', $own);
        }
    }

    /** The login page, after the redirects that stay on the copy. */
    private function open(HttpBrowser $browser, string $url, string $baseUrl): Crawler
    {
        $browser->followRedirects(false);
        $page = $browser->request('GET', $url);
        for ($hops = 0; $hops < 5; $hops++) {
            $response = $browser->getInternalResponse();
            $location = (string) $response->getHeader('Location');
            $own = $location === '' ? null : self::onCopy($location, $baseUrl);
            if ($response->getStatusCode() < 300 || $response->getStatusCode() >= 400 || $own === null) {
                break;
            }
            $page = $browser->request('GET', $own);
        }

        return $page;
    }

    /**
     * An address of the app, where the copy answers: an app that forces https, or leaves the port out, writes its own
     * addresses as https://127.0.0.1/home (UNIT3D). Relative ones stay as they are; null for another site.
     */
    private static function onCopy(string $url, string $baseUrl): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host)) {
            return $url;
        }
        if (strcasecmp($host, (string) parse_url($baseUrl, PHP_URL_HOST)) !== 0) {
            return null;
        }
        $query = parse_url($url, PHP_URL_QUERY);

        return rtrim($baseUrl, '/') . '/' . ltrim((string) parse_url($url, PHP_URL_PATH), '/') . (is_string($query) ? "?{$query}" : '');
    }

    /** The token in the first page's <meta name="csrf-token">, as Laravel's layouts have it. */
    private static function csrfToken(HttpBrowser $browser): ?string
    {
        try {
            $meta = $browser->getCrawler()->filter('meta[name="csrf-token"]');
            $token = $meta->count() > 0 ? trim((string) $meta->first()->attr('content')) : '';
        } catch (\Throwable) {
            return null; // not HTML
        }

        return $token !== '' ? $token : null;
    }

    private static function loginForm(Crawler $page): ?Crawler
    {
        try {
            $forms = $page->filter('form')->reduce(static fn (Crawler $form) => self::passwordInputs($form)->count() > 0);
        } catch (\Throwable) {
            return null; // not HTML
        }

        return $forms->count() > 0 ? $forms->first() : null;
    }

    /**
     * Password inputs, including those whose type is set by JavaScript for a "show password" toggle
     * (Alpine's :type="show ? 'password' : 'text'" in Breeze-style forms has no type attribute at all).
     */
    private static function passwordInputs(Crawler $form): Crawler
    {
        $inputs = $form->filter('input')->reduce(static function (Crawler $input) {
            $type = strtolower((string) ($input->attr('type') ?? ''));
            if ($type === 'password') {
                return true;
            }
            if (in_array($type, ['hidden', 'checkbox', 'radio', 'submit', 'button'], true)) {
                return false;
            }
            foreach ([':type', 'x-bind:type', 'v-bind:type'] as $bound) {
                if (str_contains(strtolower((string) $input->attr($bound)), 'password')) {
                    return true;
                }
            }

            return (bool) preg_match('/^(password|passwd|pwd)$/i', (string) ($input->attr('name') ?? $input->attr('id')));
        });

        return self::visible($inputs);
    }

    /**
     * Without the decoys some forms put first so that browsers autofill them instead of the real fields (Snipe-IT's
     * password_fake, style="display:none"). All of them when every one is hidden: a form that JavaScript reveals.
     */
    private static function visible(Crawler $inputs): Crawler
    {
        $visible = $inputs->reduce(static fn (Crawler $input) => $input->attr('hidden') === null
            && strtolower((string) $input->attr('aria-hidden')) !== 'true'
            && !preg_match('/display\s*:\s*none|visibility\s*:\s*hidden/i', (string) $input->attr('style')));

        return $visible->count() > 0 ? $visible : $inputs;
    }

    private static function guessUserField(Crawler $form): ?string
    {
        $passwords = array_map(static fn (\DOMNode $n) => $n, iterator_to_array(self::passwordInputs($form)));
        $candidates = $form->filter('input')->reduce(static function (Crawler $input) use ($passwords) {
            $type = strtolower((string) ($input->attr('type') ?? 'text'));

            return in_array($type, ['text', 'email'], true) && $input->attr('name') !== null && !in_array($input->getNode(0), $passwords, true);
        });

        $candidates = self::visible($candidates);

        // Prefer an obviously named field, else the first visible text input.
        foreach ($candidates as $node) {
            if (preg_match('/user|email|login|account|name/i', (string) $node->getAttribute('name'))) {
                return $node->getAttribute('name');
            }
        }

        return $candidates->count() > 0 ? $candidates->first()->attr('name') : null;
    }
}
