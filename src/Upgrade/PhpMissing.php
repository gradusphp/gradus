<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

/** The machine lacks a PHP version or an extension the app needs: nothing is wrong with the app, php:install can add them. */
final class PhpMissing extends UpgradeFailed
{
    /**
     * @param list<string> $versions PHP minors to install
     * @param array<string, list<string>> $extensions minor => extensions it lacks
     */
    public function __construct(string $message, public readonly array $versions = [], public readonly array $extensions = [])
    {
        parent::__construct($message);
    }
}
