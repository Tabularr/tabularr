<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Config\AppDataRoot;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Tools\Provisioning\OcrModelCatalog;
use App\Tools\Provisioning\OcrModelInstaller;
use App\Tools\Provisioning\OcrModels;
use App\Tools\Provisioning\OcrModelSet;
use App\Tools\Provisioning\ToolDownload;
use App\Tools\Provisioning\ToolDownloader;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Tesseract language models Tabularr downloads: which are pinned, where they go, and that a
 * model whose bytes are not the pinned ones is never kept.
 */
final class OcrModelsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string|false $previousDataDir = false;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->createTemporaryDirectory('ocr-models'));
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
    }

    public function testTheTesseractButtonInstallsEnglishAndTheOtherButtonEveryMeasuredLanguage(): void
    {
        $catalog = new OcrModelCatalog();

        self::assertSame(['eng'], array_map(static fn($model): string => $model->code, $catalog->set(OcrModelSet::English)));
        self::assertSame(
            ['spa', 'fra', 'deu', 'ita', 'por', 'nld', 'swe', 'pol', 'rus', 'ell', 'kor'],
            array_map(static fn($model): string => $model->code, $catalog->set(OcrModelSet::OtherLanguages)),
        );
        self::assertSame(OcrModelSet::English->value, 'tesseract');
    }

    public function testEveryModelIsPinnedAtTheMeasuredTagWithItsHashAndSize(): void
    {
        foreach ((new OcrModelCatalog())->all() as $model) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $model->sha256, $model->language);
            self::assertGreaterThan(1_000_000, $model->bytes, $model->language);
            self::assertSame('https://raw.githubusercontent.com/tesseract-ocr/tessdata_best/4.1.0/' . $model->code . '.traineddata', $model->url());
        }
        self::assertSame(15_400_601, (new OcrModelCatalog())->bytes(OcrModelSet::English));
    }

    public function testTheInstallerKeepsAModelWhoseBytesAreThePinnedOnes(): void
    {
        [$catalog, $models] = self::fixture(['eng' => 'english model bytes', 'spa' => 'spanish model bytes']);
        $installer = new OcrModelInstaller(self::downloader(['eng' => 'english model bytes', 'spa' => 'spanish model bytes']), $catalog, $models);

        $installed = $installer->install(OcrModelSet::English);

        self::assertTrue($installed->isSuccess(), $installed->getMessage());
        self::assertSame('english model bytes', file_get_contents(OcrModels::directory() . '/eng.traineddata'));
        self::assertSame(['eng'], $models->installedCodes());
        self::assertFalse($models->setInstalled(OcrModelSet::OtherLanguages));
        self::assertSame(ResultStatus::NoOp, $installer->install(OcrModelSet::English)->getStatus());
    }

    public function testAModelWhoseBytesChangedUpstreamIsNotKept(): void
    {
        [$catalog, $models] = self::fixture(['eng' => 'english model bytes']);
        $installer = new OcrModelInstaller(self::downloader(['eng' => 'english model byte!']), $catalog, $models);

        $installed = $installer->install(OcrModelSet::English);

        self::assertTrue($installed->isFailure());
        self::assertStringContainsString('does not match its expected SHA-256', $installed->getMessage());
        self::assertFileDoesNotExist(OcrModels::directory() . '/eng.traineddata');
        self::assertSame([], $models->installedCodes());
    }

    public function testAModelOfAnotherSizeDoesNotCountAsInstalled(): void
    {
        [, $models] = self::fixture(['eng' => 'english model bytes']);
        mkdir(OcrModels::directory(), 0o777, true);
        file_put_contents(OcrModels::directory() . '/eng.traineddata', 'cut short');

        self::assertNull($models->installed('eng'));
        self::assertFalse($models->setInstalled(OcrModelSet::English));
    }

    /**
     * A catalog of the given models, English first and every other one in the other set, with the
     * hash and size of their bytes.
     *
     * @param array<string, string> $bytes
     * @return array{0: OcrModelCatalog, 1: OcrModels}
     */
    private static function fixture(array $bytes): array
    {
        $pinned = [];
        foreach ($bytes as $code => $content) {
            $pinned[$code] = [$code, hash('sha256', $content), strlen($content), $code === 'eng' ? OcrModelSet::English : OcrModelSet::OtherLanguages];
        }
        $catalog = new OcrModelCatalog($pinned);

        return [$catalog, new OcrModels($catalog)];
    }

    /** @param array<string, string> $served The bytes served for each model's code. */
    private static function downloader(array $served): ToolDownloader
    {
        return new class ($served) implements ToolDownloader {
            /** @param array<string, string> $served */
            public function __construct(private readonly array $served) {}

            public function download(ToolDownload $download, string $destinationPath, ?callable $onProgress = null): Result
            {
                $code = basename($download->url, '.traineddata');
                file_put_contents($destinationPath, $this->served[$code] ?? '');

                return Result::success('Downloaded.');
            }
        };
    }
}
