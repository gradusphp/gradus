<?php

declare(strict_types=1);

namespace Gradus\Baseline;

final class LoginFailed extends \RuntimeException
{
    /** @param int|null $retryAfter seconds to wait, when the app only limits how often one may sign in (HTTP 429) */
    public function __construct(string $message, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message);
    }
}
