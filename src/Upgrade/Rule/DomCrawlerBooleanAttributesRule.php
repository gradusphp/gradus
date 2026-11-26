<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * symfony/dom-crawler parses pages with an HTML5 parser from 6.1 on (masterminds/html5 became a requirement; PHP 8.4's
 * own parser in 7.4). For a bare boolean attribute (<input checked>) libxml gave the value "checked", the HTML5
 * parser gives "": a test selector like input[checked=checked] no longer finds the element, and the test fails
 * although the page did not change (found by your agent on BookStack).
 *
 * In the tests, [checked=checked], [selected="selected"] and the like become [checked], [selected]: the presence of
 * the attribute, which is what makes a box checked in a browser, whatever its value. The app's code is not touched.
 */
final class DomCrawlerBooleanAttributesRule implements CodeRule
{
    private const ATTRIBUTES = 'checked|selected|disabled|readonly|required|multiple|autofocus|hidden|open|novalidate|formnovalidate|async|defer';

    public function id(): string
    {
        return 'dom-crawler-boolean-attributes';
    }

    public function title(): string
    {
        return 'DomCrawler HTML5 parsing: test selectors [checked=checked] → [checked] (the page is the same)';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->packageReachesMajor('symfony/dom-crawler', 6);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $changed = [];
        foreach (PhpFiles::in($projectPath, ['tests']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            $new = (string) preg_replace('/\[\s*(' . self::ATTRIBUTES . ')\s*=\s*(\\\\?["\']?)\1\2\s*\]/i', '[$1]', $code);
            if ($new !== $code) {
                file_put_contents($absolute, $new);
                $changed[] = $relative;
            }
        }

        return new RuleOutcome($changed, []);
    }
}
