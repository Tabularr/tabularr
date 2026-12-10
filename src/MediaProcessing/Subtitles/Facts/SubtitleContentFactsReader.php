<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

use App\Config\Config;
use App\Core\Models\ReaderMessage;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagChecker;
use App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector;
use App\MediaProcessing\Subtitles\Cleaning\CleanPreview;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleRegexProfile;
use App\MediaProcessing\Subtitles\Cues\CueList;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Fixing\SubFixerTaskOptionsMapper;

/**
 * Works out the {@see SubtitleContentFacts} of one subtitle's bytes, which is the one place the
 * New Subtitles page's facts read a subtitle.
 *
 * The cleaner runs as the Fix tasks run it at their defaults, which keep every credit of the
 * people or the company that made the subtitle, so Ads found counts advertisements alone and a
 * subtitle from a disc or a streaming service, which credits its makers, raises no alert. It runs
 * a second time as Clean Subtitle Files runs at its defaults, and the cues only that run removes
 * are the subtitle's credits, which the cleaner's sentence names. Both runs cover every language
 * and are never given the file's name, because the facts are kept by the content hash alone and a
 * cleaner gated on the language in the file's name would give one content two counts.
 *
 * The checks that Fix Subtitles answers, such as lines longer than the wrap length, are counted by
 * {@see SubtitleFixChecks} in the same read, so a subtitle is read once when it arrives and never
 * while the page draws. The fixer repairs letters that a scan of English text misread only in a
 * subtitle whose name claims English or no language. The facts know no name, so the reader gives
 * the checks the language the detector names, and a correct subtitle in Italian or Polish, which
 * write "i" as a word, raises no text error. The checks take the language even when the detector
 * is not sure of it, because Croatian and Serbian read too alike to tell apart and neither is
 * English, and a text too short to name one counts as one whose name claims no language, through
 * {@see \App\MediaProcessing\Subtitles\Analysis\Language\LanguageDetection::nameableLanguage()},
 * which Fix Subtitle Files reads a nameless subtitle with too.
 *
 * The language of the cues' text is read as the task that checks subtitle languages reads it,
 * through {@see LanguageTagChecker::cueText()} and the same {@see TextLanguageDetector}, so the
 * page compares it with the subtitle's tag under the task's own rule when it draws the row.
 */
final readonly class SubtitleContentFactsReader
{
    /** Raise this when what the facts hold or how they are worked out changes, so every kept answer is read again. */
    public const int VERSION = 11;

    /** The formats the cleaner works on, by the extension the clean preview takes. */
    private const array CLEANED_AS = ['srt' => 'srt', 'ass' => 'ass', 'ssa' => 'ass'];

    private string $rulesKey;

    public function __construct(
        private CueListLoader $cueLoader,
        private CleanPreview $cleanPreview,
        private TextLanguageDetector $languages,
        private SubtitleFixChecks $fixChecks,
        Config $config,
    ) {
        $patterns = @sha1_file($config->getAppDir() . '/' . SubtitleRegexProfile::SHIPPED);
        $this->rulesKey = self::VERSION . ':' . substr($patterns === false ? 'none' : $patterns, 0, 16);
    }

    /**
     * The key a kept answer must carry to be current: this version and the cleaner's shipped
     * patterns, so an update that changes the patterns has every subtitle read again.
     */
    public function rulesKey(): string
    {
        return $this->rulesKey;
    }

    /**
     * Reads the facts of a subtitle's bytes. It never fails: a subtitle whose cues cannot be read
     * gets facts that say why, because that answer belongs to the content as much as a count.
     *
     * @param string $extension the subtitle's format as its file names it, such as `srt`
     */
    public function read(string $text, string $extension): SubtitleContentFacts
    {
        $extension = strtolower(ltrim($extension, '.'));
        if (!CueListLoader::canRead($extension)) {
            return new SubtitleContentFacts(
                0,
                null,
                null,
                null,
                'The cleaner works on SRT and ASS subtitles, so it was not run on this subtitle.',
                'Tabularr reads the cues of SRT, ASS, SSA, and WebVTT subtitles, and this subtitle is a .' . $extension . ' file.',
            );
        }

        $loaded = $this->cueLoader->fromText($text, $extension);
        if ($loaded->isFailure()) {
            $reason = ReaderMessage::of($loaded);

            return new SubtitleContentFacts(0, null, null, null, 'The cleaner could not read this subtitle.', self::sentence($reason));
        }
        /** @var CueList $cues */
        $cues = $loaded->getValue();
        [$removals, $note, $findings, $corrected, $removed] = $this->cleanCount($text, $extension);
        $language = $this->languages->detect(LanguageTagChecker::cueText($cues));

        return new SubtitleContentFacts(
            $cues->count(),
            $cues->firstStartMs(),
            $cues->lastEndMs(),
            $removals,
            $note,
            '',
            $language,
            [...$findings, ...$this->fixChecks->findings($text, $extension, $corrected, $removed, $language->nameableLanguage())],
        );
    }

    /**
     * How many cues the cleaner would remove as advertisements, or null with the sentence that
     * says why it cannot tell, the findings of {@see SubtitleContentCheck::Ads} and
     * {@see SubtitleContentCheck::Credits}, each with the first of its cues as an example, the
     * text of each kept cue that the text corrections change, by {@see SubtitleFixChecks::cueKey()},
     * and the keys of every cue Clean would remove, credits included.
     *
     * @return array{?int, string, list<SubtitleContentFinding>, array<string, string>, array<string, true>}
     */
    private function cleanCount(string $text, string $extension): array
    {
        $cleanedAs = self::CLEANED_AS[$extension] ?? null;
        if ($cleanedAs === null) {
            return [null, 'The cleaner works on SRT and ASS subtitles, so it was not run on this WebVTT subtitle.', [], [], []];
        }
        $name = 'subtitle.' . $cleanedAs;
        $ads = $this->cleanPreview->fromText($text, $name, SubtitleCleaningOptions::fromValues([...SubFixerTaskOptionsMapper::CLEANING_DEFAULTS, SubFixerTaskOptionsMapper::CLEANING_LANGUAGES_OPTION => []]));
        $all = $ads->isFailure() ? $ads : $this->cleanPreview->fromText($text, $name, new SubtitleCleaningOptions(languages: []));
        if ($ads->isFailure() || $all->isFailure()) {
            return [null, 'The cleaner could not run on this subtitle. ' . self::sentence(ReaderMessage::of($ads->isFailure() ? $ads : $all)), [], [], []];
        }
        [$adCues, $corrected] = self::removedAndCorrected($ads->getValue());
        [$allCues] = self::removedAndCorrected($all->getValue());
        $creditCues = array_diff_key($allCues, $adCues);
        $findings = [];
        if ($adCues !== []) {
            $findings[] = SubtitleContentFinding::of(SubtitleContentCheck::Ads, count($adCues), (string) array_first($adCues));
        }
        if ($creditCues !== []) {
            $findings[] = SubtitleContentFinding::of(SubtitleContentCheck::Credits, count($creditCues), (string) array_first($creditCues));
        }

        return [count($adCues), '', $findings, $corrected, array_fill_keys(array_keys($allCues), true)];
    }

    /**
     * The text of each cue one run of the cleaner would remove, and of each kept cue its text
     * corrections change, both by {@see SubtitleFixChecks::cueKey()} in the subtitle's order.
     *
     * @param array{before: CueList, changes: list<array{kind: string, originalIndex: int, corrected: string}>} $data
     * @return array{array<string, string>, array<string, string>}
     */
    private static function removedAndCorrected(array $data): array
    {
        $byIndex = [];
        foreach ($data['before']->cues as $cue) {
            $byIndex[$cue->index] ??= $cue;
        }
        $removed = [];
        $corrected = [];
        foreach ($data['changes'] as $change) {
            $cue = $byIndex[$change['originalIndex']] ?? null;
            if ($cue === null) {
                continue;
            }
            // A trimmed cue keeps its dialogue but holds an ad line, which Ads found counts.
            if ($change['kind'] === 'removed' || $change['kind'] === 'trimmed') {
                $removed[SubtitleFixChecks::cueKey($cue->startMs, $cue->endMs)] ??= $cue->text;
            } elseif ($change['corrected'] !== '') {
                $corrected[SubtitleFixChecks::cueKey($cue->startMs, $cue->endMs)] ??= $cue->text;
            }
        }

        return [$removed, $corrected];
    }

    private static function sentence(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            return 'Tabularr gave no reason.';
        }

        return preg_match('/[.!?]$/', $text) === 1 ? $text : $text . '.';
    }
}
