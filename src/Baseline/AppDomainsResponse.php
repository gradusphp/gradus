<?php

declare(strict_types=1);

namespace Gradus\Baseline;

use Symfony\Contracts\HttpClient\ResponseInterface;

/** An answer of the copy with the addresses on its own domains written as the copy's address (see AppDomains). */
final class AppDomainsResponse implements ResponseInterface
{
    private readonly string $pattern;

    /** @param list<string> $domains */
    public function __construct(private readonly ResponseInterface $response, array $domains, private readonly int $port)
    {
        // The port is the copy's or none: http://localhost:3000 is another program's.
        $this->pattern = '~(?<=//|\\\\/\\\\/)(?:' . implode('|', array_map(static fn (string $d) => preg_quote($d, '~'), $domains)) . ")(?::{$port})?(?![\\w.:-])~i";
    }

    public function getStatusCode(): int
    {
        return $this->response->getStatusCode();
    }

    public function getHeaders(bool $throw = true): array
    {
        $headers = $this->response->getHeaders($throw);
        if (isset($headers['location'])) {
            $headers['location'] = array_map($this->onCopy(...), $headers['location']);
        }

        return $headers;
    }

    public function getContent(bool $throw = true): string
    {
        $content = $this->response->getContent($throw);
        $type = $this->response->getHeaders(false)['content-type'][0] ?? 'text/html';

        return preg_match('~text/|json|javascript|xml~i', $type) ? $this->onCopy($content) : $content;
    }

    public function toArray(bool $throw = true): array
    {
        return (array) json_decode($this->getContent($throw), true, flags: JSON_THROW_ON_ERROR);
    }

    public function cancel(): void
    {
        $this->response->cancel();
    }

    public function getInfo(?string $type = null): mixed
    {
        return $this->response->getInfo($type);
    }

    private function onCopy(string $text): string
    {
        return preg_replace($this->pattern, "127.0.0.1:{$this->port}", $text) ?? $text;
    }
}
