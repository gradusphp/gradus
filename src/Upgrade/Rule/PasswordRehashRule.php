<?php

declare(strict_types=1);

namespace Gradus\Upgrade\Rule;

use Gradus\Upgrade\StepContext;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Laravel 11 hashes a password again when somebody signs in and the hashing cost changed (bcrypt went from 10 to 12 rounds),
 * and saves it through the model. A model that hashes whatever it is given then hashes the hash:
 *
 *     public function setPasswordAttribute($value) { $this->attributes['password'] = bcrypt($value); }
 *
 * The first sign-in after the upgrade works and every later one fails: users are locked out of their accounts, one by one.
 * Such an app keeps what it did up to Laravel 10, 'rehash_on_login' => false in config/hashing.php. A mutator that looks
 * before hashing (Hash::needsRehash(), Hash::isHashed()) is safe and changes nothing.
 */
final class PasswordRehashRule implements CodeRule
{
    private const FILE = 'config/hashing.php';

    public function id(): string
    {
        return 'laravel11-password-rehash';
    }

    public function title(): string
    {
        return 'Laravel 11: a model hashes every password it is given, so signing in must not hash it again';
    }

    public function appliesTo(StepContext $step): bool
    {
        return $step->reachesLaravel(11);
    }

    public function apply(string $projectPath, StepContext $step): RuleOutcome
    {
        $models = [];
        foreach (PhpFiles::in($projectPath, ['app', 'src', 'packages', 'Modules', 'modules']) as $relative => $absolute) {
            $code = (string) file_get_contents($absolute);
            if (preg_match('/function\s+(setPasswordAttribute|password)\s*\(/i', $code) && self::hashesAnything($code)) {
                $models[] = $relative;
            }
        }
        if ($models === []) {
            return new RuleOutcome();
        }
        $because = implode(', ', $models) . ' hashes every password it is given';
        $file = "{$projectPath}/" . self::FILE;
        $comment = "    // The user model hashes every password it is given: hashing it again at sign-in (new in Laravel 11) would lock the user out.\n";
        $note = "{$because}: with Laravel 11's rehash on login the first sign-in would have hashed the hash, and the user could not sign in again. 'rehash_on_login' => false in config/hashing.php keeps what happened before. To use it, let the model skip what is already hashed (Hash::isHashed()).";
        if (!is_file($file)) {
            // Laravel 11 fills in the other options itself.
            file_put_contents($file, "<?php\n\nreturn [\n{$comment}    'rehash_on_login' => false,\n];\n");

            return new RuleOutcome([self::FILE], [$note]);
        }
        $code = (string) file_get_contents($file);
        foreach (SourceEdits::parse($code) ?? [] as $statement) {
            if (!$statement instanceof Stmt\Return_ || !$statement->expr instanceof Expr\Array_) {
                continue;
            }
            foreach (SourceEdits::walk([$statement->expr]) as $node) {
                if ($node instanceof Expr\ArrayItem && $node->key instanceof \PhpParser\Node\Scalar\String_ && $node->key->value === 'rehash_on_login') {
                    return strtolower(SourceEdits::text($code, $node->value)) === 'false' ? new RuleOutcome()
                        : new RuleOutcome([], ["{$because}, and config/hashing.php sets 'rehash_on_login': unless it is false, the first sign-in on Laravel 11 hashes the hash and the user cannot sign in again."]);
                }
            }
            $start = $statement->expr->getStartFilePos();
            $edits = new SourceEdits();
            $edits->insert($start + (int) strpos(substr($code, $start), $code[$start] === '[' ? '[' : '(') + 1, "\n{$comment}    'rehash_on_login' => false,\n");
            file_put_contents($file, $edits->applyTo($code));

            return new RuleOutcome([self::FILE], [$note]);
        }

        return new RuleOutcome([], ["{$because}, and config/hashing.php is not a plain array: set 'rehash_on_login' to false there, or the first sign-in on Laravel 11 hashes the hash and the user cannot sign in again."]);
    }

    /** A password mutator (setPasswordAttribute(), or password(): Attribute) that hashes without looking at what it got. */
    private static function hashesAnything(string $code): bool
    {
        foreach (SourceEdits::walk(SourceEdits::parse($code) ?? []) as $node) {
            if (!$node instanceof Stmt\ClassMethod) {
                continue;
            }
            $name = strtolower($node->name->toString());
            $body = SourceEdits::text($code, $node);
            if (($name === 'setpasswordattribute' || ($name === 'password' && preg_match('/\bAttribute\b/', $body)))
                && preg_match('/\bbcrypt\s*\(|\bHash::make\s*\(|\bpassword_hash\s*\(|->make\s*\(\s*\$/', $body)
                && !preg_match('/needsRehash|isHashed|password_get_info|password_needs_rehash|Hash::info|\$2y|\$argon|strlen\s*\([^)]*\)\s*(?:[=!]==?|<)\s*60/', $body)) {
                return true;
            }
        }

        return false;
    }
}
