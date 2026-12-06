<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\AppDataRoot;
use App\Core\Logging\BootError;
use App\Web\Presenters\ViewEscape;
use DOMDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins text escaping bytes and JSON attribute failure behavior. */
final class ViewEscapeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var list<string> What BootError wrote to stderr during the test. */
    private array $stderrLines = [];

    protected function setUp(): void
    {
        parent::setUp();
        $root = $this->createTemporaryDirectory('view-escape');
        putenv(AppDataRoot::ENV_VAR . '=' . $root . '/data');
        AppDataRoot::resetForTests();
        BootError::setConfigPath($root . '/config.json');
        BootError::setStderrSink(function (string $text): void {
            $this->stderrLines[] = $text;
        });
    }

    protected function tearDown(): void
    {
        BootError::setConfigPath(null);
        BootError::setStderrSink(null);
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    #[DataProvider('textValues')]
    public function testEscapesScalarText(string|int|float|bool|null $value, string $expected): void
    {
        self::assertSame($expected, ViewEscape::escape($value));
    }

    /** @return iterable<string, array{string|int|float|bool|null, string}> */
    public static function textValues(): iterable
    {
        yield 'quotes and markup' => ['"\'&<>', '&quot;&#039;&amp;&lt;&gt;'];
        yield 'existing entity' => ['&amp;', '&amp;amp;'];
        yield 'null' => [null, ''];
        yield 'integer' => [1234, '1234'];
        yield 'negative integer' => [-42, '-42'];
        yield 'float' => [12.5, '12.5'];
        yield 'true' => [true, '1'];
        yield 'false' => [false, ''];
        yield 'unicode' => ['Amélie', 'Amélie'];
        yield 'invalid UTF-8' => ["before\xFFafter", "before\u{FFFD}after"];
    }

    public function testANameIsEscapedInsideAnIsolatingElement(): void
    {
        self::assertSame("<bdi>\u{202E}Films &lt;b&gt;</bdi>", ViewEscape::name("\u{202E}Films <b>"));
    }

    /** A name inside an option, where no element can go, is isolated by marks when it reads right to left. */
    public function testATextNameIsIsolatedByMarksWhenItReadsRightToLeft(): void
    {
        self::assertSame("\u{2068}סרטים בעברית 4K (2024).mkv\u{2069}", ViewEscape::textName('סרטים בעברית 4K (2024).mkv'));
        self::assertSame('Tom &amp; Jerry 2', ViewEscape::textName('Tom & Jerry 2'));
    }

    /**
     * A value that opens an isolate and never closes it would take the element's own close, so
     * an override before it would run on past the element and turn the rest of the line around.
     * The element closes it with a pop of its own in generated content, which the page draws and
     * nobody copies, and a stray pop in the value meets an isolate the element opens for it.
     */
    public function testAnIsolateTheNameLeavesOpenIsClosedOutsideItsText(): void
    {
        self::assertSame(
            "<bdi data-bidi-close=\"\u{2069}\">Mixed \u{202E}over and \u{2067}iso Folder</bdi>",
            ViewEscape::name("Mixed \u{202E}over and \u{2067}iso Folder"),
        );
        self::assertSame(
            "<bdi data-bidi-close=\"\u{2069}\u{2069}\">\u{2066}a\u{2068}b</bdi>",
            ViewEscape::name("\u{2066}a\u{2068}b"),
        );
        self::assertSame("<bdi data-bidi-open=\"\u{2068}\">a\u{2069}b</bdi>", ViewEscape::name("a\u{2069}b"));
        self::assertSame("<bdi>\u{2067}a\u{2069}b</bdi>", ViewEscape::name("\u{2067}a\u{2069}b"));
        self::assertSame(
            "/<bdi>x</bdi>/<bdi data-bidi-close=\"\u{2069}\">\u{202E}a\u{2067}b</bdi>/<bdi>c</bdi>",
            ViewEscape::shownPath("/x/\u{202E}a\u{2067}b/c"),
        );
    }

    public function testAPathIsolatesEachNameAndKeepsItsSeparators(): void
    {
        self::assertSame(
            "/<bdi>media</bdi>/<bdi>\u{202E}Kids &amp; Co</bdi>/<bdi data-bidi-close=\"\u{2069}\">\u{2067}a.mkv</bdi>",
            ViewEscape::shownPath("/media/\u{202E}Kids & Co/\u{2067}a.mkv"),
        );
        self::assertSame('<bdi>V:</bdi>\\<bdi>TV</bdi>\\\\<bdi>x</bdi>', ViewEscape::shownPath('V:\\TV\\\\x'));
        self::assertSame('', ViewEscape::shownPath(''));
    }

    public function testAPathIsShownAsItIsOnceItsMarkupIsTaken(): void
    {
        $path = "\\\\nas\\share/\u{202E}a\u{2067}b/<c>.srt";

        self::assertSame($path, html_entity_decode(strip_tags(ViewEscape::shownPath($path)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public function testJsonAttributeEscapesQuotesAndMarkup(): void
    {
        self::assertSame(
            '{&quot;title&quot;:&quot;\\&quot;&#039;&amp;&lt;&gt;/Amélie&quot;}',
            ViewEscape::jsonAttribute(['title' => '"\'&<>/Amélie']),
        );
    }

    public function testJsonAttributePreservesExplicitEncodingFlags(): void
    {
        self::assertSame(
            '{&quot;title&quot;:&quot;\\/Am\\u00e9lie&quot;}',
            ViewEscape::jsonAttribute(['title' => '/Amélie'], 0),
        );
        self::assertSame(
            '{&quot;title&quot;:&quot;\\u003C\\u003E\\u0026\\u0027\\u0022&quot;}',
            ViewEscape::jsonAttribute(['title' => '<>&\'"'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
        );
    }

    public function testInvalidUtf8BecomesTheReplacementCharacter(): void
    {
        self::assertSame("{&quot;title&quot;:&quot;a\u{FFFD}b&quot;}", ViewEscape::jsonAttribute(['title' => "a\xFFb"]));
        self::assertSame([], $this->stderrLines);
    }

    public function testJsonFailureLogsAnErrorAndProducesNullJson(): void
    {
        self::assertSame('null', ViewEscape::jsonAttribute(['value' => INF]));
        $recursive = [];
        $recursive['self'] = &$recursive;
        self::assertSame('null', ViewEscape::jsonAttribute($recursive));
        self::assertCount(2, $this->stderrLines);
        self::assertStringContainsString('A view attribute could not be encoded as JSON: Inf and NaN cannot be JSON encoded.', $this->stderrLines[0]);
        self::assertStringContainsString('[ERROR]', $this->stderrLines[0]);
    }

    public function testJsonAttributeEncodesEveryJsonValueShape(): void
    {
        self::assertSame('{}', ViewEscape::jsonAttribute((object) []));
        self::assertSame('[1,true,null]', ViewEscape::jsonAttribute([1, true, null]));
        self::assertSame('&quot;&lt;&amp;&quot;', ViewEscape::jsonAttribute('<&'));
        self::assertSame('12.5', ViewEscape::jsonAttribute(12.5));
        self::assertSame('null', ViewEscape::jsonAttribute(null));
    }

    public function testJsonElementEscapesMarkupAndPreservesEncodingBytes(): void
    {
        $values = [[], ['title' => "</script><script>\"'&/Amélie"], [1, true, null], (object) [], 'text'];
        foreach ($values as $value) {
            $expected = json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            self::assertSame($expected, ViewEscape::jsonElement($value));
            self::assertStringNotContainsString('</script>', ViewEscape::jsonElement($value));
        }
        self::assertSame([], $this->stderrLines);
    }

    public function testJsonElementFailureLogsAndReturnsNull(): void
    {
        $recursive = [];
        $recursive['self'] = &$recursive;
        self::assertSame('null', ViewEscape::jsonElement(INF));
        self::assertSame('null', ViewEscape::jsonElement($recursive));
        self::assertCount(2, $this->stderrLines);
        self::assertStringContainsString('A view element could not be encoded as JSON: Inf and NaN cannot be JSON encoded.', $this->stderrLines[0]);
        self::assertStringContainsString('[ERROR]', $this->stderrLines[0]);
    }

    public function testJsonElementSubstitutesInvalidUtf8(): void
    {
        self::assertSame("\"a\u{FFFD}b\"", ViewEscape::jsonElement("a\xFFb"));
        self::assertSame([], $this->stderrLines);
    }

    public function testJsonScriptEscapesQuotesClosingTagsAndAmpersands(): void
    {
        self::assertSame(
            '"\\u0022\\u0027\\u003C/script\\u003E\\u0026/Amélie"',
            ViewEscape::jsonScript('"\'</script>&/Amélie'),
        );
        self::assertSame([], $this->stderrLines);
    }

    public function testJsonScriptEscapesCommentOpenersAndLineSeparators(): void
    {
        self::assertSame(
            '"\\u003C!-- a\\u2028b\\u2029c --\\u003E"',
            ViewEscape::jsonScript("<!-- a\u{2028}b\u{2029}c -->"),
        );
        self::assertSame([], $this->stderrLines);
    }

    public function testJsonScriptPreservesOptionalFlagsAndRequiresHexFlags(): void
    {
        self::assertSame('"\\u003C\\/script\\u003E\\u0026Am\\u00e9lie"', ViewEscape::jsonScript('</script>&Amélie', 0));
        self::assertSame('{"0":true}', ViewEscape::jsonScript([true], JSON_FORCE_OBJECT));
    }

    public function testJsonScriptSubstitutesInvalidUtf8(): void
    {
        self::assertSame("\"a\u{FFFD}b\"", ViewEscape::jsonScript("a\xFFb"));
        self::assertSame([], $this->stderrLines);
    }

    public function testJsonScriptFailureLogsAndReturnsNull(): void
    {
        $recursive = [];
        $recursive['self'] = &$recursive;
        self::assertSame('null', ViewEscape::jsonScript(INF, JSON_THROW_ON_ERROR));
        self::assertSame('null', ViewEscape::jsonScript($recursive));
        self::assertCount(2, $this->stderrLines);
        self::assertStringContainsString('A view script value could not be encoded as JSON: Inf and NaN cannot be JSON encoded.', $this->stderrLines[0]);
        self::assertStringContainsString('Recursion detected.', $this->stderrLines[1]);
        self::assertStringContainsString('[ERROR]', $this->stderrLines[0]);
    }

    public function testDoubleQuotedJsonAttributePreservesParsedContent(): void
    {
        $value = ['title' => '"\'&<>/Amélie', 'entity' => '&quot;'];
        $encoded = ViewEscape::jsonAttribute($value);
        self::assertStringContainsString('&quot;', $encoded);
        self::assertStringNotContainsString('"', $encoded);
        self::assertStringNotContainsString("'", $encoded);
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8"><div data-value="' . $encoded . '"></div>');
        self::assertSame($value, json_decode($document->getElementsByTagName('div')->item(0)?->getAttribute('data-value') ?? '', true, flags: JSON_THROW_ON_ERROR));
        self::assertSame('null', ViewEscape::jsonAttribute(INF, JSON_THROW_ON_ERROR));
        self::assertCount(1, $this->stderrLines);
    }

    public function testJsonElementPreservesExplicitEncodingFlags(): void
    {
        self::assertSame('"\\u003C\\/script\\u003EAm\\u00e9lie"', ViewEscape::jsonElement('</script>Amélie', 0));
        self::assertSame('null', ViewEscape::jsonElement(INF, JSON_THROW_ON_ERROR));
        self::assertCount(1, $this->stderrLines);
    }

    /** A page sends a path back, and U+FFFD in it would name another file. */
    public function testAPathThatIsNotUtf8IsBlankAndAnyOtherIsEscaped(): void
    {
        self::assertSame('', ViewEscape::path("/media/Am\xE9lie"));
        self::assertSame('/media/Amélie &amp; &quot;x&quot;', ViewEscape::path('/media/Amélie & "x"'));
    }
}
