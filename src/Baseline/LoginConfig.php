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
    ) {
    }

    /** @return array<string, string|bool|null> */
    public function toArray(): array
    {
        return ['path' => $this->loginPath, 'username' => $this->username, 'user_field' => $this->userField, 'password_field' => $this->passwordField, 'alternate_username' => $this->alternateUsername] + ($this->direct ? ['direct' => true] : []);
    }

    /** @param array<string, string|bool|null> $data */
    public static function fromArray(array $data): self
    {
        return new self((string) $data['path'], (string) $data['username'], $data['user_field'] ?? null, $data['password_field'] ?? null, $data['alternate_username'] ?? null, (bool) ($data['direct'] ?? false));
    }
}
