<?php

declare(strict_types=1);

namespace Gradus\Audit;

use Gradus\Console\Application;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Asks Packagist and the release sites again when the network stumbles: one lost answer must not stop an upgrade of an hour. */
final class PackagistClient
{
    public static function create(?HttpClientInterface $http = null, int $delay = 1000): HttpClientInterface
    {
        return new RetryableHttpClient(
            $http ?? HttpClient::create(['headers' => ['User-Agent' => 'gradus/' . Application::VERSION], 'timeout' => 30]),
            new GenericRetryStrategy(delayMs: $delay, multiplier: 2.0),
            3,
        );
    }
}
