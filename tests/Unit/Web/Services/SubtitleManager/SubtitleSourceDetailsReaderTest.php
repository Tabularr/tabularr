<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Core\Files\UnreachableRootGuard;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageVocabulary;
use App\MediaProcessing\Subtitles\Analysis\Language\SubtitleTextStripper;
use App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextKey;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextManifest;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrack;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextTrackKind;
use App\MediaProcessing\Subtitles\Inventory\ExternalSubtitleReader;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryFactory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\Web\Services\SubtitleManager\SubtitleSourceDetailsReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\InProcessDiskQuestions;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Files\SidecarLocatorFactory;
use Tests\Support\FileTransferFactory;
use Tests\Support\Subtitles\CueListLoaderFactory;
use Tests\Support\Subtitles\EmbeddedTextCueReaderFactory;
use Tests\Support\Subtitles\SubtitleSourceBuilder;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class SubtitleSourceDetailsReaderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const array ENGLISH = [
        'We should go back before the lights go out.',
        'Nobody has opened that door in years.',
        'I told you the pump would fail again.',
        'Where did you find this map?',
        'It was under the floor in the old office.',
        'Keep your voice down, they are listening.',
        'The council meets at noon tomorrow.',
        'You have to trust me on this one.',
        'What happens if the seal breaks?',
        'Then all of us are in trouble.',
        'I can hear something moving below us.',
        'Get the others and meet me at the stairs.',
        'This is not what we agreed.',
        'We never agreed on anything, you just decided.',
        'Bring the lamp and the spare batteries.',
        'How long have you known about this?',
        'Long enough to be afraid of it.',
        'The water is rising faster than they said.',
        'Do not tell anyone what you saw here.',
        'I think we are running out of time.',
    ];

    private const array SPANISH = [
        'Deberíamos volver antes de que se apaguen las luces.',
        'Nadie ha abierto esa puerta en años.',
        'Te dije que la bomba volvería a fallar.',
        '¿Dónde encontraste este mapa?',
        'Estaba debajo del suelo en la oficina vieja.',
        'Baja la voz, nos están escuchando.',
        'El consejo se reúne mañana al mediodía.',
        'Tienes que confiar en mí esta vez.',
        '¿Qué pasa si se rompe el sello?',
        'Entonces todos estaremos en problemas.',
        'Oigo algo que se mueve debajo de nosotros.',
        'Busca a los demás y nos vemos en las escaleras.',
        'Esto no es lo que acordamos.',
        'Nunca acordamos nada, tú lo decidiste.',
        'Trae la lámpara y las pilas de repuesto.',
        '¿Desde cuándo sabes esto?',
        'Desde hace el tiempo suficiente para tenerle miedo.',
        'El agua sube más rápido de lo que dijeron.',
        'No le digas a nadie lo que viste aquí.',
        'Creo que se nos acaba el tiempo.',
    ];

    private string $folder;
    private string $outside;
    private string $cache;
    private string $videoPath;

    protected function setUp(): void
    {
        $this->folder = $this->createTemporaryDirectory('subtitle-details');
        $this->outside = $this->createTemporaryDirectory('subtitle-details-outside');
        $this->cache = $this->createTemporaryDirectory('subtitle-details-cache');
        $this->videoPath = $this->folder . '/Show - S01E04.mkv';
        touch($this->videoPath);
    }

    public function testAnExternalFileGetsItsCueCountFingerprintAndNoReadsAsWhenTheTagAgrees(): void
    {
        $path = $this->writeSrt('Show - S01E04.en.srt', self::ENGLISH, 40);
        $source = SubtitleSourceBuilder::external(4, $path);

        $details = $this->reader()->read($this->video([$source]))[$source->key()];

        self::assertSame(40, $details->cueCount);
        self::assertSame('', $details->readsAs);
        self::assertSame('', $details->unreadable);
        self::assertTrue($details->fingerprint()?->equals(new SourceFingerprint((int) filesize($path), (int) filemtime($path))));
    }

    public function testAFileTaggedFrenchThatReadsAsSpanishSaysSo(): void
    {
        $source = SubtitleSourceBuilder::external(4, $this->writeSrt('Show - S01E04.fr.srt', self::SPANISH, 40), 'fr');

        self::assertSame('es', $this->reader()->read($this->video([$source]))[$source->key()]->readsAs);
    }

    public function testAFileWithNoLanguageReadsAsItsDetectedLanguage(): void
    {
        $source = SubtitleSourceBuilder::external(4, $this->writeSrt('Show - S01E04.srt', self::ENGLISH, 40), '');

        self::assertSame('en', $this->reader()->read($this->video([$source]))[$source->key()]->readsAs);
    }

    public function testAMissingFileIsUnreadable(): void
    {
        $gone = SubtitleSourceBuilder::external(4, $this->folder . '/Show - S01E04.de.srt', 'de');

        self::assertStringContainsString('No file at', $this->reader()->read($this->video([$gone]))[$gone->key()]->unreadable);
    }

    public function testAFileOnAnUnreachableRootIsNotRead(): void
    {
        $blocked = SubtitleSourceBuilder::external(4, $this->writeSrt('Show - S01E04.en.srt', self::ENGLISH, 5));

        $details = $this->reader(ProbeGuardFactory::skipping($blocked->path))->read($this->video([$blocked]))[$blocked->key()];

        self::assertStringContainsString('not reachable', $details->unreadable);
        self::assertNull($details->cueCount);
    }

    public function testALinkToAFileOutsideEveryLibraryIsNotRead(): void
    {
        $target = $this->outside . '/secret.en.srt';
        file_put_contents($target, self::srt(self::ENGLISH, 40));
        $link = $this->folder . '/Show - S01E04.en.srt';
        if (!@symlink($target, $link)) {
            self::markTestSkipped('Cannot create a file symlink here.');
        }
        $source = SubtitleSourceBuilder::external(4, $link);

        $details = $this->reader()->read($this->video([$source]))[$source->key()];

        self::assertNull($details->cueCount);
        self::assertStringContainsString('outside every library', $details->unreadable);
        self::assertNotNull($details->fingerprint(), 'The stat still dates the row.');
    }

    public function testALinkToAFileInTheLibraryIsRead(): void
    {
        $target = $this->writeSrt('Show - S01E04.original.srt', self::ENGLISH, 12);
        $link = $this->folder . '/Show - S01E04.en.srt';
        if (!@symlink($target, $link)) {
            self::markTestSkipped('Cannot create a file symlink here.');
        }
        $source = SubtitleSourceBuilder::external(4, $link);

        self::assertSame(12, $this->reader()->read($this->video([$source]))[$source->key()]->cueCount);
    }

    public function testATextFileOnAShareIsAskedAboutInOneChild(): void
    {
        $path = '//nas/media/Show/Show - S01E04.en.srt';
        $disk = new InProcessDiskQuestions();
        $disk->answers[$path] = ['type' => 'file', 'size' => 120, 'mtime' => 1_700_000_000];
        $guard = ProbeGuardFactory::silentShare('//nas/other', $disk);
        $source = SubtitleSourceBuilder::external(4, $path);

        $details = $this->reader($guard, ['//nas/media'])->read($this->video([$source]))[$source->key()];

        self::assertSame(['//nas/media'], $disk->asked, 'The stat and the locator questions share one child.');
        self::assertSame(120, $details->fingerprint()?->size);
    }

    public function testAnImageFileHasAFingerprintAndNoText(): void
    {
        file_put_contents($this->folder . '/Show - S01E04.sup', 'PG');
        $source = SubtitleSourceBuilder::external(4, $this->folder . '/Show - S01E04.sup');

        $details = $this->reader()->read($this->video([$source]))[$source->key()];

        self::assertNull($details->cueCount);
        self::assertSame(2, $details->fingerprint()?->size);
        self::assertSame('', $details->unreadable);
    }

    public function testAnEmbeddedTrackIsReadOnlyFromTheCacheEntryForTheStoredFingerprint(): void
    {
        $track = SubtitleSourceBuilder::embedded(4, $this->videoPath, language: 'fr', uniqueId: '333');
        $pgs = SubtitleSourceBuilder::embedded(4, $this->videoPath, SubtitleFormat::Pgs, uniqueId: '555', streamOrder: 4);
        $video = $this->video([$track, $pgs]);

        self::assertSame([], $this->reader()->read($video), 'Nothing is cached yet, and nothing starts an extraction.');

        $this->cacheTrack(new EmbeddedTextKey(4, 1000, 1_700_000_000), '333', self::SPANISH);
        $details = $this->reader()->read($video);

        self::assertSame([$track->key()], array_keys($details));
        self::assertSame('es', $details[$track->key()]->readsAs);
        self::assertSame(600, $details[$track->key()]->cueCount, 'An embedded track keeps the count MediaInfo stored.');
        self::assertNull($details[$track->key()]->fingerprint());
    }

    public function testACacheEntryForAnOlderFingerprintIsNotRead(): void
    {
        $track = SubtitleSourceBuilder::embedded(4, $this->videoPath, language: 'fr', uniqueId: '333');
        $this->cacheTrack(new EmbeddedTextKey(4, 999, 1_600_000_000), '333', self::SPANISH);

        self::assertSame([], $this->reader()->read($this->video([$track])));
    }

    /** @param list<string>|null $roots The library roots, the test folder when null. */
    private function reader(?UnreachableRootGuard $guard = null, ?array $roots = null): SubtitleSourceDetailsReader
    {
        $logger = FileTransferFactory::silentLogger();
        $guard ??= ProbeGuardFactory::probesEverything();

        return new SubtitleSourceDetailsReader(
            new ExternalSubtitleReader($guard, CueListLoaderFactory::real(), new SubtitleInventoryFactory(), new ResultHandler($logger)),
            $guard,
            SidecarLocatorFactory::forRoots($this, $roots ?? [$this->folder], $guard),
            CueListLoaderFactory::real(),
            new EmbeddedTextStore($this->cache),
            EmbeddedTextCueReaderFactory::real(),
            new TextLanguageDetector(new SubtitleTextStripper(), new LanguageVocabulary()),
            new LanguageUtils(),
            new ResultHandler($logger),
            $logger,
        );
    }

    /** @param list<SubtitleSource> $sources */
    private function video(array $sources): VideoSubtitles
    {
        return new VideoSubtitles(4, $this->videoPath, 'Show', [[1, 4]], '', 2700.0, new SourceFingerprint(1000, 1_700_000_000), $sources);
    }

    /** @param list<string> $lines */
    private function writeSrt(string $name, array $lines, int $count): string
    {
        $path = $this->folder . '/' . $name;
        file_put_contents($path, self::srt($lines, $count));

        return $path;
    }

    /** @param list<string> $lines */
    private function cacheTrack(EmbeddedTextKey $key, string $uniqueId, array $lines): void
    {
        $store = new EmbeddedTextStore($this->cache);
        self::assertTrue($store->ensureEntryDirectory($key));
        $track = new EmbeddedTextTrack(2, $uniqueId, 'S_TEXT/UTF8', EmbeddedTextTrackKind::Text, 'track-2.srt', 'srt');
        file_put_contents($store->trackPath($key, $track), self::srt($lines, 40));
        self::assertTrue($store->writeManifest(EmbeddedTextManifest::fromExtraction($key, [$track], 1_700_000_100))->isSuccess());
    }

    /** @param list<string> $lines */
    private static function srt(array $lines, int $count): string
    {
        $blocks = [];
        for ($i = 0; $i < $count; $i++) {
            $start = 5 + $i * 4;
            $blocks[] = sprintf("%d\n00:%02d:%02d,000 --> 00:%02d:%02d,500\n%s\n", $i + 1, intdiv($start, 60), $start % 60, intdiv($start + 2, 60), ($start + 2) % 60, $lines[$i % count($lines)]);
        }

        return implode("\n", $blocks);
    }
}
