<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Config\AppDataRoot;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\FailureCause;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;

/**
 * Downloads the pinned Tesseract language models of one set into the data folder.
 *
 * Each model is downloaded beside the models folder, its size and SHA-256 are checked, and only
 * then is it moved into that folder by a rename, so Tesseract never reads half a model and a model
 * whose bytes changed upstream is never kept. A model already in place is left alone, and
 * {@see UnfinishedDownloads} keeps the one that stopped partway, so a second run downloads only
 * what the first one did not finish.
 *
 * Each failure names the model and says what a person can do, because the run's Run Info shows the
 * message to the person who pressed Install. The downloader's own message names Tesseract, which
 * is installed already, so it stays in the log as the failure's cause, as the two hashes do.
 */
final class OcrModelInstaller
{
    public function __construct(
        private readonly ToolDownloader $downloader,
        private readonly OcrModelCatalog $catalog,
        private readonly OcrModels $models,
    ) {}

    /**
     * Installs every model of the set that is missing, or answers a no-op when none is.
     *
     * @param null|callable(int, int): void $onProgress Bytes received of the set, and its bytes.
     * @return Result<null>
     */
    public function install(OcrModelSet $set, ?callable $onProgress = null): Result
    {
        $missing = $this->models->missing($set);
        if ($missing === []) {
            return Result::noOp(ucfirst($set->alreadyInstalled()) . '.')
                ->withCategory(LogCategory::forClass(self::class));
        }
        $target = OcrModels::directory();
        $staging = ManagedToolPaths::stagingRoot() . DIRECTORY_SEPARATOR . AppDataRoot::OCR_MODELS_FOLDER . '-' . bin2hex(random_bytes(6));
        if (!self::makeDirectory($target) || !self::makeDirectory($staging)) {
            return Result::fileSystemFailure('Tabularr could not create the folder ' . LogText::path($target)
                . NameMark::fromStars(' for the models, so nothing was downloaded. Check that the account Tabularr runs as can write to its data folder, then press *Install* again.'))
                ->withCategory(LogCategory::forClass(self::class));
        }
        $total = array_sum(array_map(static fn(OcrModel $model): int => $model->bytes, $missing));
        $done = 0;
        $downloads = UnfinishedDownloads::open($staging);
        // The part of a model that this version no longer pins goes at once.
        $downloads->keepOnly(ToolPackage::Tesseract, array_map(static fn(OcrModel $model): ToolDownload => $model->download(), $this->catalog->all()));
        try {
            foreach ($missing as $model) {
                $refusal = null;
                $progress = $onProgress === null ? null : static function (int $received) use ($onProgress, $done, $total): void {
                    $onProgress($done + $received, $total);
                };
                $download = $model->download();
                $fetched = $downloads->fetch($this->downloader, $download, static function (string $path) use ($model, &$refusal): Result {
                    $checked = self::check($model, $path);
                    $refusal = $checked->isFailure() ? $checked->getMessage() : null;

                    return $checked;
                }, $progress);
                if ($fetched->isFailure()) {
                    return $fetched->getMessage() === $refusal ? $fetched : self::notDownloaded($model, $fetched);
                }
                if (!@rename($downloads->path($download), OcrModels::pathOf($model))) {
                    return Result::fileSystemFailure('The ' . $model->language . ' model was downloaded, but Tabularr could not put it in '
                        . LogText::path($target) . NameMark::fromStars(', so it was not installed. Check that the account Tabularr runs as can write to that folder, then press *Install* again.'))
                        ->withCategory(LogCategory::forClass(self::class));
                }
                $done += $model->bytes;
            }
        } finally {
            $downloads->close();
            foreach (glob($staging . DIRECTORY_SEPARATOR . '*') ?: [] as $left) {
                @unlink($left);
            }
            @rmdir($staging);
        }

        return Result::success('Installed ' . $set->downloadName() . ' from release ' . OcrModelCatalog::VERSION . ' of tessdata_best.')
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return list<OcrModel> The models of the set, for a caller that reports their size. */
    public function models(OcrModelSet $set): array
    {
        return $this->catalog->set($set);
    }

    /** @return list<OcrModel> The models of the set that are not installed, for a caller that reports how many an install added. */
    public function missing(OcrModelSet $set): array
    {
        return $this->models->missing($set);
    }

    /**
     * The failure of a model's download, which names the model rather than Tesseract and says what
     * a person can do, with the downloader's own message as its cause.
     *
     * @param Result<mixed> $downloaded
     * @return Result<never>
     */
    private static function notDownloaded(OcrModel $model, Result $downloaded): Result
    {
        if ($downloaded->getFailureReason() === FailureCause::Internet) {
            return Result::commandFailure('The ' . $model->language . NameMark::fromStars(' model was not downloaded, because the download server cannot be reached. Check that this computer reaches the internet, then press *Install* again.'))
                ->withCause($downloaded)
                ->withFailureReason(FailureCause::Internet)
                ->withCategory(LogCategory::forClass(self::class));
        }

        if ($downloaded->getFailureReason() === DownloadFailure::CertificateNotChecked) {
            return Result::commandFailure('The ' . $model->language . ' model was not downloaded, because the certificate of the download server could not be checked. '
                . CurlToolDownloader::CERTIFICATE_ADVICE)
                ->withCause($downloaded)
                ->withFailureReason(DownloadFailure::CertificateNotChecked)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::commandFailure('The ' . $model->language . NameMark::fromStars(' model was not downloaded, because the download stopped or the server answered with an error. Press *Install* again.'))
            ->withCause($downloaded)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<null> */
    private static function check(OcrModel $model, string $file): Result
    {
        $size = @filesize($file);
        if ($size !== $model->bytes) {
            // A short file is most often a download that stopped, which a second try mends.
            return Result::fileSizeFailure(sprintf(
                NameMark::fromStars('The downloaded %s model is %s, and Tabularr expects %d, so it was not kept. The download may have stopped early, so press *Install* again.'),
                $model->language,
                is_int($size) ? $size . ' bytes' : 'of a size Tabularr cannot read',
                $model->bytes,
            ))->withCategory(LogCategory::forClass(self::class));
        }
        $actual = @hash_file('sha256', $file);
        if (!is_string($actual) || !hash_equals($model->sha256, strtolower($actual))) {
            return Result::unexpectedValueFailure(sprintf(
                NameMark::fromStars('The downloaded %s model is not the file Tabularr expects, so it was not kept. Press *Install* again, and if the same happens, the model has changed where Tabularr downloads it.'),
                $model->language,
            ))->withCause(Result::unexpectedValueFailure(sprintf(
                'The SHA-256 of %s is %s, and the pinned one is %s.',
                LogText::name($model->fileName()),
                is_string($actual) ? strtolower($actual) : 'unreadable',
                $model->sha256,
            )))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Checksum verified.');
    }

    private static function makeDirectory(string $path): bool
    {
        return is_dir($path) || @mkdir($path, 0o755, true) || is_dir($path);
    }
}
