<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;

/**
 * On PHP 8.4 and later symfony/dom-crawler 7.4 parses pages with PHP's own HTML5 parser, which follows the standard as
 * browsers do: a <form> opened between the cells of a table row is closed on the spot, and its fields are left outside
 * it. A browser remembers which form the fields belong to; the crawler does not, so a test that fills in and submits
 * the form no longer finds its fields, although the page works.
 *
 * Nothing is changed: the templates are listed, with the way to write them that both understand (a form of its own and
 * fields that name it with the form attribute).
 */
final class FormsInTableRowsRule implements CodeRule
{
    /** After a row, a table or a cell that ended: what only prints nothing, then a form. */
    private const MISPLACED = '~<(?:/t[dhr]|(?:tr|tbody|thead|tfoot|table)\b(?:\{\{.*?\}\}|"[^"]*"|\'[^\']*\'|[^>"\'])*+)>'
        . '(?:\s++|\{\{--.*?--\}\}|<!--.*?-->|<\?php.*?\?>|@\w+(?:\s*(\((?:[^()]++|(?1))*+\)))?)*+'
        . '(<form\b|\{(?:\{|!!)\s*\\\\?(?:Collective\\\\Html\\\\)?Form(?:Facade)?::(?:open|model)\()~s';

    public function id(): string
    {
        return 'forms-in-table-rows';
    }

    public function title(): string
    {
        return 'PHP 8.4 / DomCrawler: forms opened between table cells, whose fields the tests no longer find';
    }

    public function appliesTo(StepContext $step): bool
    {
        $native = static fn (?string $crawler, string $php): bool => $crawler !== null
            && version_compare(ltrim($crawler, 'v'), '7.4', '>=') && version_compare($php, '8.4', '>=');

        return $native($step->lockedAfter['symfony/dom-crawler'] ?? null, $step->phpAfter)
            && !$native($step->lockedBefore['symfony/dom-crawler'] ?? null, $step->phpBefore);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        // Laravel's own HTTP tests do not submit forms: only the app whose tests read pages is concerned.
        $reads = false;
        foreach (PhpFiles::in($projectPath, ['tests']) as $absolute) {
            if (preg_match('/BrowserKit|DomCrawler|->(?:submitForm|press|selectButton)\s*\(/', (string) file_get_contents($absolute))) {
                $reads = true;
                break;
            }
        }
        $notes = [];
        foreach ($reads ? BladeFiles::in($projectPath) : [] as $relative => $absolute) {
            foreach (self::misplaced((string) file_get_contents($absolute)) as $line) {
                $notes[] = "{$relative}:{$line}: a form opened between table cells. On PHP 8.4 the tests no longer find its fields (browsers still do): move the form inside a cell, or give it an id and its fields the form attribute (<input form=\"that-id\">).";
            }
        }

        return new RuleOutcome([], $notes);
    }

    /** @return list<int> lines */
    public static function misplaced(string $template): array
    {
        preg_match_all(self::MISPLACED, $template, $m, PREG_OFFSET_CAPTURE);

        return array_values(array_unique(array_map(static fn (array $form) => substr_count($template, "\n", 0, $form[1]) + 1, $m[2] ?? [])));
    }
}
