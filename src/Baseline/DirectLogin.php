<?php

declare(strict_types=1);

namespace Gradus\Baseline;

use Symfony\Component\Process\Process;

/** Signs the test user in through the app itself instead of its login form (see direct-login-helper.php). */
final class DirectLogin
{
    /** @var list<string> pages of the app only for who is signed in, known after cookies() */
    public array $guarded = [];

    public function __construct(private readonly string $projectPath, private readonly string $phpBinary)
    {
    }

    /** @return array<string, string> the signed-in session's cookies */
    public function cookies(string $baseUrl, LoginConfig $config): array
    {
        $input = (string) tempnam(sys_get_temp_dir(), 'lu-login-');
        file_put_contents($input, json_encode(['url' => $baseUrl, 'email' => $config->username, 'username' => $config->alternateUsername, 'session' => $config->session]));
        // The app's own PHP runs the helper: inside the .phar it is not a file that PHP can run, so copy it out first.
        $helper = (string) tempnam(sys_get_temp_dir(), 'lu-login-');
        copy(__DIR__ . '/direct-login-helper.php', $helper);
        try {
            $process = new Process([$this->phpBinary, $helper, $this->projectPath, $input], $this->projectPath, null, null, 120);
            \Gradus\Console\Activity::run($process, 'Signing in through the app', private: true);
        } finally {
            @unlink($helper);
            @unlink($input);
        }
        $output = $process->getOutput();
        $marker = strrpos($output, '@@LU@@');
        $result = $marker !== false ? json_decode(substr($output, $marker + 6), true) : null;
        if (!is_array($result) || ($result['cookies'] ?? []) === []) {
            throw new LoginFailed('Signing in through the app failed: ' . ($result['error'] ?? trim(substr($process->getErrorOutput() . $output, -600))));
        }

        $this->guarded = array_values(array_filter((array) ($result['guarded'] ?? []), 'is_string'));

        return $result['cookies'];
    }
}
