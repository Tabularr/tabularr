<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\PathStatusPresenter;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;

/** Reachability disclosures retain every checked and deferred path with their retry control. */
final class PathStatusPresenterMutationTest extends TestCase
{
    /** Reachability disclosures retain both path groups and retry attributes. */
    public function testBothDisclosuresRetainAllPathsAndEscapedReasons(): void
    {
        $html = PathStatusPresenter::libraryReachability(['/one<&>' => 'reason <one>', '/two' => ''], ['/three' => 'reason <three>', '/four' => '']);
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        self::assertSame(2.0, $xpath->evaluate('count(//details)'));
        self::assertSame(4.0, $xpath->evaluate('count(//li)'));
        self::assertSame('/one<&>', $xpath->evaluate('string((//details)[1]//li[1]/code)'));
        self::assertSame('/two', $xpath->evaluate('string((//details)[1]//li[2]/code)'));
        self::assertSame('/three', $xpath->evaluate('string((//details)[2]//li[1]/code)'));
        self::assertSame('/four', $xpath->evaluate('string((//details)[2]//li[2]/code)'));
        self::assertSame('reason <one>', $xpath->evaluate('string((//details)[1]//li[1]/span)'));
        self::assertSame(0.0, $xpath->evaluate('count(//one | //three)'));
        self::assertSame(0.0, $xpath->evaluate('count((//details)[1]//li[2]/span)'));
        self::assertSame('library-reachability-list library-reachability-list--unchecked', $xpath->evaluate('string((//details)[2]/ul/@class)'));
        self::assertSame('/settings/libraries/reachability', $xpath->evaluate('string(//button/@hx-post)'));
        self::assertSame('{"retry":"1"}', $xpath->evaluate('string(//button/@hx-vals)'));
        self::assertSame('closest .library-reachability', $xpath->evaluate('string(//button/@hx-target)'));
        self::assertSame('innerHTML', $xpath->evaluate('string(//button/@hx-swap)'));
        self::assertSame('this', $xpath->evaluate('string(//button/@hx-disabled-elt)'));
        self::assertSame('button', $xpath->evaluate('string(//button/@type)'));
        self::assertStringContainsString('2&nbsp;library paths cannot be opened right now.', $html);
        self::assertStringContainsString('2&nbsp;library paths were not checked.', $html);
        self::assertStringEndsWith('</button></div></div>', $html);
    }
}
