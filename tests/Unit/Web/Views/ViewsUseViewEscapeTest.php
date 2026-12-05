<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use FilesystemIterator;
use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Cast\String_;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\ReadsFolders;

/** Restricts raw escaping across src to the helper and documented output boundaries. */
#[ReadsFolders('src/Web/Views')]
final class ViewsUseViewEscapeTest extends TestCase
{
    /** Each exception pins the full call, so changing its flags or adding another call fails. */
    private const array RAW_CALLS = [
        // The support exports look for a stored secret in each form a page or a log escaped it,
        // and the result is searched for, never printed.
        'Backup/SupportExport/StoredSecrets.php' => [
            'htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE)',
            'htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5)',
        ],
        // DateFormatter owns the eventHtml API and uses no delivery-layer dependency.
        'Core/Utils/DateFormatter.php' => [
            "htmlspecialchars(\$fallback, ENT_QUOTES, 'UTF-8')",
            "htmlspecialchars(\$title, ENT_QUOTES, 'UTF-8')",
            "htmlspecialchars(\$visible, ENT_QUOTES, 'UTF-8')",
        ],
        // Matroska chapter XML is written to a file and never to a page.
        'MediaProcessing/Joining/JoinedChapters.php' => ["htmlspecialchars(\$title, ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8')"],
        // MediaInfo XML attributes require XML entities rather than HTML entities.
        'Web/Controllers/FileMediaInfoController.php' => ["htmlspecialchars(\$value, ENT_XML1 | ENT_QUOTES, 'UTF-8')"],
        // ViewEscape is the delivery layer's HTML escaping boundary.
        'Web/Presenters/ViewEscape.php' => ["htmlspecialchars((string) \$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')", "htmlspecialchars(\$path, ENT_QUOTES, 'UTF-8')"],
        // Subtitle issue text replaces invalid UTF-8 rather than dropping the text.
        'Web/Views/partials/_track-issue.php' => ["htmlspecialchars(\$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')"],
        'Web/Views/partials/track-analysis.php' => ["htmlspecialchars(\$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')"],
        'Web/Views/partials/track-issues.php' => ["htmlspecialchars(\$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')"],
    ];

    /** @var array<string, array{reason: non-empty-string, calls: list<string>}> Call-pinned JSON exceptions require a reason. */
    private const array RAW_JSON_CALLS = [];

    /** Each exception maps a source path and line to the reason its wrapper is required. */
    private const array WRAPPERS = [];

    /** Requires JSON attribute encoding and the inherited CSRF header across live views. */
    public function testViewJsonAttributesUseTheHelperAndInheritedCsrfHeader(): void
    {
        foreach (self::jsonAttributeSpellings() as $name => [$source, $count]) {
            self::assertCount($count, self::unsafeJsonAttributes($source), $name);
        }

        $violations = [];
        $files = 0;
        $root = __DIR__ . '/../../../../src/Web/Views';
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $files++;
            foreach (self::unsafeJsonAttributes((string) file_get_contents($file->getPathname())) as $violation) {
                $violations[] = $file->getPathname() . ':' . $violation;
            }
        }

        self::assertGreaterThan(150, $files, 'The guard must inspect the live views.');
        self::assertSame([], $violations, 'Use ViewEscape::jsonAttribute() for interpolated JSON and inherit the CSRF header.');
    }

    /** @return iterable<string, array{string, int}> */
    private static function jsonAttributeSpellings(): iterable
    {
        yield 'interpolated object' => [<<<'HTML'
            <button hx-vals='{"package":"<?= ViewEscape::escape($row['package']) ?>"}'>
            HTML, 1];
        yield 'interpolated array' => [<<<'HTML'
            <div data-options='["<?= $value ?>"]'>
            HTML, 1];
        yield 'interpolated headers' => [<<<'HTML'
            <div hx-headers='{"header":"<?= $value ?>"}'>
            HTML, 1];
        yield 'multiline object' => [<<<'HTML'
            <div data-combo='{
                "value":"<?= $value ?>"
            }'>
            HTML, 1];
        yield 'CSRF with another key' => [<<<'HTML'
            <button hx-vals='{"_csrf":"<?= $csrfEsc ?>","failed":"1"}'>
            HTML, 2];
        yield 'constant CSRF' => [<<<'HTML'
            <button hx-vals='{"_csrf":"token"}'>
            HTML, 1];
        yield 'double-quoted CSRF' => [<<<'HTML'
            <button hx-vals="{&quot;_csrf&quot;:&quot;token&quot;}">
            HTML, 1];
        yield 'encoded CSRF' => [<<<'HTML'
            <button hx-vals="<?= ViewEscape::jsonAttribute(['_csrf' => $token]) ?>">
            HTML, 1];
        yield 'PHP-built CSRF' => [<<<'PHP'
            <?php $actionsHtml = '<button hx-vals=\'{"_csrf":"' . $csrfEsc . '"}\'>';
            PHP, 1];
        yield 'constant object' => [<<<'HTML'
            <button hx-vals='{"page":"1"}'>
            HTML, 0];
        yield 'constant array' => [<<<'HTML'
            <div data-options='["one","two"]'>
            HTML, 0];
        yield 'JSON helper' => [<<<'HTML'
            <button hx-vals="<?= ViewEscape::jsonAttribute(['package' => $package]) ?>">
            HTML, 0];
        yield 'hidden form token' => [<<<'HTML'
            <input type="hidden" name="_csrf" value="<?= ViewEscape::escape($csrfToken) ?>">
            HTML, 0];
        yield 'inherited header' => [<<<'HTML'
            <body hx-headers="<?= ViewEscape::jsonAttribute(['X-CSRF-Token' => $csrfToken]) ?>">
            HTML, 0];
    }

    /**
     * Reports interpolated single-quoted JSON and CSRF fields in hx-vals attributes.
     * @return list<string>
     */
    private static function unsafeJsonAttributes(string $source): array
    {
        // PHP string literals can escape the HTML attribute's delimiting apostrophes.
        $source = str_replace("\\'", "'", $source);
        $matched = preg_match_all(
            '~(?<![$\w])([\w:-]+)\s*=\s*([\'"])((?:(?><\?[\s\S]*?\?>)|(?!\2|<\?)[\s\S])*)\2~',
            $source,
            $attributes,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
        );
        self::assertNotFalse($matched);
        $violations = [];
        foreach ($attributes as $attribute) {
            $name = strtolower($attribute[1][0]);
            $quote = $attribute[2][0];
            $value = trim(html_entity_decode($attribute[3][0], ENT_QUOTES, 'UTF-8'));
            $line = substr_count(substr($source, 0, $attribute[0][1]), "\n") + 1;
            if ($quote === "'" && (str_starts_with($value, '{') || str_starts_with($value, '[')) && str_contains($value, '<?=')) {
                $violations[] = $line . ' interpolated single-quoted JSON';
            }
            if ($name === 'hx-vals' && preg_match('~[\'"]_csrf[\'"]\s*(?::|=>)~', $value) === 1) {
                $violations[] = $line . ' CSRF field in hx-vals';
            }
        }

        return $violations;
    }

    public function testViewsAndPresentersUseTheEscapeHelper(): void
    {
        $scan = self::sourceCalls(__DIR__ . '/../../../../src');
        self::assertGreaterThan(2000, count($scan['files']), 'The guard must inspect all live source layers.');
        self::assertGreaterThan(150, count(array_filter($scan['files'], static fn(string $path): bool => str_starts_with($path, 'Web/Views/'))));
        self::assertGreaterThan(60, count(array_filter($scan['files'], static fn(string $path): bool => str_starts_with($path, 'Web/Presenters/'))));
        self::assertSame(self::RAW_CALLS, $scan['raw'], 'Use ViewEscape::escape() or ViewEscape::jsonAttribute() in Web, or document the lower-layer boundary.');
        self::assertSame(self::allowedJsonCalls(self::RAW_JSON_CALLS), $scan['json'], 'Encode view JSON through the ViewEscape method for its output context.');
        self::assertSame(array_keys(self::WRAPPERS), $scan['wrappers'], 'Call ViewEscape::escape() directly instead of wrapping it in a method or closure.');
        self::assertSame([], array_filter(self::WRAPPERS, static fn(string $reason): bool => trim($reason) === ''), 'Every wrapper exception needs a reason.');
    }

    /**
     * Validates each exception's reason before comparing its pinned calls.
     * @param array<string, array{reason: string, calls: list<string>}> $exceptions
     * @return array<string, list<string>>
     */
    private static function allowedJsonCalls(array $exceptions): array
    {
        $calls = [];
        foreach ($exceptions as $path => $entry) {
            self::assertNotSame('', trim($entry['reason']));
            $calls[$path] = $entry['calls'];
        }

        return $calls;
    }

    public function testTheGuardInspectsControllersAndLowerLayers(): void
    {
        $scan = self::sourceCalls(__DIR__ . '/data/view-escape/src');
        $call = ["htmlspecialchars(\$value, ENT_QUOTES, 'UTF-8')"];
        self::assertSame([
            'Core/Offender.php' => $call,
            'MediaProcessing/Offender.php' => $call,
            'Web/Controllers/Offender.php' => $call,
        ], $scan['raw']);
    }

    public function testTheGuardInspectsWrappersAcrossWeb(): void
    {
        $scan = self::sourceCalls(__DIR__ . '/data/view-escape/src');

        self::assertSame([
            'Web/Controllers/EscapeClosure.php:7',
            'Web/Presenters/EscapeWrapper.php:10',
            'Web/Views/TrimmingClosure.php:7',
        ], $scan['wrappers']);
    }

    /** @return array{files: list<string>, raw: array<string, list<string>>, wrappers: list<string>, json: array<string, list<string>>} */
    private static function sourceCalls(string $root): array
    {
        $raw = [];
        $files = [];
        $wrappers = [];
        $json = [];
        /** @var iterable<SplFileInfo> $iterator */
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            $files[] = $relative;
            $source = (string) file_get_contents($file->getPathname());
            if (str_starts_with($relative, 'Web/')) {
                foreach (self::escapeWrappers($source, str_starts_with($relative, 'Web/Views/')) as $line) {
                    $wrappers[] = $relative . ':' . $line;
                }
            }
            if (str_starts_with($relative, 'Web/Views/')) {
                $jsonCalls = self::rawCalls($source, 'json_encode');
                if ($jsonCalls !== []) {
                    $json[$relative] = $jsonCalls;
                }
            }
            $calls = self::rawCalls($source);
            if ($calls !== []) {
                $raw[$relative] = $calls;
            }
        }
        ksort($raw);
        ksort($json);
        sort($wrappers);

        return ['files' => $files, 'raw' => $raw, 'wrappers' => $wrappers, 'json' => $json];
    }

    #[DataProvider('spellings')]
    public function testTheGuardReportsRawCalls(string $source, bool $raw): void
    {
        self::assertSame($raw, self::rawCalls($source) !== []);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function spellings(): iterable
    {
        yield 'bare call' => ['<?= htmlspecialchars($value, ENT_QUOTES, "UTF-8") ?>', true];
        yield 'qualified call' => ['<?= \\htmlspecialchars($value) ?>', true];
        yield 'mixed case' => ['<?= HTMLSPECIALCHARS($value) ?>', true];
        yield 'function alias' => ['<?php use function htmlspecialchars as esc; echo esc($value);', true];
        yield 'assignment' => ['<?php $escaped = htmlspecialchars($value);', true];
        yield 'text helper' => ['<?= ViewEscape::escape($value) ?>', false];
        yield 'JSON helper' => ['<?= ViewEscape::jsonAttribute($value) ?>', false];
        yield 'comment' => ['<?php /* htmlspecialchars($value) */', false];
        yield 'literal' => ['<?php $label = "htmlspecialchars($value)";', false];
        yield 'method' => ['<?= $object->htmlspecialchars($value) ?>', false];
    }

    public function testTheGuardReportsJsonOnlyInsideViews(): void
    {
        $scan = self::sourceCalls(__DIR__ . '/data/view-escape/src');
        self::assertSame([
            'Web/Views/JsonOffender.php' => ['json_encode($value)'],
        ], $scan['json']);
    }

    #[DataProvider('jsonSpellings')]
    public function testTheGuardReportsRawJsonCalls(string $source, bool $raw): void
    {
        self::assertSame($raw, self::rawCalls($source, 'json_encode') !== []);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function jsonSpellings(): iterable
    {
        yield 'bare JSON call' => ['<?= json_encode($value) ?>', true];
        yield 'qualified JSON call' => ['<?= \json_encode($value) ?>', true];
        yield 'mixed case JSON call' => ['<?= JSON_ENCODE($value) ?>', true];
        yield 'JSON function alias' => ['<?php use function json_encode as encode; echo encode($value);', true];
        yield 'JSON assignment' => ['<?php $json = json_encode($value);', true];
        yield 'hex flags' => ['<?= json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>', true];
        yield 'JSON attribute helper' => ['<?= ViewEscape::jsonAttribute($value) ?>', false];
        yield 'JSON element helper' => ['<?= ViewEscape::jsonElement($value) ?>', false];
        yield 'JSON script helper' => ['<?= ViewEscape::jsonScript($value) ?>', false];
        yield 'JSON comment' => ['<?php /* json_encode($value) */', false];
        yield 'JSON literal' => ['<?php $label = "json_encode($value)";', false];
        yield 'JSON method' => ['<?= $object->json_encode($value) ?>', false];
    }

    #[DataProvider('wrapperSpellings')]
    public function testTheGuardReportsEscapeWrappers(string $source, bool $inView, bool $elsewhere): void
    {
        $source = "<?php\nuse App\\Web\\Presenters\\ViewEscape;\n" . $source;
        self::assertSame($inView ? [3] : [], self::escapeWrappers($source, true), 'In a view');
        self::assertSame($elsewhere ? [3] : [], self::escapeWrappers($source, false), 'Elsewhere in Web');
    }

    /** @return iterable<string, array{string, bool, bool}> The source, then whether a view and the rest of Web report it. */
    public static function wrapperSpellings(): iterable
    {
        yield 'static arrow' => ['$esc = static fn(string $s): string => ViewEscape::escape($s);', true, true];
        yield 'arrow' => ['$esc = fn($value) => ViewEscape::escape($value);', true, true];
        yield 'mixed conversion' => ['$esc = fn(mixed $v) => ViewEscape::escape(\App\Core\Utils\Cast::toString($v));', true, true];
        yield 'scalar cast' => ['$esc = fn(string|int|null $v) => ViewEscape::escape((string) $v);', true, true];
        yield 'closure return' => ['$escape = static function ($v) { return ViewEscape::escape($v); };', true, true];
        yield 'closure statement' => ['$escape = function ($v) { ViewEscape::escape($v); };', true, true];
        yield 'qualified class' => ['$esc = fn($v) => \App\Web\Presenters\ViewEscape::escape($v);', true, true];
        yield 'class alias' => ['use App\Web\Presenters\ViewEscape as Html; $esc = fn($v) => Html::escape($v);', true, true];
        yield 'method case' => ['$esc = fn($v) => ViewEscape::ESCAPE($v);', true, true];
        yield 'transformed argument' => ['$label = fn($v) => ViewEscape::escape(strtoupper($v));', true, false];
        yield 'nested wrapper' => ['$build = function () { $esc = fn($v) => ViewEscape::escape($v); return $esc; };', true, true];
        yield 'presenter method' => ['class Presenter { private static function esc(string $v): string { return ViewEscape::escape($v); } }', true, true];
        yield 'instance method' => ['class Presenter { private function escape(string $v): string { return ViewEscape::escape($v); } }', true, true];
        yield 'method conversion' => ['class Presenter { private static function esc(mixed $v): string { return ViewEscape::escape(\App\Core\Utils\Cast::toString($v)); } }', true, true];
        yield 'conversion alias' => ['use App\Core\Utils\Cast as Text; $esc = fn($v) => ViewEscape::escape(Text::toString($v));', true, true];
        yield 'trimmed argument' => ['$esc = fn($v) => ViewEscape::escape(trim($v));', true, false];
        yield 'trimmed method' => ['class Presenter { private static function esc(string $v): string { return ViewEscape::escape(trim($v)); } }', true, false];
        yield 'null rule' => ['$esc = fn($v) => ViewEscape::escape($v ?? "missing");', true, false];
        yield 'extra flag' => ['$esc = fn($v) => ViewEscape::escape($v, ENT_SUBSTITUTE);', true, false];
        yield 'different conversion' => ['$esc = fn($v) => ViewEscape::escape(\Other\Cast::toString($v));', true, false];
        yield 'constant argument' => ['$esc = fn($v) => ViewEscape::escape("fixed");', true, false];
        yield 'direct call' => ['echo ViewEscape::escape($value);', false, false];
        yield 'JSON helper' => ['$json = fn($v) => ViewEscape::jsonAttribute($v);', false, false];
        yield 'different class' => ['$esc = fn($v) => OtherEscape::escape($v);', false, false];
        yield 'dynamic class' => ['$esc = fn($v) => $class::escape($v);', false, false];
        yield 'method call' => ['$esc = fn($v) => $object->escape($v);', false, false];
        yield 'additional work' => ['$label = function ($v) { $v = strtoupper($v); return ViewEscape::escape($v); };', false, false];
        yield 'composed markup' => ['$label = fn($v) => "<b>" . ViewEscape::escape($v) . "</b>";', false, false];
        yield 'first class callable' => ['$callback = fn() => ViewEscape::escape(...);', false, false];
        yield 'comment' => ['/* $esc = fn($v) => ViewEscape::escape($v); */', false, false];
        yield 'literal' => ["\$text = '\$esc = fn(\$v) => ViewEscape::escape(\$v);';", false, false];
    }

    /** @return list<int> The start line of each function whose body only calls the escape helper. */
    private static function escapeWrappers(string $source, bool $view = false): array
    {
        $nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse($source) ?? [];
        $nodes = (new NodeTraverser(new NameResolver(null, ['replaceNodes' => false])))->traverse($nodes);
        $functions = (new NodeFinder())->find($nodes, static fn(Node $node): bool => $node instanceof ArrowFunction || $node instanceof Closure || $node instanceof ClassMethod);
        $lines = [];
        foreach ($functions as $function) {
            if ($function instanceof ArrowFunction) {
                $body = $function->expr;
            } elseif (($function instanceof Closure || $function instanceof ClassMethod) && $function->stmts !== null && count($function->stmts) === 1) {
                $statement = $function->stmts[0];
                $body = $statement instanceof Return_ || $statement instanceof Expression ? $statement->expr : null;
            } else {
                continue;
            }
            if (!$body instanceof StaticCall || !$body->class instanceof Name || !$body->name instanceof Identifier || $body->isFirstClassCallable()) {
                continue;
            }
            $class = $body->class->getAttribute('resolvedName', $body->class);
            if ($class instanceof Name && strcasecmp($class->toString(), 'App\\Web\\Presenters\\ViewEscape') === 0
                && strcasecmp($body->name->toString(), 'escape') === 0) {
                $parameters = $function->params;
                $arguments = $body->getArgs();
                // A view closure is reported whatever its argument, because a view calls the
                // helper directly. Elsewhere only a pure forward is reported, and a wrapper that
                // adds a trim, a flag or a null rule stays beside its docblock.
                if ($view || count($parameters) === 1 && $parameters[0]->var instanceof Variable && is_string($parameters[0]->var->name)
                    && count($arguments) === 1 && !$arguments[0]->unpack
                    && self::forwardsValue($arguments[0]->value, $parameters[0]->var->name)) {
                    $lines[] = $function->getStartLine();
                }
            }
        }

        return $lines;
    }

    /** Accepts a parameter with only the string conversions shared by the escape helper. */
    private static function forwardsValue(Node $value, string $parameter): bool
    {
        if ($value instanceof String_) {
            $value = $value->expr;
        } elseif ($value instanceof StaticCall && $value->class instanceof Name && $value->name instanceof Identifier
            && !$value->isFirstClassCallable()) {
            $class = $value->class->getAttribute('resolvedName', $value->class);
            $arguments = $value->getArgs();
            if (!$class instanceof Name || strcasecmp($class->toString(), 'App\\Core\\Utils\\Cast') !== 0
                || strcasecmp($value->name->toString(), 'toString') !== 0 || count($arguments) !== 1 || $arguments[0]->unpack) {
                return false;
            }
            $value = $arguments[0]->value;
        }

        return $value instanceof Variable && $value->name === $parameter;
    }

    /** @return list<string> */
    private static function rawCalls(string $source, string $function = 'htmlspecialchars'): array
    {
        $nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse($source) ?? [];
        $nodes = (new NodeTraverser(new NameResolver(null, ['replaceNodes' => false])))->traverse($nodes);
        $calls = (new NodeFinder())->findInstanceOf($nodes, FuncCall::class);
        $printer = new Standard();
        $raw = [];
        foreach ($calls as $call) {
            $name = $call->name->getAttribute('resolvedName', $call->name);
            if ($name instanceof Name && strtolower($name->toString()) === $function) {
                $call->name = new Name($function);
                $raw[] = $printer->prettyPrintExpr($call);
            }
        }

        return $raw;
    }
}
