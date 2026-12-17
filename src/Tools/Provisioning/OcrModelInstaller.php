<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\Result;

/**
 * Downloads the pinned Tesseract language models of one set into the data folder.
 *
 * Each model is downloaded into staging, its size and SHA-256 are checked, and only then is it
 * moved into the models folder by a rename, so Tesseract never reads half a model and a model whose
 * bytes changed upstream is never kept. A model already in place is left alone, so a second run
 * downloads only what the first one did not finish.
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
            return Result::noOp(ucfirst($set->downloadName()) . ' ' . OcrModelCatalog::VERSION . ' is already installed.')
                ->withCategory(LogCategory::forClass(self::class));
        }
        $target = OcrModels::directory();
        $staging = ManagedToolPaths::stagingRoot() . DIRECTORY_SEPARATOR . 'tessdata-' . bin2hex(random_bytes(6));
        if (!self::makeDirectory($target) || !self::makeDirectory($staging)) {
            return Result::fileSystemFailure('Could not create ' . LogText::path($target) . '. Is the data root writable?')
                ->withCategory(LogCategory::forClass(self::class));
        }
        $total = array_sum(array_map(static fn(OcrModel $model): int => $model->bytes, $missing));
        $done = 0;
        try {
            foreach ($missing as $model) {
                $file = $staging . DIRECTORY_SEPARATOR . $model->fileName();
                $progress = $onProgress === null ? null : static function (int $received) use ($onProgress, $done, $total): void {
                    $onProgress($done + $received, $total);
                };
                $downloaded = $this->downloader->download($model->download(), $file, $progress);
                if ($downloaded->isFailure()) {
                    return $downloaded;
                }
                $checked = self::check($model, $file);
                if ($checked->isFailure()) {
                    return $checked;
                }
                if (!@rename($file, OcrModels::pathOf($model))) {
                    return Result::fileSystemFailure('Could not move the ' . $model->language . ' model into ' . LogText::path($target) . '.')
                        ->withCategory(LogCategory::forClass(self::class));
                }
                $done += $model->bytes;
            }
        } finally {
            foreach (glob($staging . DIRECTORY_SEPARATOR . '*') ?: [] as $left) {
                @unlink($left);
            }
            @rmdir($staging);
        }

        return Result::success('Installed ' . $set->downloadName() . ' ' . OcrModelCatalog::VERSION . '.')
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return list<OcrModel> The models of the set, for a caller that reports their size. */
    public function models(OcrModelSet $set): array
    {
        return $this->catalog->set($set);
    }

    /** @return Result<null> */
    private static function check(OcrModel $model, string $file): Result
    {
        $size = @filesize($file);
        if ($size !== $model->bytes) {
            return Result::fileSizeFailure(sprintf(
                'The %s model is %s bytes, and %d were expected. The file has changed upstream, so it was not installed.',
                $model->language,
                is_int($size) ? (string) $size : 'an unknown number of',
                $model->bytes,
            ))->withCategory(LogCategory::forClass(self::class));
        }
        $actual = @hash_file('sha256', $file);
        if (!is_string($actual) || !hash_equals($model->sha256, strtolower($actual))) {
            return Result::unexpectedValueFailure(sprintf(
                'The %s model does not match its expected SHA-256 (expected %s, got %s), so it was not installed.',
                $model->language,
                $model->sha256,
                is_string($actual) ? strtolower($actual) : 'none',
            ))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Checksum verified.');
    }

    private static function makeDirectory(string $path): bool
    {
        return is_dir($path) || @mkdir($path, 0o755, true) || is_dir($path);
    }
}
