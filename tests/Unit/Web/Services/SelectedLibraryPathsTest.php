<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Web\Services\SelectedLibraryPaths;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The paths a dialog of several paths posts, and the fields the person changed in it.
 */
final class SelectedLibraryPathsTest extends TestCase
{
    public function testARequestWithNoTargetsComesFromTheDialogOfOnePath(): void
    {
        self::assertNull(SelectedLibraryPaths::targets(['path' => '/media/a']));
        self::assertNull(SelectedLibraryPaths::targets(['targets' => ['library' => 'tv']]), 'A field that is not text is not a list of paths.');
    }

    /** @return iterable<string, array{0: string, 1: list<array{library: string, path: string}>}> */
    public static function postedTargets(): iterable
    {
        yield 'two paths' => ['[{"library":"tv","path":"/media/a"},{"library":"tv","path":"/media/b"}]', [['library' => 'tv', 'path' => '/media/a'], ['library' => 'tv', 'path' => '/media/b']]];
        yield 'text that is not JSON' => ['{', []];
        yield 'an empty list' => ['[]', []];
        yield 'an entry with no library or path' => ['[{"library":" ","path":"/media/a"},{"library":"tv"},"x",7]', []];
        yield 'odd characters kept as they are' => ['[{"library":"tv","path":"/media/é & \"q\" <b>"}]', [['library' => 'tv', 'path' => '/media/é & "q" <b>']]];
    }

    /** @param list<array{library: string, path: string}> $expected */
    #[DataProvider('postedTargets')]
    public function testTheTargetsAreReadFromTheJsonList(string $posted, array $expected): void
    {
        self::assertSame($expected, SelectedLibraryPaths::targets(['targets' => $posted]));
    }

    public function testOnlyTheNamedFieldsAreChosenAndACheckboxNotPostedIsCleared(): void
    {
        self::assertSame(
            ['inotify_enabled' => '', 'read_nfo' => '1', 'metadata_source' => 'servarr'],
            SelectedLibraryPaths::chosen([
                'bulk_changed'    => 'metadata_source, read_nfo,inotify_enabled,path,unknown',
                'read_nfo'        => '1',
                'metadata_source' => 'servarr',
                'read_only'       => '1',
                'path'            => '/media/elsewhere',
            ]),
        );
        self::assertSame([], SelectedLibraryPaths::chosen(['read_only' => '1']));
    }
}
