<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use PHPUnit\Framework\TestCase;

/**
 * The mark after a path on the Libraries settings page: a lock for a path set to read only and a
 * warning for one the app could not write.
 *
 * Status names a path that cannot be written and links to this page, so the page marks it. The
 * user's own choice is the answer before any record, and a path nothing was found about has no
 * mark, because the app writes there as it would anywhere.
 *
 * Mirrors: src/Web/Views/partials/settings/libraries/master-detail.php.
 */
final class LibraryPathMarkTest extends TestCase
{
    private const string LIBRARY = '/data/media';

    public function testNoColumnNamesTheAccessOfAPath(): void
    {
        $html = $this->render(readOnly: false);

        self::assertStringNotContainsString('>Access<', $html);
        self::assertStringNotContainsString('Not checked', $html);
        self::assertStringNotContainsString('Read and write', $html);
    }

    public function testAPathWithNothingRecordedHasNoMark(): void
    {
        self::assertStringNotContainsString('library-path-mark', $this->render(readOnly: false));
    }

    public function testAReadOnlyPathHasALock(): void
    {
        $html = $this->render(readOnly: true);

        self::assertStringContainsString('fa-lock', $html);
        self::assertStringContainsString('<span class="sr-only">Read only</span>', $html);
        self::assertStringNotContainsString('library-path-mark--warning', $html);
    }

    public function testAPathTheAppCouldNotWriteHasAWarningWithTheReason(): void
    {
        $html = $this->render(readOnly: false, unwritable: [self::LIBRARY => 'Permission denied']);

        self::assertStringContainsString('library-path-mark--warning', $html);
        self::assertStringContainsString('Tabularr could not write here: Permission denied. Tasks that change files under this path will not run.', $html);
        self::assertStringContainsString('<span class="sr-only">Cannot write</span>', $html);
    }

    /** A path that takes new files and refuses their delete says so in its own words. */
    public function testAPathThatRefusesDeletesSaysTabularrCanAddFilesButNotDeleteThem(): void
    {
        $html = $this->render(readOnly: false, unwritable: [self::LIBRARY => \App\Core\Files\DirectoryWriteProbe::UNDELETABLE_DETAIL]);

        self::assertStringContainsString('library-path-mark--warning', $html);
        self::assertStringContainsString(
            'data-tooltip="Tabularr can add files here but not delete them. Tasks that replace, move, or delete files under this path will not run."',
            $html,
        );
        self::assertStringContainsString('<span class="sr-only">Cannot delete</span>', $html);
    }

    public function testARefusalWithNoReasonStillReadsAsASentence(): void
    {
        self::assertStringContainsString('Tabularr could not write here. Tasks', $this->render(readOnly: false, unwritable: [self::LIBRARY => '']));
    }

    /** A record is kept under the normalized path, and the row shows the stored one. */
    public function testTheRecordIsFoundByTheNormalizedPath(): void
    {
        $html = $this->render(readOnly: false, unwritable: ['D:/Media/Movies' => 'Access is denied'], path: 'D:\\Media\\Movies\\');

        self::assertStringContainsString('Access is denied', $html);
    }

    /** A path set to read only has nothing to fix, so its lock stands whatever a test found. */
    public function testAReadOnlyPathKeepsItsLockDespiteARefusedRecord(): void
    {
        $html = $this->render(readOnly: true, unwritable: [self::LIBRARY => 'Permission denied']);

        self::assertStringContainsString('fa-lock', $html);
        self::assertStringNotContainsString('Permission denied', $html);
    }

    /** While Library Access is read only the app writes nowhere, so a refusal is not a fault. */
    public function testNoPathHasAWarningWhileTheAppIsReadOnly(): void
    {
        $html = $this->render(readOnly: false, unwritable: [self::LIBRARY => 'Permission denied'], appReadOnly: true);

        self::assertStringNotContainsString('library-path-mark', $html);
    }

    /** The reason is the operating system's own text, so it is escaped. */
    public function testTheReasonIsEscaped(): void
    {
        $html = $this->render(readOnly: false, unwritable: [self::LIBRARY => '"><script>']);

        self::assertStringNotContainsString('"><script>', $html);
        self::assertStringContainsString('&quot;&gt;&lt;script&gt;', $html);
    }

    /** @param array<string, string> $unwritable */
    private function render(bool $readOnly, array $unwritable = [], bool $appReadOnly = false, string $path = self::LIBRARY): string
    {
        $scope = [
            'libraryReadOnly'  => $appReadOnly,
            'libraries'        => [[
                'id'         => 1,
                'config_key' => 'movies',
                'name'       => 'Movies',
                'paths'      => [[
                    'id'         => 1,
                    'path'       => $path,
                    'media_type' => 'movie',
                    'read_only'  => $readOnly,
                ]],
            ]],
            'library_stats'    => [],
            'connection_names' => [],
            'unwritable_paths' => $unwritable,
        ];

        $file = dirname(__DIR__, 5) . '/src/Web/Views/partials/settings/libraries/master-detail.php';
        $render = static function (string $__file, array $__scope): string {
            extract($__scope, EXTR_SKIP);
            ob_start();
            try {
                include $__file;
                $html = ob_get_contents();

                return is_string($html) ? $html : '';
            } finally {
                ob_end_clean();
            }
        };

        return $render($file, $scope);
    }
}
