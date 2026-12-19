<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Core\Files\LongNameMode;
use App\Core\Files\TitleCutRules;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Library\Rename\RenamedNameFitter;
use App\Library\Rename\SidecarFolderListing;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

#[CoversClass(RenamedNameFitter::class)]
final class RenamedNameFitterTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tmp;

    protected function setUp(): void
    {
        $this->tmp = $this->createTemporaryDirectory('renamed-name-fitter');
    }

    /** An episode name of 302 bytes, whose title carries the excess. */
    private static function longName(string $extension = 'mkv'): string
    {
        return 'Show (2020) - S01E01 - ' . trim(str_repeat('Long Title ', 24)) . ' [WEBDL-1080p][x264]-GRP.' . $extension;
    }

    public function testANameThatFitsIsKept(): void
    {
        $fitted = self::path(FileTransferFactory::renamedNameFitter()->fit($this->tmp . '/old.mkv', $this->tmp . '/new.mkv', false));

        self::assertSame($this->tmp . '/new.mkv', $fitted);
    }

    /** A name the rename does not change is never fitted, even past the limit under Refuse. */
    public function testTheCurrentNameIsNeverFittedOrRefused(): void
    {
        $path = $this->tmp . '/' . self::longName();

        $fitted = self::path(FileTransferFactory::renamedNameFitter('refuse')->fit($path, $path, true));

        self::assertSame($path, $fitted);
    }

    public function testAVideoIsCutAndKeepsRoomForAForcedSubtitle(): void
    {
        $fitted = self::path(FileTransferFactory::renamedNameFitter()->fit($this->tmp . '/old.mkv', $this->tmp . '/' . self::longName(), false));

        $name = basename($fitted);
        self::assertSame($this->tmp, dirname($fitted));
        self::assertStringEndsWith('... [WEBDL-1080p][x264]-GRP.mkv', $name);
        self::assertLessThanOrEqual(255 - strlen('.en.forced'), strlen($name));
    }

    /** The sidecars that follow the video reserve their own suffixes, read from its folder once. */
    public function testTheSidecarsThatFollowReserveTheirSuffixes(): void
    {
        $suffix = '.en.sdh.forced.commentary.srt';
        file_put_contents($this->tmp . '/old.mkv', 'video');
        file_put_contents($this->tmp . '/old' . $suffix, 'subtitle');
        $listing = new SidecarFolderListing();
        $fitter = FileTransferFactory::renamedNameFitter();

        $withSidecars = basename(self::path($fitter->fit($this->tmp . '/old.mkv', $this->tmp . '/' . self::longName(), true, null, $listing)));
        $without = basename(self::path($fitter->fit($this->tmp . '/old.mkv', $this->tmp . '/' . self::longName(), false, null, $listing)));

        $reserved = strlen($suffix) - strlen('.mkv');
        self::assertLessThanOrEqual(255 - $reserved, strlen($withSidecars));
        self::assertGreaterThan(255 - $reserved - 5, strlen($withSidecars), 'the cut takes no more than the reserve asks');
        self::assertLessThan(strlen($without), strlen($withSidecars));
        self::assertSame(['old' . $suffix, 'old.mkv'], $listing->names($this->tmp), 'the folder is listed once, in byte order');
    }

    /** A subtitle pairs with its video by name, so it is refused rather than cut. */
    public function testASubtitleIsRefusedRatherThanCut(): void
    {
        $fitted = FileTransferFactory::renamedNameFitter()->fit($this->tmp . '/old.en.srt', $this->tmp . '/' . self::longName('en.srt'), false);

        self::assertTrue($fitted->isFailure());
        self::assertStringContainsString(NameMark::of(SettingsPath::FileNaming->then('Long Name Handling')), $fitted->getMessage());
    }

    /** A file that is neither a video nor a subtitle is cut, with no sidecar room. */
    public function testAnotherFileIsCutWithNoSidecarRoom(): void
    {
        $fitted = self::path(FileTransferFactory::renamedNameFitter()->fit($this->tmp . '/old.nfo', $this->tmp . '/' . self::longName('nfo'), true));

        self::assertSame(255, strlen(basename($fitted)));
    }

    public function testTheOverrideReplacesTheSettingAndIsNamedInTheRefusal(): void
    {
        $fitter = FileTransferFactory::renamedNameFitter('fit_file_names');

        $refused = $fitter->fit($this->tmp . '/old.mkv', $this->tmp . '/' . self::longName(), false, LongNameMode::Refuse);
        $shortened = FileTransferFactory::renamedNameFitter('refuse')->fit($this->tmp . '/old.mkv', $this->tmp . '/' . self::longName(), false, LongNameMode::FitFileNames);

        self::assertTrue($refused->isFailure());
        self::assertStringEndsWith(NameMark::fromStars('the *Long Name Handling* option of this task.'), $refused->getMessage());
        self::assertTrue($shortened->isSuccess());
    }

    /** Fit Windows paths measures the destination folder, which a media manager rename may change. */
    public function testFitWindowsPathsMeasuresTheDestinationFolder(): void
    {
        $deep = $this->tmp . '/' . str_repeat('d', 120);
        $name = 'Show (2020) - S01E01 - ' . trim(str_repeat('Long Title ', 6)) . ' [WEBDL-1080p]-GRP.mkv';

        $shallow = self::path(FileTransferFactory::renamedNameFitter('fit_windows_paths', 400)->fit($this->tmp . '/old.mkv', $this->tmp . '/' . $name, false));
        // The limit leaves the name 20 units short beside the deep folder, plus the forced subtitle's room.
        $limit = strlen($deep) + 1 + strlen($name) - 20;
        $moved = self::path(FileTransferFactory::renamedNameFitter('fit_windows_paths', $limit)->fit($this->tmp . '/old.mkv', $deep . '/' . $name, false));
        $kept = self::path(FileTransferFactory::renamedNameFitter('fit_windows_paths', $limit)->fit($this->tmp . '/old.mkv', $this->tmp . '/' . $name, false));

        self::assertSame($name, basename($shallow));
        self::assertSame($name, basename($kept), 'the shallow folder leaves room at the same limit');
        self::assertSame($deep, dirname($moved));
        self::assertStringContainsString('...', basename($moved));
    }

    /** Shortening fits the current name to the target at whole words, with room for the video's sidecars, whatever the setting says. */
    public function testShortenFitsTheCurrentNameToTheTarget(): void
    {
        $suffix = '.en.sdh.forced.commentary.srt';
        $name = 'Show (2020) - S01E01 - ' . trim(str_repeat('Long Title ', 6)) . ' [WEBDL-1080p]-GRP.mkv';
        $path = $this->tmp . '/' . $name;
        file_put_contents($path, 'video');
        file_put_contents(substr($path, 0, -4) . $suffix, 'subtitle');
        $target = strlen($path) - 20;
        $rules = new TitleCutRules(3, false, 3);

        $shortened = FileTransferFactory::renamedNameFitter('refuse')->shorten($path, $target, $rules);
        $fitting = FileTransferFactory::renamedNameFitter('refuse')->shorten($path, strlen($path) + strlen($suffix), $rules);

        self::assertNotNull($shortened->fittedName);
        self::assertSame('Show (2020) - S01E01 - Long Title Long... [WEBDL-1080p]-GRP.mkv', $shortened->fittedName);
        self::assertLessThanOrEqual($target, $shortened->fittedPathUnits + strlen($suffix) - strlen('.mkv'));
        self::assertSame(strlen($suffix) - strlen('.mkv'), $shortened->reserveUnits, 'the sidecar beside the video sets the reserve');
        self::assertFalse($fitting->shortened(), 'a path that fits with its sidecars is kept');
    }

    /** A subtitle is never shortened apart from its video. */
    public function testShortenNeverCutsASubtitle(): void
    {
        $path = $this->tmp . '/Show - S01E01 - ' . trim(str_repeat('Word ', 20)) . '.en.srt';

        $refused = FileTransferFactory::renamedNameFitter()->shorten($path, 64, new TitleCutRules(1, true, 1));

        self::assertNull($refused->fittedName);
        self::assertTrue($refused->neverCut);
    }

    /**
     * The path a fit answered, after asserting it succeeded.
     *
     * @param Result<string> $fitted
     */
    private static function path(Result $fitted): string
    {
        self::assertTrue($fitted->isSuccess(), $fitted->getMessage());

        return $fitted->getValue();
    }
}
