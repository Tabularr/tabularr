<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

/**
 * One pinned Tesseract language model, a `.traineddata` file of the tessdata_best repository at
 * the version {@see OcrModelCatalog::VERSION} names, with the SHA-256 and the size its bytes must
 * have before Tabularr keeps it.
 */
final readonly class OcrModel
{
    /**
     * @param string $code     Tesseract's name for the language, such as `eng`, which is also
     *                         the model's file name without `.traineddata`.
     * @param string $language The language's English name, such as English.
     * @param string $sha256   Lower-case hex.
     * @param int    $bytes    The model's size.
     */
    public function __construct(
        public string $code,
        public string $language,
        public string $sha256,
        public int $bytes,
    ) {}

    /** The model's file name in the models folder. */
    public function fileName(): string
    {
        return $this->code . '.traineddata';
    }

    /**
     * The model's address at the pinned version, a tag of the repository, so its bytes never
     * change under it.
     *
     * @return non-empty-string
     */
    public function url(): string
    {
        return 'https://raw.githubusercontent.com/tesseract-ocr/tessdata_best/' . OcrModelCatalog::VERSION . '/' . $this->fileName();
    }

    /** The model as a download the shared downloader fetches. */
    public function download(): ToolDownload
    {
        return new ToolDownload(
            package: ToolPackage::Tesseract,
            version: OcrModelCatalog::VERSION,
            url: $this->url(),
            sha256: $this->sha256,
            bytes: $this->bytes,
            stripPrefix: '',
            executables: [],
        );
    }
}
