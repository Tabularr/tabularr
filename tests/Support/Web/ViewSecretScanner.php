<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Core\Utils\PathNormalizer;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Reads every value the server-rendered views print and says which of them are named after
 * a credential.
 *
 * {@see ViewEchoScanner} asks whether a printed value can carry markup. This asks a
 * different question about the same statements: whether the value should be leaving the
 * server at all. An escaped API key is still an API key in the page source, readable by
 * anything that runs on that page, and escaping is exactly why such a leak looks correct
 * on review.
 *
 * A value is judged by the name at the point it is read, which is the property after the
 * last `->`, the string key inside the last `[...]`, or the variable itself when it is
 * neither. `$token->label` is read as `label` and `$token->token` as `token`, so the
 * object a value came from never taints the value. A name matching
 * {@see self::SECRET_NAME} is a finding.
 *
 * Assignments inside a view carry the verdict forward. A view that builds an array holding
 * a key and prints the `json_encode()` of it under a harmless name has still printed the
 * key, so the name it assigned to is treated as a secret too, and the rule runs to a fixed
 * point so a chain of two assignments is followed as far as it goes.
 *
 * The one exemption is {@see self::ALLOWED}, which is a name and a reason. It is short,
 * every entry says why that name is not a credential, and a new entry lands in a diff
 * beside the code it excuses.
 */
final class ViewSecretScanner
{
    /**
     * Names that read as a stored credential.
     *
     * It matches on a fragment, so `apiKey`, `api_key`, `$token`, `publisherKey` and
     * `passwordHash` are all caught. A name is cheap to check and a leak is not, so the
     * pattern errs toward reporting and {@see self::ALLOWED} carries the answers.
     */
    private const string SECRET_NAME = '/(api_?key|token|secret|password|passphrase|jwt|credential)/i';

    /**
     * The names this scanner accepts, each with the reason it is not a stored credential.
     *
     * A name belongs here only when printing it cannot disclose one. "It is escaped" is
     * not a reason, and neither is "only an administrator sees this page", because the
     * threat this scanner exists for is a script running on that page as that
     * administrator.
     *
     * A key of the form `<view path>:<name>` applies to that view alone, which is the
     * narrower entry and the one to prefer when a name is only safe in one place.
     *
     * @var array<string, string>
     */
    public const array ALLOWED = [
        'csrfToken'     => 'The CSRF token is a per-session value the page exists to hand back, and it authorizes nothing on its own.',
        'csrf'          => 'The same token under the name the layout passes it by.',
        'pages/database-unavailable.php:formToken' => "The recovery page's forgery check, which stands in for the CSRF token while the database that holds sessions is closed. The page exists to hand it back, and it opens nothing a visitor to the page could not already press.",
        'pages/restore-offer.php:formToken' => "The restore offer's forgery check, the same one the recovery page uses, because the main database that holds sessions is closed while the page shows. The page exists to hand it back, and the restore it posts still needs this computer or the recovery code.",
        'tokenMask'     => 'The masked display form, built from ApiToken::displayPrefix() and bullets. It is what replaced the token on the page.',
        'tokenComboConfig'  => "The trigger wizard's dropdown. Its option values are token ids, and the reveal endpoint is the only way to a token.",
        'partials/settings/triggers/trigger-list.php:tokenId' => "A trigger's `token_id`, the row id of its API token, which the wizard preselects. The reveal endpoint is the only way to a token.",
        'partials/settings/triggers/trigger-list.php:tokenProblem' => 'A sentence saying why a trigger needs a token, naming the token by its label.',
        'tokenScopes'   => 'The Bulk rename filename-template catalog, which is a public list of `{Series Title}` style placeholders and their sample values. No part of it comes from a credential store.',
        'hasApiKey'     => 'A boolean saying whether a connection has a key, which is what replaced the key on the card.',
        'partials/settings/triggers/wizard-modal.php:hasPick' => 'A boolean saying whether any token may fire a trigger, which decides whether the create panel starts open.',
        'partials/settings/security/section-api-tokens.php:token' => 'The ApiToken model passed to the card-rendering closure in this same file, whose own echoes this scanner reads one by one. The model is the container, and nothing here prints it.',
    ];

    /**
     * Calls and casts whose result is a number, and so cannot be a credential.
     *
     * An expression that is entirely one of these is not read for names at all. It is the
     * same argument {@see ViewEchoScanner} makes about markup: a value that has been made
     * into an integer is no longer the thing it was.
     *
     * @var list<string>
     */
    private const array NUMERIC_CALLS = [
        'count',
        'strlen',
        'number_format',
        'intdiv',
        'round',
        'floor',
        'ceil',
        'abs',
    ];

    /**
     * Scan a directory of views.
     *
     * `$allowed` overrides {@see self::ALLOWED}, so a test can drop one entry and check
     * that the views then report something. That is the only way to tell an exemption that
     * is holding something back from one that reads like a decision and excuses nothing.
     *
     * @param array<string, string>|null $allowed
     * @return list<array{file: string, line: int, expression: string, name: string}>
     */
    public static function scan(string $viewsDir, ?array $allowed = null): array
    {
        $allowed  = $allowed ?? self::ALLOWED;
        $findings = [];

        $root = PathNormalizer::normalize($viewsDir) . '/';

        foreach (self::files($viewsDir) as $file) {
            $code = (string) file_get_contents($file->getPathname());
            $path = str_replace($root, '', PathNormalizer::normalize($file->getPathname()));

            $tainted = self::taintedNames($code, $allowed);

            foreach (self::echoes($code) as $echo) {
                if (self::isNumeric($echo['expression'])) {
                    continue;
                }
                foreach (self::readNames($echo['expression']) as $name) {
                    if (!self::isSecretName($name) && !isset($tainted[$name])) {
                        continue;
                    }
                    if (isset($allowed[$name]) || isset($allowed[$path . ':' . $name])) {
                        continue;
                    }
                    $findings[] = [
                        'file'       => $path,
                        'line'       => $echo['line'],
                        'expression' => trim($echo['expression']),
                        'name'       => $name,
                    ];
                }
            }
        }

        return $findings;
    }

    /**
     * Whether an expression is a number by construction.
     *
     * A cast or one of {@see self::NUMERIC_CALLS} wrapping the whole expression. The bounds
     * on the Security page are `(int) $passwordMin`, and a length is not a password however
     * the variable is named.
     */
    private static function isNumeric(string $expression): bool
    {
        $expression = trim($expression);
        if (preg_match('/^\(\s*(?:int|integer|float|double|bool|boolean)\s*\)/i', $expression) === 1) {
            return true;
        }

        return preg_match('/^(' . implode('|', self::NUMERIC_CALLS) . ')\s*\(/i', $expression) === 1;
    }

    /**
     * Whether a name reads as a credential.
     *
     * Public because the test that lists the exemptions checks that each one would
     * otherwise have been reported. An entry that the pattern never matches is dead weight
     * pretending to be a decision.
     */
    public static function isSecretName(string $name): bool
    {
        return preg_match(self::SECRET_NAME, $name) === 1;
    }

    /**
     * The local variables a view assigns a secret to, as `name => true`.
     *
     * It runs to a fixed point, because `$a = $conn['api_key']; $b = $a;` discloses the key
     * under `$b`. The loop is capped, since a view that needed more than a few rounds would
     * be doing something this scanner should not be quietly following anyway.
     *
     * @param array<string, string> $allowed
     * @return array<string, true>
     */
    private static function taintedNames(string $code, array $allowed): array
    {
        // `=(?![=>])` because `foreach ($attrs as $attr => $key)` is not an assignment, and
        // reading it as one taints the loop's key with whatever the body mentions.
        preg_match_all('/\$([A-Za-z_][A-Za-z0-9_]*)\s*=(?![=>])\s*([^;]+);/', $code, $matches, PREG_SET_ORDER);

        $tainted = [];
        for ($pass = 0; $pass < 5; $pass++) {
            $before = count($tainted);
            foreach ($matches as $match) {
                $target = $match[1];
                if (isset($tainted[$target]) || isset($allowed[$target])) {
                    continue;
                }
                foreach (self::readNames($match[2]) as $name) {
                    if (isset($allowed[$name])) {
                        continue;
                    }
                    if (self::isSecretName($name) || isset($tainted[$name])) {
                        $tainted[$target] = true;
                        break;
                    }
                }
            }
            if (count($tainted) === $before) {
                break;
            }
        }

        return $tainted;
    }

    /**
     * Every echo in a view, with the line it is on and the expression it prints.
     *
     * `<?=` and a `<?php echo` are the two spellings the views use. A `print` is not read,
     * because the repository has none and teaching the scanner a form nobody writes is how
     * it comes to disagree with the code.
     *
     * @return list<array{line: int, expression: string}>
     */
    private static function echoes(string $code): array
    {
        $found = [];

        foreach (['/<\?=(.*?)(?:\?>|$)/s', '/\becho\s+(.*?);/s'] as $pattern) {
            if (preg_match_all($pattern, $code, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) === false) {
                continue;
            }
            foreach ($matches as $match) {
                $found[] = [
                    'line'       => substr_count(substr($code, 0, (int) $match[0][1]), "\n") + 1,
                    'expression' => (string) $match[1][0],
                ];
            }
        }

        usort($found, static fn(array $a, array $b): int => $a['line'] <=> $b['line']);

        return $found;
    }

    /**
     * The names an expression reads a value by.
     *
     * A property after `->`, a quoted key inside `[...]`, and a variable that is followed
     * by none of `->`, `[` or `(`. That last exclusion is what keeps `$token->label` from
     * being read as `token`: the object is a container, and the name that matters is the
     * one on the value taken out of it.
     *
     * @return list<string>
     */
    private static function readNames(string $expression): array
    {
        $names = [];

        if (preg_match_all('/->\s*([A-Za-z_][A-Za-z0-9_]*)/', $expression, $matches) !== false) {
            foreach ($matches[1] as $name) {
                $names[] = $name;
            }
        }

        if (preg_match_all('/\[\s*[\'"]([^\'"]+)[\'"]\s*]/', $expression, $matches) !== false) {
            foreach ($matches[1] as $name) {
                $names[] = $name;
            }
        }

        // `\b` before the lookahead, or backtracking finds `$titleToken` inside
        // `$titleTokens[...]` and reports a container as the value taken out of it. The `(`
        // drops a closure being invoked, whose own echoes are read on their own lines.
        if (preg_match_all('/\$([A-Za-z_][A-Za-z0-9_]*)\b(?!\s*(?:->|\[|\())/', $expression, $matches) !== false) {
            foreach ($matches[1] as $name) {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    /** @return list<SplFileInfo> */
    private static function files(string $dir): array
    {
        $found = [];
        /** @var iterable<SplFileInfo> $it */
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $found[] = $file;
            }
        }

        usort($found, static fn(SplFileInfo $a, SplFileInfo $b): int => strcmp($a->getPathname(), $b->getPathname()));

        return $found;
    }
}
