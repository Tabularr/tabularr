<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\FolderNamingHint;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;

/**
 * The folder naming help says how Tabularr likes folders named and links each of Plex's naming
 * guides in a new tab, in one sentence with no example path.
 *
 * Mirrors: src/Web/Presenters/FolderNamingHint.php
 */
final class FolderNamingHintTest extends TestCase
{
    public function testItIsOneSentenceThatLinksEachGuide(): void
    {
        $html = FolderNamingHint::html();
        $document = new DOMDocument();
        self::assertTrue($document->loadHTML('<?xml encoding="UTF-8"><p>' . $html . '</p>', LIBXML_NOERROR));
        $xpath = new DOMXPath($document);

        self::assertSame(
            "Tabularr recognizes titles best when each movie or show has its own folder named with its year, as Plex's naming guides recommend for movies, TV shows, and music.",
            strip_tags($html),
        );
        self::assertSame(0.0, $xpath->evaluate('count(//code)'));

        $links = $xpath->query('//a');
        self::assertNotFalse($links);
        self::assertSame(3, $links->length);
        $names = [];
        foreach ($links as $link) {
            self::assertInstanceOf(\DOMElement::class, $link);
            self::assertSame(FolderNamingHint::GUIDES[$link->textContent], $link->getAttribute('href'));
            self::assertSame('_blank', $link->getAttribute('target'));
            self::assertSame('noopener noreferrer', $link->getAttribute('rel'));
            $names[] = $link->textContent;
        }
        self::assertSame(['movies', 'TV shows', 'music'], $names);
    }
}
