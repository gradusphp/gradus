<?php

declare(strict_types=1);

namespace Gradus\Upgrade;

final class TestRun
{
    /**
     * @param list<string> $names every test case that ran, "Class::method" (data sets included)
     * @param array<string, string> $failed name => first line of the failure or error
     */
    public function __construct(public readonly array $names, public readonly array $failed)
    {
    }

    public static function fromJunit(string $xml): self
    {
        $doc = new \SimpleXMLElement($xml);
        $names = [];
        $failed = [];
        foreach ($doc->xpath('//testcase') ?: [] as $case) {
            $name = ((string) $case['class'] ?: (string) $case['file']) . '::' . $case['name'];
            $names[] = $name;
            foreach (['failure', 'error'] as $kind) {
                if (isset($case->{$kind})) {
                    $message = trim((string) $case->{$kind});
                    $lines = preg_split('/(?>\r\n|\n|\r)/', $message) ?: [];
                    // JUnit repeats the test name on the first line; the cause is on the next one.
                    $failed[$name] = trim($lines[1] ?? $lines[0] ?? $kind);
                }
            }
        }

        return new self($names, $failed);
    }

    public function count(): int
    {
        return count($this->names);
    }

    /** @return array<string, string> failures that did not fail before */
    public function newFailuresSince(self $before): array
    {
        return array_diff_key($this->failed, $before->failed);
    }

    /** @return list<string> tests that ran before and no longer run */
    public function missingSince(self $before): array
    {
        return array_values(array_diff($before->names, $this->names));
    }
}
