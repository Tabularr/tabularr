<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

/**
 * The pinned Tesseract language models Tabularr downloads into its data folder, so every system
 * reads picture subtitles with the same models, whichever Tesseract its packages carry.
 *
 * The models are those of tessdata_best at tag 4.1.0, the models the measurement of
 * 2026-12-17 read with, which Tesseract 4 and 5 both load. Each SHA-256 was computed from the
 * bytes at the tag on a lab guest, because GitHub gives a repository file's Git hash rather than
 * one of its bytes, so the hash proves the bytes have not changed since they were measured. Each
 * size is the size the repository's tree gives.
 *
 * English is a set of its own, because the Tesseract button installs it. The other set holds the
 * languages measured on synthetic subtitles, Greek and Korean included though they read fewer cues
 * right than the rest, because every file Tabularr reads waits for a person to check it. Arabic,
 * which read one cue in five right, is left out, and Chinese and Japanese wait until a user asks
 * for them.
 */
final class OcrModelCatalog
{
    /** The tessdata_best tag every model is pinned at. */
    public const string VERSION = '4.1.0';

    /**
     * Each model by its Tesseract code: its language's English name, its SHA-256, its size, and
     * its set.
     *
     * @var array<string, array{0: string, 1: string, 2: int, 3: OcrModelSet}>
     */
    private const array MODELS = [
        'eng' => ['English', '8280aed0782fe27257a68ea10fe7ef324ca0f8d85bd2fd145d1c2b560bcb66ba', 15_400_601, OcrModelSet::English],
        'spa' => ['Spanish', 'e2c1ffdad8b30f26c45d4017a9183d3a7f9aa69e59918be4f88b126fac99ab2c', 13_570_187, OcrModelSet::OtherLanguages],
        'fra' => ['French', '907743d98915c91a3906dfbf6e48b97598346698fe53aaa797e1a064ffcac913', 3_972_885, OcrModelSet::OtherLanguages],
        'deu' => ['German', '8407331d6aa0229dc927685c01a7938fc5a641d1a9524f74838cdac599f0d06e', 8_628_461, OcrModelSet::OtherLanguages],
        'ita' => ['Italian', '8df9c89176fb93f56bf4b2d4ede04c01c1f31d4b7697fbd76cc336df700f3f38', 8_863_635, OcrModelSet::OtherLanguages],
        'por' => ['Portuguese', '711de9dbb8052067bd42f16b9119967f30bada80d57e2ef24f65d09f531adb04', 8_159_939, OcrModelSet::OtherLanguages],
        'nld' => ['Dutch', '92e7a1ad4bf8082e268de57c7823316ec024935702c6ed2a1e473b3a071aa733', 8_903_736, OcrModelSet::OtherLanguages],
        'swe' => ['Swedish', '360303308aa5d4a912ac3b3637691152b7532d9bd6e960639db1affb83db7ea9', 14_325_549, OcrModelSet::OtherLanguages],
        'pol' => ['Polish', 'e80cc4cefbdface06e9223f43f089556b9dcf104020fbc0a200f6863c57d4405', 11_978_867, OcrModelSet::OtherLanguages],
        'rus' => ['Russian', 'b617eb6830ffabaaa795dd87ea7fd251adfe9cf0efe05eb9a2e8128b7728d6b6', 15_301_764, OcrModelSet::OtherLanguages],
        'ell' => ['Greek', '288b4ea00bab450cf39893d22f04a2835a8469b673b5b20dcb39b159d1bbc9b8', 8_945_021, OcrModelSet::OtherLanguages],
        'kor' => ['Korean', 'f888d4038348a0c3d25151e7f452bda0d74ca275b18cab146798bcbb94084fff', 12_528_128, OcrModelSet::OtherLanguages],
    ];

    /**
     * The Tesseract code of each language by its two-letter code, as a track's tag reads once
     * normalized, for every language Tesseract has a model of that Tabularr names. Chinese,
     * Japanese, and Arabic are here, so a track in one of them is named as a language Tabularr has
     * no model of rather than as an unknown one.
     *
     * @var array<string, string>
     */
    private const array BY_TWO_LETTER_CODE = [
        'en' => 'eng', 'es' => 'spa', 'fr' => 'fra', 'de' => 'deu', 'it' => 'ita', 'pt' => 'por',
        'nl' => 'nld', 'sv' => 'swe', 'pl' => 'pol', 'ru' => 'rus', 'el' => 'ell', 'ko' => 'kor',
        'zh' => 'chi_sim', 'ja' => 'jpn', 'ar' => 'ara',
    ];

    /** @var array<string, array{0: string, 1: string, 2: int, 3: OcrModelSet}> */
    private readonly array $models;

    /**
     * The pinned models, unless a test names others.
     *
     * @param array<string, array{0: string, 1: string, 2: int, 3: OcrModelSet}>|null $models
     */
    public function __construct(?array $models = null)
    {
        $this->models = $models ?? self::MODELS;
    }

    /** @return list<OcrModel> The models of one set, in the order above. */
    public function set(OcrModelSet $set): array
    {
        $models = [];
        foreach ($this->models as $code => [$language, $sha256, $bytes, $of]) {
            if ($of === $set) {
                $models[] = new OcrModel($code, $language, $sha256, $bytes);
            }
        }

        return $models;
    }

    /** @return list<OcrModel> Every model, English first. */
    public function all(): array
    {
        return [...$this->set(OcrModelSet::English), ...$this->set(OcrModelSet::OtherLanguages)];
    }

    /** The model of a Tesseract language code, or null for a language Tabularr has no model of. */
    public function model(string $code): ?OcrModel
    {
        foreach ($this->all() as $model) {
            if ($model->code === $code) {
                return $model;
            }
        }

        return null;
    }

    /** The model of a language by its two-letter code, or null when Tabularr has none. */
    public function forLanguage(string $twoLetterCode): ?OcrModel
    {
        $code = self::BY_TWO_LETTER_CODE[strtolower($twoLetterCode)] ?? null;

        return $code === null ? null : $this->model($code);
    }

    /** The set a language's model belongs to, so a reason can name the button that installs it. */
    public function setOf(string $code): ?OcrModelSet
    {
        return $this->models[$code][3] ?? null;
    }

    /** The bytes a set downloads. */
    public function bytes(OcrModelSet $set): int
    {
        return array_sum(array_map(static fn(OcrModel $model): int => $model->bytes, $this->set($set)));
    }
}
