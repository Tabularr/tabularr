<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use App\MediaTable\Presets\ImportedPreset;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PresetSite\Accounts\SignIn;
use PresetSite\Catalog\Facts;
use PresetSite\Drawer\SiteRules;
use PresetSite\Http\WebRequest;
use PresetSite\Mail\Mail;
use PresetSite\Releases\ReleaseResult;
use PresetSite\Reviews\Decided;
use PresetSite\Reviews\FileWords;
use PresetSite\Reviews\LineDiff;
use PresetSite\Reviews\Reason;
use PresetSite\Reviews\Revealed;
use PresetSite\Reviews\ReviewRefusal;
use PresetSite\Submissions\About;
use PresetSite\Submissions\License;
use PresetSite\Submissions\Submission;
use PresetSite\View\Pager;
use Site\Http\Request;

/**
 * Holds what the reviewer of the preset website reads: what changed, every word, and the mail.
 */
final class PresetReviewTest extends TestCase
{
    /** @return iterable<string, array{string, string, list<string>}> */
    public static function changes(): iterable
    {
        yield 'nothing' => ["a\nb\n", "a\nb\n", []];
        yield 'one line' => ["a\nb\nc\nd\ne\nf\ng", "a\nb\nc\nX\ne\nf\ng", ['…', '  b', '  c', '- d', '+ X', '  e', '  f', '…']];
        yield 'a line more' => ["a\nb", "a\nX\nb", ['  a', '+ X', '  b']];
        yield 'a line less' => ["a\nX\nb", "a\nb", ['  a', '- X', '  b']];
        yield 'the end' => ['a', "a\nX", ['  a', '+ X']];
        yield 'all of it' => ['a', 'b', ['- a', '+ b']];
        yield 'two far apart' => ["A\n1\n2\n3\n4\n5\n6\nB", "X\n1\n2\n3\n4\n5\n6\nY", ['- A', '+ X', '  1', '  2', '…', '  5', '  6', '- B', '+ Y']];
        yield 'a line that comes again' => ["a\nb\na\nb", "b\na\nb\nb", ['- a', '  b', '  a', '+ b', '  b']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('changes')]
    public function testTheLinesThatChangedAreShownWithThoseBeside(string $before, string $after, array $expected): void
    {
        self::assertSame($expected, array_map(static fn(array $line): string => $line['mark'] === '…' ? '…' : $line['mark'] . ' ' . $line['text'], LineDiff::of($before, $after)));
    }

    public function testEveryLineOfBothIsThereWhenTheyAreLong(): void
    {
        $lines = LineDiff::of(implode("\n", range(1, 2_000)), implode("\n", range(5_000, 7_000)));
        self::assertSame(['-' => 2_000, '+' => 2_001], array_count_values(array_column($lines, 'mark')));
        $start = hrtime(true);
        $lines = LineDiff::of(implode("\n", array_map(static fn(int $i): string => 'a' . ($i % 7), range(1, 1_500))), implode("\n", array_map(static fn(int $i): string => 'a' . ($i % 5), range(1, 1_500))));
        self::assertGreaterThan(0, count($lines));
        self::assertLessThan(20, (hrtime(true) - $start) / 1_000_000_000, 'A file of 64 KB takes too long to compare.');
    }

    /** @return iterable<string, array{string, string}> */
    public static function texts(): iterable
    {
        yield 'plain text' => ['Quiet & <b>', 'Quiet &amp; &lt;b&gt;'];
        yield 'lines' => ["a\nb", "a\nb"];
        yield 'accents' => ['Café', 'Café'];
        yield 'a character that shows nothing' => ["a\u{200B}b", 'a<span class="ps-code">U+200B</span>b'];
        yield 'a reversing character' => ["\u{202E}", '<span class="ps-code">U+202E</span>'];
        yield 'a wide space' => ["\u{3000}", '<span class="ps-code">U+3000</span>'];
        yield 'a letter that looks alike' => ["\u{0435}", "\u{0435}<span class=\"ps-code ps-code--letter\">U+0435</span>"];
        yield 'a full width letter' => ["\u{FF41}", "\u{FF41}<span class=\"ps-code ps-code--letter\">U+FF41</span>"];
        yield 'text that is not UTF-8' => ["a\xFFb", 'a?b'];
    }

    #[DataProvider('texts')]
    public function testHiddenPartsOfATextAreNumbers(string $text, string $html): void
    {
        self::assertSame($html, Revealed::toHtml($text));
    }

    public function testEveryTextOfAFileIsListedByItsPlace(): void
    {
        $json = (string) json_encode(['name' => 'x', 'config' => ['styles' => [['id' => 'made-up', 'values' => ['remux', '7', 'remux'], 'decoration' => ['icon' => 'fa-gem', 'fillColor' => '']], ['something' => ['new' => ['here']]]]]]);
        self::assertSame(['icon' => ['fa-gem'], 'new' => ['here'], 'values' => ['remux', '7']], FileWords::of($json));
        $many = FileWords::of((string) json_encode(['config' => ['values' => range('a', 'z'), 'labels' => array_map(static fn(int $i): string => "label {$i}", range(1, 200))]]));
        self::assertCount(121, $many['labels']);
        self::assertSame('and 80 more', $many['labels'][120]);
        self::assertSame([], FileWords::of('{'));
        self::assertSame(['config' => ['a']], FileWords::of('{"config":["a"]}'));
    }

    public function testATextAtAPlaceNobodyNamedIsChecked(): void
    {
        $rules = new SiteRules([]);
        self::assertSame(['The part “www.evil.example” has an address in it.'], $rules->problems(new ImportedPreset('filter', 'A', ['rules' => [['source' => 'a', 'something' => ['new' => 'www.evil.example']]]], [], null)));
        self::assertSame([], $rules->problems(new ImportedPreset('filter', 'A', ['rules' => [['source' => 'a', 'something' => ['new' => 'fine', 'count' => 7]]]], [], null)));
    }

    /** @return iterable<string, array{int, int, int, int, string, string}> */
    public static function mails(): iterable
    {
        yield 'one' => [1, 0, 0, 1, '1 preset waits for approval', 'It is new.'];
        yield 'some new' => [3, 0, 0, 1, '3 presets wait for approval', '1 of them is new.'];
        yield 'all new' => [3, 0, 0, 3, '3 presets wait for approval', 'All are new.'];
        yield 'none new' => [1, 0, 0, 0, '1 preset waits for approval', 'None is new.'];
        yield 'one reported' => [0, 0, 1, 1, '1 preset is reported', 'It is new.'];
        yield 'both' => [2, 0, 3, 4, '2 presets wait for approval and 3 presets are reported', '4 of them are new.'];
        yield 'one collection' => [0, 1, 0, 1, '1 collection waits for approval', 'It is new.'];
        yield 'all three' => [1, 2, 1, 4, '1 preset and 2 collections wait for approval and 1 preset is reported', 'All are new.'];
    }

    #[DataProvider('mails')]
    public function testTheMailSaysHowManyWait(int $waiting, int $collections, int $reported, int $new, string $subject, string $sentence): void
    {
        $mail = Mail::waiting($waiting, $collections, $reported, $new, '2026-12-01 19:00:00', 'https://presets.tabularr.com');
        self::assertSame($subject, $mail->subject);
        $text = (string) base64_decode($mail->body(), true);
        self::assertStringContainsString($sentence, $text);
        self::assertSame([$waiting > 0, $reported > 0], [str_contains($text, "/review\r\n"), str_contains($text, "/review/reports\r\n")]);
        self::assertSame('presets@tabularr.com', Mail::TO);
        foreach (explode("\r\n", $mail->body()) as $line) {
            self::assertLessThanOrEqual(76, strlen($line));
        }
    }

    public function testASignInLeadsToAPageOfTheReviewAndNowhereElse(): void
    {
        foreach (['/review', '/review/log', '/review/1a2b3c4d/12', '/review/1a2b3c4d/remove', '/review/people/123456789012345/block'] as $path) {
            self::assertSame($path, SignIn::leadsTo($path));
            self::assertLessThanOrEqual(40, strlen($path));
        }
        foreach (['/review/', '/review//evil.example', '/review/../x', "/review\n", '/reviews', '/review/a/b/c/d', '/review/aaaaaaaaaaaaaaa/aaaaaaaaaaaaaaa/aaaaaaaaaaa'] as $path) {
            self::assertSame('/account', SignIn::leadsTo($path), $path);
        }
    }

    public function testWhatTheDrawingProcessSaidIsReadByItsForm(): void
    {
        $facts = Facts::fromArray(['matches' => -1, 'marks' => '7', 'rules' => [['field' => 'a', 'values' => ['x']], 'x'], 'columns' => 'x', 'empty' => ['a', 7], 'fields' => ['b' => 'c']]);
        self::assertSame([0, 0, [['field' => 'a', 'operator' => '', 'values' => '', 'join' => '']], [], ['a'], ['c']], [$facts->matches, $facts->marks, $facts->rules, $facts->columns, $facts->empty, $facts->fields]);
        self::assertNull(Facts::fromJson('[')->matches);
    }

    public function testAReviewerChangesWhatIsSaidAndNotTheLicense(): void
    {
        $version = Submission::fromRow(['id' => '00000000', 'number' => 2, 'kind' => 'filter', 'public_number' => 1, 'state' => 'waiting', 'license' => 'CC0-1.0', 'name' => 'A', 'category' => 'Video', 'description' => 'b', 'words' => '']);
        $about   = About::ofReviewer(new WebRequest(new Request('POST', '/'), ['name' => 'B', 'category' => 'Video', 'description' => 'c', 'license' => 'CC-BY-4.0']), $version);
        self::assertSame(License::Zero, $about->license);
        self::assertSame(['name', 'description'], $about->differs($version));
        self::assertSame([], About::of($version)->differs($version));
        self::assertTrue($version->hasPublic);
        self::assertFalse($version->isPublic);
    }

    public function testALongListHasPages(): void
    {
        self::assertSame([], (new Pager('/review', 1, 50, 50))->links());
        self::assertSame([['url' => '/review', 'label' => '1', 'current' => false], ['url' => '/review?page=2', 'label' => '2', 'current' => true]], (new Pager('/review', 2, 51, 50))->links());
    }

    public function testEveryDecisionAndReasonHasWords(): void
    {
        foreach ([...Reason::cases(), ...ReviewRefusal::cases()] as $case) {
            self::assertMatchesRegularExpression('/^[A-Z].+\.$/', $case->sentence());
        }
        foreach ([...Decided::cases(), ...ReleaseResult::cases()] as $case) {
            self::assertMatchesRegularExpression('/^[A-Z].+[a-z]$/', $case->label());
        }
        self::assertNotContains(Reason::Blocked, Reason::choices());
    }
}
