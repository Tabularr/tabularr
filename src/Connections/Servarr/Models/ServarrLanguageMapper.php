<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;

/**
 * Maps a Sonarr or Radarr file language to an ISO 639-1 code and back.
 *
 * A file language arrives as `{id, name}` and is read by its name, which the same instance
 * gave it. An edit is built from the languages the instance itself lists, because each type
 * and version numbers its own: Radarr's 26 is Hindi and Sonarr's is Arabic, and Radarr 7 adds
 * Irish as 58. An id the instance does not list breaks it. Measured on Radarr 6.3, the edit
 * answered 500 and stored the id anyway, and every movie list read answered 500 afterwards.
 */
class ServarrLanguageMapper
{
    /**
     * Codes an instance names with another code's language when it lists none of its own.
     * Sonarr 4 and 5 and Radarr 6 and 7 list Norwegian and no Bokmål or Nynorsk.
     *
     * @var array<string, string>
     */
    private const array FOLDED_CODES = ['NB' => 'NO', 'NN' => 'NO'];

    public function __construct(
        private readonly LanguageUtils $languageUtils,
    ) {}

    /** @param array<string, mixed> $language */
    public function getIso2FromArrLanguage(array $language): ?string
    {
        $name = trim(Cast::toString($language['name'] ?? ''));

        return $name === '' ? null : $this->languageUtils->getIso2FromName($name);
    }

    /**
     * @param array<int, array<string, mixed>> $languages
     * @return array<int, string>
     */
    public function getIso2FromArrLanguages(array $languages): array
    {
        $result = [];

        foreach ($languages as $language) {
            if (!is_array($language)) {
                continue;
            }

            $iso2 = $this->getIso2FromArrLanguage($language);
            if ($iso2 !== null && !in_array($iso2, $result, true)) {
                $result[] = $iso2;
            }
        }

        return $result;
    }

    /**
     * Every code the instance can name, with the code its record reads back as, in id order.
     * A folded code such as `NB` reads back as Norwegian's `NO`.
     *
     * @param array<int, string> $languageIds The instance's language names by id.
     * @return array<string, string>
     */
    public function recordedIso2(array $languageIds): array
    {
        $idsByIso2 = $this->idsByIso2($languageIds);
        $recorded = array_combine(array_keys($idsByIso2), array_keys($idsByIso2));
        foreach (self::FOLDED_CODES as $folded => $iso2) {
            if (isset($idsByIso2[$iso2]) && !isset($recorded[$folded])) {
                $recorded[$folded] = $iso2;
            }
        }

        return $recorded;
    }

    /**
     * The editor payload for these codes, in id order, with only ids the instance lists.
     *
     * A code keeps the ids the file's record already holds for it, so a file recorded as
     * Portuguese (Brazil) stays so, and otherwise takes its main language. A code the instance
     * cannot name is left out.
     *
     * @param array<int, string> $languageIds The instance's language names by id.
     * @param array<int, string> $iso2Languages
     * @param array<int, mixed> $recordLanguages The file's languages as the instance answers them, `{id, name}` each.
     * @return list<array{id: int, name: string}>
     */
    public function buildEditorLanguagesPayload(array $languageIds, array $iso2Languages, array $recordLanguages): array
    {
        $idsByIso2 = $this->idsByIso2($languageIds);
        $heldByIso2 = $this->heldIdsByIso2($languageIds, $recordLanguages);
        $ids = [];
        foreach ($iso2Languages as $code) {
            $iso2 = $this->languageUtils->normalizeToIso2($code);
            if ($iso2 !== null && !isset($idsByIso2[$iso2])) {
                $iso2 = self::FOLDED_CODES[$iso2] ?? null;
            }
            if ($iso2 === null || !isset($idsByIso2[$iso2])) {
                continue;
            }
            foreach ($heldByIso2[$iso2] ?? [$idsByIso2[$iso2]] as $id) {
                $ids[$id] = true;
            }
        }
        ksort($ids);

        return array_map(static fn(int $id): array => ['id' => $id, 'name' => $languageIds[$id]], array_keys($ids));
    }

    /**
     * Each code's main language id. The language named as the code's own name wins, so Dutch
     * wins over Flemish and Spanish over Spanish (Latino), and otherwise the lowest id does.
     * Unknown, Any and Original map to no code.
     *
     * @param array<int, string> $languageIds
     * @return array<string, int>
     */
    private function idsByIso2(array $languageIds): array
    {
        ksort($languageIds);
        $idsByIso2 = [];
        foreach ($languageIds as $id => $name) {
            $iso2 = $id > 0 ? $this->languageUtils->getIso2FromName($name) : null;
            if ($iso2 === null) {
                continue;
            }
            if (!isset($idsByIso2[$iso2]) || strcasecmp($name, $this->languageUtils->getNameFromIso2($iso2) ?? '') === 0) {
                $idsByIso2[$iso2] = $id;
            }
        }

        return $idsByIso2;
    }

    /**
     * The listed ids the record holds, by the code of the name the instance lists for each.
     *
     * @param array<int, string> $languageIds
     * @param array<int, mixed> $recordLanguages
     * @return array<string, list<int>>
     */
    private function heldIdsByIso2(array $languageIds, array $recordLanguages): array
    {
        $held = [];
        foreach ($recordLanguages as $language) {
            $id = is_array($language) && isset($language['id']) ? Cast::toInt($language['id']) : 0;
            $iso2 = $id > 0 && isset($languageIds[$id]) ? $this->languageUtils->getIso2FromName($languageIds[$id]) : null;
            if ($iso2 !== null && !in_array($id, $held[$iso2] ?? [], true)) {
                $held[$iso2][] = $id;
            }
        }

        return $held;
    }
}
