<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Help;

use App\Web\Help\HelpIndex;
use App\Web\Help\HelpPages;
use App\Web\Help\HelpSearch;
use App\Web\Help\HelpSearchHit;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The search of the help: which pages hold the words, in which order, and the line it shows.
 */
final class HelpSearchTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAPageWhoseTitleHoldsTheWordsComesBeforeItsHeaderAndItsText(): void
    {
        $hits = $this->search([
            'guides/g/text'   => 'The scan reads a folder.',
            'guides/g/header' => '',
            'guides/g/title'  => '',
        ])->hits($this->index(), 'SCAN');

        self::assertSame(
            ['guides/g/title', 'guides/g/header', 'guides/g/fold', 'guides/g/text'],
            array_map(static fn(HelpSearchHit $hit): string => $hit->page->path, $hits),
        );
        self::assertSame('About a run.', $hits[0]->text, 'A page its header found shows its description.');
        self::assertSame('The scan reads a folder.', $hits[3]->text);
    }

    public function testEveryWordCountsWhereverItIs(): void
    {
        $search = $this->search(['guides/g/title' => 'It opens nano.']);

        self::assertSame(['guides/g/title'], array_map(static fn(HelpSearchHit $hit): string => $hit->page->path, $search->hits($this->index(), 'scan nano')));
        self::assertSame([], $search->hits($this->index(), 'scan vim'));
        self::assertSame([], $search->hits($this->index(), "  \n"));
        self::assertSame(['a', 'b'], HelpSearch::words(' A b  a '));
    }

    public function testALongTextShowsThePartAroundTheWordItsHeaderLacks(): void
    {
        $text = str_repeat('before ', 40) . 'the nano editor ' . str_repeat('after ', 60);
        $hit  = $this->search(['guides/g/title' => trim($text)])->hits($this->index(), 'scan nano')[0];

        self::assertStringStartsWith('…before', $hit->text);
        self::assertStringEndsWith('after…', $hit->text);
        self::assertStringContainsString(' nano editor ', $hit->text);
        self::assertLessThan(210, mb_strlen($hit->text));
    }

    public function testTheTextIsReadFromTheBuiltFolderAndItsAbsenceIsAFailure(): void
    {
        $dir = $this->createTemporaryDirectory('help-search');
        file_put_contents($dir . '/' . HelpPages::INDEX_FILE, json_encode(['format' => HelpPages::FORMAT, 'sections' => self::SECTIONS], JSON_THROW_ON_ERROR));
        $pages = new HelpPages($dir);

        self::assertSame([], $pages->search(' ')->getValue(), 'A search with no word reads no text.');
        self::assertTrue($pages->search('nano')->isInvalidJsonFailure());

        file_put_contents($dir . '/' . HelpPages::SEARCH_FILE, json_encode(['guides/g/text' => 'nano'], JSON_THROW_ON_ERROR));
        self::assertCount(1, $pages->search('nano')->getValue());

        self::assertTrue((new HelpPages($dir . '/none'))->search('nano')->isFileNotFoundFailure());
    }

    private const array SECTIONS = [['slug' => 'guides', 'title' => 'Guides', 'groups' => [['slug' => 'g', 'title' => 'G', 'pages' => [
        ['path' => 'guides/g/text', 'title' => 'One', 'description' => 'Nothing.'],
        ['path' => 'guides/g/header', 'title' => 'Two', 'description' => 'How to scan.'],
        ['path' => 'guides/g/fold', 'title' => 'Three', 'folds' => ['What is a scan?']],
        ['path' => 'guides/g/title', 'title' => 'Scan again', 'description' => 'About a run.'],
    ]]]]];

    private function index(): HelpIndex
    {
        return HelpIndex::fromArray(['sections' => self::SECTIONS]);
    }

    /**
     * @param array<string, string> $texts
     */
    private function search(array $texts): HelpSearch
    {
        return new HelpSearch($texts);
    }
}
