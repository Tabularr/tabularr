<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\SpokenLanguage\HeardLanguage;

/**
 * Finds the language of each undetermined audio track of a file from what the library knows of
 * its title, for Set Languages of Undetermined Audio Tracks. Tabularr hears no speech, so the
 * only language it can give a track is the title's original language from TMDB, TheTVDB, Sonarr,
 * or Radarr, and that language is right only for a track that is not a dub.
 *
 * A track takes the original language when it is the one undetermined track among the file's
 * spoken tracks, which leaves out commentaries and audio descriptions, and no other spoken track
 * is already in the original language. It is confirmed when it is the file's only spoken track,
 * a media manager lists the file in the original language, because Sonarr and Radarr read the
 * language from the release's name when they import it, and nothing names another language:
 * neither the media manager, a language word or a dub word in the file name, such as GERMAN,
 * MULTI, or DUBBED, nor the track's title. Every other track is left and its report says why.
 */
final class UndeterminedLanguageFinder
{
    /**
     * The words a release name writes in capitals for the language of its audio, and the language
     * each names. Each counts only in those capitals and standing apart from other letters, so a
     * title word such as "French" or "Germany" names nothing.
     */
    private const array RELEASE_LANGUAGE_WORDS = [
        'ENGLISH' => 'en', 'FRENCH' => 'fr', 'TRUEFRENCH' => 'fr', 'VFF' => 'fr', 'VFQ' => 'fr', 'VFI' => 'fr',
        'GERMAN' => 'de', 'ITALIAN' => 'it', 'iTALiAN' => 'it', 'SPANISH' => 'es', 'CASTELLANO' => 'es',
        'LATINO' => 'es', 'DUTCH' => 'nl', 'FLEMISH' => 'nl', 'POLISH' => 'pl', 'RUSSIAN' => 'ru',
        'UKRAINIAN' => 'uk', 'JAPANESE' => 'ja', 'KOREAN' => 'ko', 'CHINESE' => 'zh', 'MANDARIN' => 'zh',
        'CANTONESE' => 'zh', 'SWEDISH' => 'sv', 'DANISH' => 'da', 'NORWEGIAN' => 'no', 'FINNISH' => 'fi',
        'PORTUGUESE' => 'pt', 'HINDI' => 'hi', 'TAMIL' => 'ta', 'TELUGU' => 'te', 'TURKISH' => 'tr',
        'CZECH' => 'cs', 'HUNGARIAN' => 'hu', 'GREEK' => 'el', 'HEBREW' => 'he', 'ARABIC' => 'ar',
        'THAI' => 'th', 'VIETNAMESE' => 'vi',
    ];

    /** Words a release name writes for audio in a language other than the original or in several. */
    private const array RELEASE_DUB_WORDS = ['DUBBED', 'DUB', 'MULTI', 'MULTi', 'DUAL', 'DUAL-AUDIO'];

    /** The names Sonarr and Radarr give a file's language when they read none. */
    private const array NO_LANGUAGE_NAMES = ['unknown', 'any', ''];

    /** The name Sonarr and Radarr give the title's own original language. */
    private const string ORIGINAL_NAME = 'original';

    public function __construct(
        private readonly TrackLanguageNormalizer $normalizer,
        private readonly LanguageUtils $languageUtils,
        private readonly TrackRoleDetector $roles,
    ) {}

    /**
     * One answer for each undetermined audio track of the file, in file order.
     *
     * @param list<string> $managerLanguages the language names a media manager lists for the file,
     *        such as "English", or an empty list when no media manager lists it
     * @param string $fileName the file's name, which holds the release's words
     * @return list<UndeterminedLanguage>
     */
    public function find(TrackFileSnapshot $file, array $managerLanguages, string $fileName): array
    {
        $audio = array_values(array_filter($file->tracks, static fn(TrackSnapshot $track): bool => $track->streamKind === StreamKind::Audio));
        usort($audio, static fn(TrackSnapshot $a, TrackSnapshot $b): int => $a->streamOrder <=> $b->streamOrder);
        $undetermined = array_values(array_filter($audio, fn(TrackSnapshot $track): bool => $this->normalizer->isMissing($track->rawLanguage)));
        if ($undetermined === []) {
            return [];
        }
        $spoken = array_values(array_filter($audio, fn(TrackSnapshot $track): bool => !$this->roles->isCommentary($track) && !$this->roles->isDescriptive($track)));
        $spokenUndetermined = array_values(array_filter($spoken, fn(TrackSnapshot $track): bool => $this->normalizer->isMissing($track->rawLanguage)));
        $original = $this->normalizer->normalize($file->originalLanguage);
        $original = $original === null || $original === 'und' ? null : $original;

        $answers = [];
        foreach ($undetermined as $track) {
            $answers[] = $this->answer($track, $original, $spoken, $spokenUndetermined, $managerLanguages, $fileName);
        }

        return $answers;
    }

    /**
     * @param list<TrackSnapshot> $spoken
     * @param list<TrackSnapshot> $spokenUndetermined
     * @param list<string> $managerLanguages
     */
    private function answer(TrackSnapshot $track, ?string $original, array $spoken, array $spokenUndetermined, array $managerLanguages, string $fileName): UndeterminedLanguage
    {
        if ($this->roles->isCommentary($track)) {
            return UndeterminedLanguage::unknown($track, 'a commentary is often in another language than the film');
        }
        if ($this->roles->isDescriptive($track)) {
            return UndeterminedLanguage::unknown($track, 'an audio description is often in another language than the film');
        }
        if ($original === null) {
            return UndeterminedLanguage::unknown($track, 'the title has no original language in the library');
        }
        if (count($spokenUndetermined) > 1) {
            return UndeterminedLanguage::unknown($track, count($spokenUndetermined) . ' audio tracks are undetermined, so Tabularr cannot tell which one is in the original language');
        }
        foreach ($spoken as $other) {
            if ($other !== $track && $this->normalizer->isOriginal($this->normalizer->normalize($other->rawLanguage) ?? '', $original)) {
                return UndeterminedLanguage::unknown($track, 'another audio track is already in the original language, so this one is in a language Tabularr cannot tell');
            }
        }

        $against = $this->namedOtherwise($track, $original, $managerLanguages, $fileName);
        if ($against !== null) {
            return UndeterminedLanguage::contradicted($track, $original, $against[0], $against[1]);
        }
        if (count($spoken) > 1) {
            return UndeterminedLanguage::unconfirmed($track, $original, 'the file has other audio tracks, so this one could be a dub');
        }
        if (!$this->managerNames($managerLanguages, $original)) {
            return UndeterminedLanguage::unconfirmed($track, $original, $managerLanguages === []
                ? 'no media manager lists the file\'s language, so nothing confirms that the track is not a dub'
                : 'the media manager reads no language from the release, so nothing confirms that the track is not a dub');
        }

        return UndeterminedLanguage::confirmed($track, $original);
    }

    /**
     * The answer for a track after the speech language model listened to it.
     *
     * A language the model heard confirms the track, the title's original language or another,
     * unless a source names a different language for it: a media manager that lists the file in
     * another language, or a language word in the file name or the track's title. The track is then
     * left, and its report names both. A dub word or MULTI names no language, so it stands against
     * the model only when the model heard the original language, which a dub would not speak. When
     * the model heard no language, the answer is the one the library gave.
     */
    public function withHeard(UndeterminedLanguage $answer, HeardLanguage $heard): UndeterminedLanguage
    {
        $language = $heard->language === null ? null : $this->normalizer->normalize($heard->language);
        if ($language === null || $language === 'und') {
            return $answer->heardNothing($heard->why !== '' ? $heard->why : 'the model named a language Tabularr does not know');
        }
        $same = fn(?string $other): bool => $other !== null && $this->normalizer->isOriginal($language, $other);
        $against = match (true) {
            $answer->managerConfirmed => $same($answer->language) ? null : 'the media manager lists the file in ' . $this->languageName((string) $answer->language),
            $answer->contradicted && $answer->named !== null => $same($answer->named) ? null : $answer->why,
            $answer->contradicted => $same($answer->language) ? $answer->why : null,
            default => null,
        };

        return $against === null ? $answer->heardAndConfirmed($language) : $answer->heardAgainst($language, $against);
    }

    /**
     * What names a language other than the original for the file or the track, with the language
     * it names, or null for a dub word that names none, or null when nothing does.
     *
     * @param list<string> $managerLanguages
     * @return array{0: string, 1: string|null}|null
     */
    private function namedOtherwise(TrackSnapshot $track, string $original, array $managerLanguages, string $fileName): ?array
    {
        foreach ($managerLanguages as $name) {
            $code = $this->managerCode($name, $original);
            if ($code !== null && !$this->normalizer->isOriginal($code, $original)) {
                return ['the media manager lists the file in ' . $this->languageName($code), $code];
            }
        }
        foreach (self::RELEASE_LANGUAGE_WORDS as $word => $code) {
            if (!$this->normalizer->isOriginal($code, $original) && self::standsApart($fileName, $word)) {
                return ['the file name says ' . $word . ', which names ' . $this->languageName($code), $code];
            }
        }
        foreach (self::RELEASE_DUB_WORDS as $word) {
            if (self::standsApart($fileName, $word)) {
                return ['the file name says ' . $word . ', which names a dub or more than one language', null];
            }
        }
        if (preg_match('/\bdub(bed)?\b/i', $track->title) === 1) {
            return ['the track\'s title says it is a dub', null];
        }
        $titled = $this->normalizer->normalize(trim($track->title));
        if (trim($track->title) !== '' && $titled !== null && !$this->normalizer->isOriginal($titled, $original)) {
            return ['the track\'s title names ' . $this->languageName($titled), $titled];
        }

        return null;
    }

    /** @param list<string> $managerLanguages */
    private function managerNames(array $managerLanguages, string $original): bool
    {
        $codes = array_values(array_filter(array_map(fn(string $name): ?string => $this->managerCode($name, $original), $managerLanguages)));

        return $codes !== [] && array_all($codes, fn(string $code): bool => $this->normalizer->isOriginal($code, $original));
    }

    /** The code of a language name a media manager lists, the original for Original, or null for none. */
    private function managerCode(string $name, string $original): ?string
    {
        $name = strtolower(trim($name));
        if (in_array($name, self::NO_LANGUAGE_NAMES, true)) {
            return null;
        }

        return $name === self::ORIGINAL_NAME ? $original : $this->normalizer->normalize($name);
    }

    private function languageName(string $code): string
    {
        return TrackLabel::language($this->languageUtils, $code);
    }

    /** Whether `$word` stands in `$name` with no letter or digit touching it, in its own capitals. */
    private static function standsApart(string $name, string $word): bool
    {
        return preg_match('/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '(?![\p{L}\p{N}])/u', $name) === 1;
    }
}
