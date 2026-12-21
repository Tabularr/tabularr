<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Config\AppDataRoot;

/**
 * Which pinned Tesseract language models are in the data folder, and where.
 *
 * A model counts as installed while its file is there at the size the catalog pins, because the
 * installer moves a model into place only after its SHA-256 matched, and a file of another size
 * is one something else changed. Settings → Media Tools and the tasks that read picture subtitles
 * ask the same question here, so a page that says a language is ready and a task that reads it
 * cannot disagree.
 */
final class OcrModels
{
    public function __construct(private readonly OcrModelCatalog $catalog) {}

    /** The folder Tesseract is pointed at with `--tessdata-dir`. */
    public static function directory(): string
    {
        return ManagedToolPaths::root() . DIRECTORY_SEPARATOR . AppDataRoot::OCR_MODELS_FOLDER;
    }

    /** The path of one model's file. */
    public static function pathOf(OcrModel $model): string
    {
        return self::directory() . DIRECTORY_SEPARATOR . $model->fileName();
    }

    public function isInstalled(OcrModel $model): bool
    {
        $path = self::pathOf($model);

        return is_file($path) && @filesize($path) === $model->bytes;
    }

    /** Whether every model of the set is installed. */
    public function setInstalled(OcrModelSet $set): bool
    {
        return $this->missing($set) === [];
    }

    /** @return list<OcrModel> The models of the set that are not installed. */
    public function missing(OcrModelSet $set): array
    {
        return array_values(array_filter($this->catalog->set($set), fn(OcrModel $model): bool => !$this->isInstalled($model)));
    }

    /** The installed model of a Tesseract language code, or null when it is not installed. */
    public function installed(string $code): ?OcrModel
    {
        $model = $this->catalog->model($code);

        return $model !== null && $this->isInstalled($model) ? $model : null;
    }

    /** @return list<string> The Tesseract codes of every installed model. */
    public function installedCodes(): array
    {
        $codes = [];
        foreach ($this->catalog->all() as $model) {
            if ($this->isInstalled($model)) {
                $codes[] = $model->code;
            }
        }

        return $codes;
    }
}
