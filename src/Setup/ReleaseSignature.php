<?php

declare(strict_types=1);

namespace Gradus\Setup;

/**
 * Checks that a release file was signed by one of Gradus's release keys (data/release-keys.json). The SHA-256 next to
 * a release only catches a broken download: whoever can change the release can change it too. The signature is made
 * on a maintainer's machine with a key that never reaches GitHub, so a stolen account or a compromised CI cannot
 * publish a release that installs.
 *
 * gradus.phar.sig is JSON: {"key": "<key id>", "signature": "<base64 Ed25519 signature of the file>"}.
 */
final class ReleaseSignature
{
    /** @return array<string, string> key id => base64 public key */
    public static function trustedKeys(?string $file = null): array
    {
        $data = json_decode((string) @file_get_contents($file ?? dirname(__DIR__, 2) . '/data/release-keys.json'), true);

        return is_array($data['keys'] ?? null) ? array_map('strval', $data['keys']) : [];
    }

    /**
     * The installers carry the keys themselves, since they run before any Gradus is installed: one line in each
     * (RELEASE_KEYS='…' in install.sh, $ReleaseKeys = '…' in install.ps1).
     *
     * @param array<string, string> $keys
     * @return array{string, string} install.sh and install.ps1 with these keys
     */
    public static function installersWithKeys(string $sh, string $ps1, array $keys): array
    {
        $json = json_encode((object) $keys, JSON_UNESCAPED_SLASHES);

        return [
            (string) preg_replace("/^RELEASE_KEYS='[^']*'$/m", "RELEASE_KEYS='{$json}'", $sh, 1),
            (string) preg_replace('/^\$ReleaseKeys = \'[^\']*\'$/m', "\$ReleaseKeys = '{$json}'", $ps1, 1),
        ];
    }

    /** @return array<string, string>|null the keys an installer carries, null when its line is missing */
    public static function keysInInstaller(string $script): ?array
    {
        if (!preg_match("/^(?:RELEASE_KEYS=|\\\$ReleaseKeys = )'([^']*)'$/m", $script, $m)) {
            return null;
        }
        $keys = json_decode($m[1], true);

        return is_array($keys) ? $keys : null;
    }

    /** The id of a public key: the first 16 hex characters of its SHA-256. */
    public static function keyId(string $publicKey): string
    {
        return substr(hash('sha256', $publicKey), 0, 16);
    }

    public static function sign(string $content, string $secretKey, string $publicKey): string
    {
        return json_encode(['key' => self::keyId($publicKey), 'signature' => base64_encode(sodium_crypto_sign_detached($content, $secretKey))], JSON_UNESCAPED_SLASHES) . "\n";
    }

    /**
     * @param array<string, string> $keys key id => base64 public key
     * @throws \RuntimeException when the signature is missing, malformed, by an unknown key, or does not match
     */
    public static function verify(string $content, string $signatureFile, array $keys): void
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            throw new \RuntimeException("PHP's sodium extension is missing: it is needed to check the release's signature (enable it in php.ini).");
        }
        $sig = json_decode($signatureFile, true);
        $id = is_array($sig) && is_string($sig['key'] ?? null) ? $sig['key'] : null;
        $signature = is_array($sig) && is_string($sig['signature'] ?? null) ? base64_decode($sig['signature'], true) : false;
        if ($id === null || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new \RuntimeException('The release signature (gradus.phar.sig) is malformed: nothing was changed.');
        }
        $public = isset($keys[$id]) ? base64_decode($keys[$id], true) : false;
        if ($public === false || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new \RuntimeException("The release is signed by a key this Gradus does not trust ({$id}): nothing was changed. Reinstall from https://github.com/gradusphp/gradus/releases if the keys changed.");
        }
        if (!sodium_crypto_sign_verify_detached($signature, $content, $public)) {
            throw new \RuntimeException('The release signature does not match the download: nothing was changed.');
        }
    }
}
