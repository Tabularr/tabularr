<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Config;
use App\Config\Model\MountMap;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MountMapResolver;
use App\Web\Presenters\FolderBreadcrumb;
use App\Web\Presenters\PathDisplay;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The folder breadcrumb keeps each path's root whole, so the parts inside a library can be
 * clicked and each names a folder that exists. A share path's root is its host and share, as a
 * drive path's root is its drive letter.
 */
final class FolderBreadcrumbTest extends TestCase
{
    /**
     * Each path draws its text as Settings shows it, a share stored as `//host/share` with
     * backslashes on Windows alone, and the parts inside the library are clickable with the path a
     * click opens, as the server stores it.
     *
     * @param list<string> $libraryPaths
     * @param array<string, string> $clickable Each clickable part's label and its data-path, in order.
     */
    #[DataProvider('paths')]
    public function testThePartsInsideALibraryAreClickableWithThePathTheyOpen(string $folder, array $libraryPaths, string $shown, array $clickable): void
    {
        $xpath = self::xpath(FolderBreadcrumb::html($folder, $libraryPaths, null));

        self::assertSame($shown, self::text($xpath));
        self::assertSame($clickable, self::clickable($xpath));
    }

    /** @return iterable<string, array{string, list<string>, string, array<string, string>}> */
    public static function paths(): iterable
    {
        yield 'a share path' => [
            '//host/share/Movies/Some Film',
            ['//host/share/Movies'],
            \App\Core\Utils\PathNormalizer::forDisplay('//host/share/Movies/Some Film'),
            ['Movies' => '//host/share/Movies', 'Some Film' => '//host/share/Movies/Some Film'],
        ];
        yield 'a share path spelled with backslashes' => [
            '\\\\host\\share\\Movies\\Some Film',
            ['\\\\host\\share\\Movies'],
            '\\\\host\\share\\Movies\\Some Film',
            ['Movies' => '//host/share/Movies', 'Some Film' => '//host/share/Movies/Some Film'],
        ];
        yield 'a library at the root of a share' => [
            '//host/share/Some Film',
            ['//host/share'],
            \App\Core\Utils\PathNormalizer::forDisplay('//host/share/Some Film'),
            [\App\Core\Utils\PathNormalizer::forDisplay('//host/share') => '//host/share', 'Some Film' => '//host/share/Some Film'],
        ];
        yield 'a drive path' => [
            'D:/Media/Movies/Some Film',
            ['D:/Media/Movies'],
            'D:\\Media\\Movies\\Some Film',
            ['Movies' => 'D:/Media/Movies', 'Some Film' => 'D:/Media/Movies/Some Film'],
        ];
        yield 'a Linux path' => [
            '/srv/share/Movies/Some Film',
            ['/srv/share/Movies'],
            '/srv/share/Movies/Some Film',
            ['Movies' => '/srv/share/Movies', 'Some Film' => '/srv/share/Movies/Some Film'],
        ];
    }

    /**
     * Show Paths As puts the client's drive letter in place of the share, and every part
     * still opens the server path.
     */
    public function testATranslatedSharePathShowsTheClientDriveAndOpensTheServerPath(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap(['z:' => '//host/share']));
        $config->expects(self::atLeastOnce())->method('settingString')->with('ui.path_display')->willReturn('client');
        $display = new PathDisplay($config, new MountMapResolver($config, self::createStub(LoggerInterface::class)));

        $xpath = self::xpath(FolderBreadcrumb::html('//host/share/Movies/Some Film', ['//host/share/Movies'], $display));

        self::assertSame('Z:\\Movies\\Some Film', self::text($xpath));
        self::assertSame(
            ['Z:' => '//host/share', 'Movies' => '//host/share/Movies', 'Some Film' => '//host/share/Movies/Some Film'],
            self::clickable($xpath),
        );
    }

    private static function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="utf-8"?><div>' . $html . '</div>', LIBXML_NOERROR);

        return new DOMXPath($document);
    }

    private static function text(DOMXPath $xpath): string
    {
        $nodes = $xpath->query('//div');
        self::assertNotFalse($nodes);
        $div = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $div);

        return $div->textContent;
    }

    /** @return array<string, string> */
    private static function clickable(DOMXPath $xpath): array
    {
        $parts = [];
        foreach ($xpath->query('//*[contains(@class, "path-crumb--clickable")]') ?: [] as $part) {
            self::assertInstanceOf(DOMElement::class, $part);
            $parts[$part->textContent] = $part->getAttribute('data-path');
        }

        return $parts;
    }
}
