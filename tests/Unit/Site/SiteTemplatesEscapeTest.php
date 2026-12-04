<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;

/**
 * Fails on a template that prints a value without escaping it, or holds a form that posts.
 *
 * Every `<?=` prints through `Html::e()`, or prints a property, a method or a class's static
 * method whose name ends in `Html`, which says the value is markup the site built and the method
 * escapes what it is given.
 * A local variable never qualifies, because a template could give any value such a name.
 * `echo` and `print` are not used in a template.
 */
final class SiteTemplatesEscapeTest extends TestCase
{
    /** The templates of tabularr.com, presets.tabularr.com, and feedback.tabularr.com. */
    private const array TEMPLATES = [__DIR__ . '/../../../site/templates', __DIR__ . '/../../../presets/templates', __DIR__ . '/../../../feedback/templates'];

    /** The forms that post, which feedback.tabularr.com and presets.tabularr.com receive. */
    private const array POSTS = [
        'presets/templates/account-delete.php: holds a form that posts',
        'presets/templates/account.php: holds a form that posts',
        'presets/templates/collection-new.php: holds a form that posts',
        'presets/templates/preset.php: holds a form that posts',
        'presets/templates/report.php: holds a form that posts',
        'presets/templates/review-ask.php: holds a form that posts',
        'presets/templates/review-collections.php: holds a form that posts',
        'presets/templates/review-person.php: holds a form that posts',
        'presets/templates/review-release.php: holds a form that posts',
        'presets/templates/review-reports.php: holds a form that posts',
        'presets/templates/review-version.php: holds a form that posts',
        'presets/templates/sign-in.php: holds a form that posts',
        'presets/templates/submit.php: holds a form that posts',
        'presets/templates/your-preset-delete.php: holds a form that posts',
        'presets/templates/your-preset.php: holds a form that posts',
        'feedback/templates/form.php: holds a form that posts',
        'feedback/templates/inbox-bar.php: holds a form that posts',
        'feedback/templates/inbox-sign-in.php: holds a form that posts',
    ];

    /** An escaped echo, or a variable, property, call or static call whose name ends in `Html`. */
    private const string ALLOWED = '/^(?:Html::e\(.*\)|\$[A-Za-z_]\w*(?:->\w+)*->\w*Html(?:\(.*\))?|[A-Z]\w*::\w*Html\(.*\))$/s';

    public function testEveryTemplateEscapesWhatItPrints(): void
    {
        $files = [];
        foreach (self::TEMPLATES as $folder) {
            $found = glob($folder . '/*.php') ?: [];
            self::assertNotEmpty($found, "{$folder} holds no template, so this gate does not check it.");
            $files = [...$files, ...$found];
        }
        self::assertGreaterThanOrEqual(15, count($files), 'Too few templates found, so this gate is checking nothing.');

        $offenders = [];
        foreach ($files as $file) {
            foreach ($this->unescaped((string) file_get_contents($file)) as $problem) {
                $offenders[] = substr(str_replace('\\', '/', $file), strlen(dirname(__DIR__, 3)) + 1) . ': ' . (string) preg_replace('/^line \d+ (?=holds)/', '', $problem);
            }
        }
        $offenders = array_map(static fn(string $line): string => (string) preg_replace('~^.*/(?=(?:site|presets|feedback)/templates/)~', '', $line), $offenders);

        self::assertSame(self::POSTS, array_values(array_unique($offenders)), implode("\n", $offenders));
    }

    public function testTheScanFindsEachUnescapedForm(): void
    {
        $source = '<p><?= Html::e($a) ?><?= $view->bodyHtml ?><?= $title ?><?php echo $x; ?></p>'
            . '<?= Html::e($a) . $b ?><form method="post" action="/x"></form>'
            . '<?= $view->shots->frameHtml(\'hero\', $alt) ?><?= $view->frameHtml($a) . $b ?><?= $bodyHtml ?>'
            . '<?= Logo::lockupHtml(26) ?><?= Logo::lockup(26) ?><?= Logo::lockupHtml(26) . $b ?>';

        self::assertSame([
            'line 1 prints $title unescaped',
            'line 1 uses echo',
            'line 1 prints Html::e($a) . $b unescaped',
            'line 1 holds a form that posts',
            'line 1 prints $view->frameHtml($a) . $b unescaped',
            'line 1 prints $bodyHtml unescaped',
            'line 1 prints Logo::lockup(26) unescaped',
            'line 1 prints Logo::lockupHtml(26) . $b unescaped',
        ], $this->unescaped($source));
    }

    /**
     * @return list<string>
     */
    private function unescaped(string $source): array
    {
        $problems = [];
        $tokens   = \PhpToken::tokenize($source);
        foreach ($tokens as $i => $token) {
            if ($token->is([T_ECHO, T_PRINT])) {
                $problems[] = sprintf('line %d uses %s', $token->line, strtolower($token->text));
            }
            if ($token->is(T_INLINE_HTML) && preg_match('/<form\b[^>]*\bmethod\s*=\s*["\']?post/i', $token->text) === 1) {
                $problems[] = sprintf('line %d holds a form that posts', $token->line);
            }
            if (!$token->is(T_OPEN_TAG_WITH_ECHO)) {
                continue;
            }

            $expression = '';
            for ($j = $i + 1; isset($tokens[$j]) && !$tokens[$j]->is(T_CLOSE_TAG) && $tokens[$j]->text !== ';'; $j++) {
                $expression .= $tokens[$j]->text;
            }
            $expression = trim($expression);
            if (preg_match(self::ALLOWED, $expression) !== 1 || $this->joinsOutsideTheCall($expression)) {
                $problems[] = sprintf('line %d prints %s unescaped', $token->line, $expression);
            }
        }

        return $problems;
    }

    /**
     * True when a call goes on after its own closing parenthesis.
     */
    private function joinsOutsideTheCall(string $expression): bool
    {
        $open = strpos($expression, '(');
        if ($open === false) {
            return false;
        }

        $depth = 0;
        $length = strlen($expression);
        for ($k = $open; $k < $length; $k++) {
            $depth += match ($expression[$k]) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
            if ($depth === 0) {
                return $k !== $length - 1;
            }
        }

        return true;
    }
}
