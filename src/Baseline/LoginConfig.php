<?php

declare(strict_types=1);

namespace Gradus\Baseline;

/**
 * How to sign in before recording. Saved with the baseline so that
 * baseline:compare can sign in the same way. The password is never part of it.
 */
final class LoginConfig
{
    public function __construct(
        public readonly string $loginPath,
        public readonly string $username,
        public readonly ?string $userField = null,
        public readonly ?string $passwordField = null,
        /** Used instead of $username when the form's user field is not an email field (the test user has both). */
        public readonly ?string $alternateUsername = null,
        /** The login form cannot be passed by a program (captcha, second factor): the app signs the test user in itself (DirectLogin). */
        public readonly bool $direct = false,
        /** @var array<string, string> what the session holds from the start: a choice the app asks for before showing anything (the company to work in) */
        public readonly array $session = [],
    ) {
    }

    /** Only the app itself can write in its session: it signs the user in too. @param array<string, string> $session */
    public function withSession(array $session): self
    {
        return $session === [] ? $this : new self($this->loginPath, $this->username, $this->userField, $this->passwordField, $this->alternateUsername, true, $session);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['path' => $this->loginPath, 'username' => $this->username, 'user_field' => $this->userField, 'password_field' => $this->passwordField, 'alternate_username' => $this->alternateUsername] + ($this->direct ? ['direct' => true] : []) + ($this->session !== [] ? ['session' => $this->session] : []);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self((string) $data['path'], (string) $data['username'], $data['user_field'] ?? null, $data['password_field'] ?? null, $data['alternate_username'] ?? null, (bool) ($data['direct'] ?? false), array_map('strval', (array) ($data['session'] ?? [])));
    }

    /**
     * The app's login page: at one of the usual addresses, or the route the framework itself sends guests to ("login"),
     * wherever it is (Laravellte: "/").
     *
     * @param list<Route> $routes
     */
    public static function pageAmong(array $routes): ?string
    {
        $pages = array_filter($routes, static fn (Route $r) => in_array('GET', $r->methods, true) && !str_contains($r->uri, '{'));
        foreach ($pages as $route) {
            if (in_array(trim($route->uri, '/'), ['login', 'admin/login', 'auth/login'], true)) {
                return '/' . trim($route->uri, '/');
            }
        }
        foreach ($pages as $route) {
            if ($route->name === 'login' && !str_starts_with($route->uri, 'api/')) {
                return '/' . trim($route->uri, '/');
            }
        }

        return null;
    }

    /**
     * Without one of those, the page whose own address the app's sign-in code takes the form at. A guess: it may be another
     * kind of user's (Invoice Ninja's client/login lets in customers, not the staff), so nobody getting in is no error.
     *
     * @param list<Route> $routes
     */
    public static function guessedAmong(array $routes): ?string
    {
        $pages = array_filter($routes, static fn (Route $r) => in_array('GET', $r->methods, true) && !str_contains($r->uri, '{'));
        foreach ($routes as $form) {
            // LoginController@login, AuthController@authenticate, …: not the action that shows the page, nor api/, nor
            // the framework's own (broadcasting/auth is BroadcastController@authenticate).
            if (!in_array('POST', $form->methods, true) || str_starts_with($form->uri, 'api/') || str_starts_with(ltrim($form->action, '\\'), 'Illuminate\\')
                || !preg_match('/(?:\\\\(?:Log|Sign)in(?:Controller)?@(?!register|logout|signout)\w+|@\w*(?:log|sign)_?in\w*|@authenticate)$/i', $form->action)) {
                continue;
            }
            foreach ($pages as $route) {
                if ($route->uri === $form->uri) {
                    return '/' . trim($route->uri, '/');
                }
            }
        }

        return null;
    }
}
