<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Database\StoredSubtitleTracks;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagChecker;
use App\Tasks\Batch\Models\MissingNeed;
use App\Tools\Provisioning\OcrModel;
use App\Tools\Provisioning\OcrModelCatalog;
use App\Tools\Provisioning\OcrModels;
use App\Tools\Provisioning\OcrModelSet;

/**
 * The Tesseract models that the tasks reading image-based subtitles need and that are not installed,
 * and which files of a run wait for one, judged from the tracks MediaInfo stored without opening a
 * file. Convert Embedded Image-Based Subtitles to SRT Files and Add SRT Track from Image-Based
 * Subtitles both answer {@see \App\Tasks\Batch\Contracts\ChecksFileNeedsInterface} with it, so Run
 * Task names a missing model on either task's tile and a run whose every file waits for one stops
 * before its first file.
 */
class ImageBasedModelNeeds
{
    /**
     * The MPEG program streams, a DVD's VOB files and their kin, whose VobSub tracks no model reads,
     * because a DVD keeps their language and colors in its IFO files.
     *
     * @var list<string>
     */
    private const array PROGRAM_STREAMS = ['vob', 'mpg', 'mpeg'];

    public function __construct(
        private readonly OcrModels $models,
        private readonly OcrModelCatalog $modelCatalog,
        private readonly StoredSubtitleTracks $storedTracks,
        private readonly LanguageUtils $languageUtils,
        private readonly LanguageMatcher $languageMatcher,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Each set of models that is not wholly installed: the English model, and the models of the
     * other languages, each with the button that installs it.
     *
     * @return list<MissingNeed>
     */
    public function missing(): array
    {
        $missing = [];
        foreach (OcrModelSet::cases() as $set) {
            if (!$this->models->setInstalled($set)) {
                $missing[] = new MissingNeed($set->value, $set === OcrModelSet::English ? "Tesseract's English model is not installed" : 'The Tesseract models of other subtitle languages are not installed', $set->installStep());
            }
        }

        return $missing;
    }

    /**
     * The files of `$paths` no image-based track of which an installed model reads, while one waits
     * for a model that is not installed, each with the key of the set it waits for. A track tagged
     * undetermined, a VobSub track of a VOB or an MPG file, and a language `$chosen` leaves out wait
     * for no model, and a file the library stores no track of is left to its run.
     *
     * @param list<string> $paths
     * @param list<MissingNeed> $missing
     * @param list<string> $chosen The languages the run reads, every language with a model when empty.
     * @return array<string, string>
     */
    public function filesWaitingFor(array $paths, array $missing, array $chosen): array
    {
        $stored = $this->storedTracks->byPaths($paths)->log($this->resultHandler, __METHOD__);
        if ($stored->isFailure()) {
            return [];
        }
        $waitedFor = array_map(static fn(MissingNeed $need): string => $need->key, $missing);
        $waiting = [];
        foreach ($stored->getValue() as $path => $tracks) {
            $wants = null;
            foreach ($tracks as $track) {
                $model = $this->modelOf($path, $track['format'], $track['language'], $chosen);
                if ($model === null) {
                    continue;
                }
                $set = $this->modelCatalog->setOf($model->code) ?? OcrModelSet::English;
                if ($this->models->isInstalled($model) || !\in_array($set->value, $waitedFor, true)) {
                    $wants = null;
                    break;
                }
                $wants ??= $set->value;
            }
            if ($wants !== null) {
                $waiting[$path] = $wants;
            }
        }

        return $waiting;
    }

    /**
     * The model a stored image-based track of the video at `$path` is read with, or null for a track
     * no model reads: text, undetermined, a VobSub track of a program stream, a language left out,
     * or a language Tabularr has no model of.
     *
     * @param list<string> $chosen
     */
    private function modelOf(string $path, string $format, string $language, array $chosen): ?OcrModel
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (!\in_array($format, ['PGS', 'VobSub', 'DVB Subtitle'], true)
            || ($format === 'VobSub' && \in_array($extension, self::PROGRAM_STREAMS, true))
            || LanguageTagChecker::isUntagged($language)) {
            return null;
        }
        $code = strtolower($this->languageUtils->normalizeToIso2($language) ?? '');
        if ($chosen !== [] && !$this->languageMatcher->matches($code, $chosen)) {
            return null;
        }

        return $this->modelCatalog->forLanguage($code);
    }
}
