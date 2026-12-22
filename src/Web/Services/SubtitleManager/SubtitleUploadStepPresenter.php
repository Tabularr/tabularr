<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Config\SettingsRegistry;
use App\Core\Files\FileExtension;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryService;
use App\MediaProcessing\Subtitles\Naming\SubtitleFileNamer;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;
use App\Tasks\SubtitleApply\UploadSubtitlesPreflight;
use App\Web\ValueCatalogs\CatalogEntry;
use App\Web\ValueCatalogs\LanguageCatalog;

/**
 * Builds Upload step 2 from received files and the upload task's own preflight.
 *
 * A received file whose saved name is taken uploads only once the user chose Replace or
 * Keep both. Until every taken name has a choice the Apply is held, and a file
 * left on Skip stays received rather than being launched and discarded.
 *
 * @phpstan-type UploadLeftRow array{key: string, external: bool, name: string, number: string, included: bool, chips: list<array{text: string, kind: string}>}
 * @phpstan-type UploadRow array{key: string, videoName: string, name: string, videoId: int, reason: string, targetName: string, shownName: array{stem: string, suffix: string}, language: string, type: string, converted: bool, taken: bool, conflict: string, selected: bool, keepBoth: string, lastCueMs: int, runtimeMs: int}
 * @phpstan-type UploadEntry array{received_id: string, session_key: string, source_name: string, source_size: int, source_sha256: string, video_id: int, video_path: string, target_name: string, on_conflict: string, convert_to_srt: bool}
 */
final readonly class SubtitleUploadStepPresenter
{
    /** The choices a taken name offers, as `UploadSubtitleEntry` reads them. */
    private const array CONFLICTS = ['replace', 'keep_both', 'skip'];

    /** How many file names a footer sentence lists before it counts them instead. */
    private const int NAMED_FILES = 3;

    public function __construct(
        private SubtitleInventoryService $inventory,
        private UploadSubtitlesPreflight $preflight,
        private LanguageCatalog $languages,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * @param array<string, mixed> $body
     * @return Result<array{step: array{action: string, status: string, groups: list<array{videoName: string, title: string, rows: list<UploadLeftRow>}>, refused: list<array{external: bool, label: string, reason: string}>, footerNote: string, applyCount: int, applyLabel: string, panel: array{rows: list<UploadRow>, languages: list<array{code: string, name: string}>, controls: array{language: string, type: string, conflict: string}, hasTaken: bool, applies: string, focus: UploadRow|null}, uploadPlan: array{version: int, entries: list<UploadEntry>, ask_connections_to_rescan: bool}}, videoPaths: list<string>}>
     */
    public function present(array $body, string $sessionId): Result
    {
        $received = $body['received'] ?? null;
        if (!is_array($received) || $received === [] || count($received) > SettingsRegistry::SUBTITLE_RECEIVED_MAX_FILES) {
            return Result::invalidArgumentFailure('Choose received subtitles to upload.', LogLevel::Notice);
        }

        $videoIds = [];
        foreach ($received as $raw) {
            if (!is_array($raw) || preg_match('/^[0-9a-f]{32}$/', Cast::toString($raw['id'] ?? '')) !== 1) {
                return Result::invalidArgumentFailure('A received subtitle has no valid identity.', LogLevel::Notice);
            }
            $id = Cast::toInt($raw['video_id'] ?? 0);
            if ($id > 0) {
                $videoIds[$id] = $id;
            }
        }
        $listed = $this->inventory->forVideos(array_values($videoIds))->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return $listed;
        }
        $inventory = $listed->getValue();
        $videos = [];
        foreach ($videoIds as $id) {
            $video = $inventory->video($id);
            if ($video !== null) {
                $videos[$id] = $video;
            }
        }
        $excluded = array_fill_keys(Cast::toNonEmptyStringList($body['excluded'] ?? []), true);
        $selected = array_fill_keys(Cast::toNonEmptyStringList($body['selected'] ?? []), true);
        $entries = [];
        $drafts = [];
        $refused = [];
        $groups = [];
        $seen = [];
        $destinations = [];
        $needsVideo = 0;
        $undecided = [];
        $skipped = [];
        $noLanguage = [];
        $listedKeys = $inventory->listedPathKeys();

        foreach ($received as $raw) {
            $id = Cast::toString($raw['id'] ?? '');
            $key = 'received:' . $id;
            if (isset($seen[$key])) {
                return Result::invalidArgumentFailure('A received subtitle appears twice.', LogLevel::Notice);
            }
            $seen[$key] = true;
            $name = Cast::toString($raw['name'] ?? '');
            $video = $videos[Cast::toInt($raw['video_id'] ?? 0)] ?? null;
            if ($video === null) {
                $refused[] = ['external' => true, 'label' => $name, 'reason' => 'Choose one video in step 1, then review again.'];
                $needsVideo++;
                continue;
            }
            $code = $video->episodeCode() !== '' ? $video->episodeCode() : pathinfo($video->fileName(), PATHINFO_FILENAME);
            $groups[$video->videoId] ??= ['videoName' => $code, 'title' => $video->entryTitle, 'rows' => []];
            $values = is_array($raw['values'] ?? null) ? $raw['values'] : [];
            $language = Cast::toString($values['language'] ?? '');
            $type = Cast::toString($values['type'] ?? 'full');
            if (!in_array($type, ['full', 'forced', 'sdh'], true)) {
                $type = 'full';
            }
            $extension = strtolower(FileExtension::of($name));
            $convert = SubtitleFormat::fromExtension($extension)->convertsToSrtOnUpload();
            $videoStem = pathinfo($video->path, PATHINFO_FILENAME);
            $targetName = SubtitleFileNamer::compose(
                $videoStem,
                $language,
                $type === 'forced',
                $type === 'sdh',
                Cast::toBool($raw['commentary'] ?? false),
                Cast::toBool($raw['default'] ?? false),
                $convert ? 'srt' : $extension,
            );
            $taken = isset($listedKeys[PathNormalizer::onDiskKey(dirname($video->path) . '/' . $targetName)]);
            $conflict = Cast::toString($values['on_conflict'] ?? '');
            if (!$taken || !in_array($conflict, self::CONFLICTS, true)) {
                $conflict = '';
            }
            $keepBoth = $taken ? self::keepBothName($targetName, $videoStem, dirname($video->path), $listedKeys) : $targetName;
            $groups[$video->videoId]['rows'][] = [
                'key' => $key, 'external' => true, 'name' => $name, 'number' => '',
                'included' => !isset($excluded[$key]),
                'chips' => $taken ? [self::conflictChip($conflict)] : [],
            ];
            if (isset($excluded[$key])) {
                continue;
            }

            $drafts[$key] = [
                'key' => $key, 'videoName' => $code, 'name' => $name, 'videoId' => $video->videoId,
                'reason' => Cast::toString($raw['match_reason'] ?? ''), 'targetName' => $targetName,
                'shownName' => self::shownName($conflict === 'keep_both' ? $keepBoth : $targetName, $videoStem, $video->episodeCode()),
                'language' => $language, 'type' => $type, 'converted' => $convert,
                'taken' => $taken, 'conflict' => $conflict, 'selected' => isset($selected[$key]),
                'keepBoth' => $keepBoth,
                'lastCueMs' => Cast::toInt($raw['last_cue_ms'] ?? 0),
                'runtimeMs' => (int) round(($video->runtimeSeconds ?? 0.0) * 1000),
            ];
            if ($language === '') {
                $noLanguage[] = $name;
                continue;
            }
            if ($taken && $conflict === '') {
                $undecided[] = $name;
                continue;
            }
            if ($conflict === 'skip') {
                $skipped[] = $name;
                continue;
            }
            $destination = strtolower(dirname($video->path) . '/' . $targetName);
            if (isset($destinations[$destination])) {
                $refused[] = ['external' => true, 'label' => $name, 'reason' => 'Another received subtitle has the same saved name. Change its language or type.'];
                unset($drafts[$key]);
                continue;
            }
            $destinations[$destination] = true;
            $entries[] = [
                'received_id' => $id,
                'session_key' => Cast::toString($raw['session_key'] ?? ''),
                'source_name' => $name,
                'source_size' => Cast::toInt($raw['size'] ?? 0),
                'source_sha256' => Cast::toString($raw['sha256'] ?? ''),
                'video_id' => $video->videoId,
                // The path the match was made with, or of the video that took the place of the matched one.
                'video_path' => $video->videoId === Cast::toInt($raw['video_id'] ?? 0) ? Cast::toString($raw['video_path'] ?? '') : $video->path,
                'target_name' => $targetName,
                'on_conflict' => $taken ? $conflict : 'keep_both',
                'convert_to_srt' => $convert,
            ];
        }

        $plan = [
            'version' => 1, 'entries' => $entries,
            'ask_connections_to_rescan' => Cast::toBool($body['ask_connections_to_rescan'] ?? false),
        ];
        $routing = new SubtitleApplyRouting([], []);
        if ($entries !== []) {
            $routed = $this->preflight->route($plan, $sessionId)->log($this->resultHandler, __METHOD__);
            if ($routed->isFailure()) {
                return $routed;
            }
            $routing = $routed->getValue();
        }
        $refusedKeys = array_fill_keys(array_column($routing->refused, 'key'), true);
        foreach ($routing->refused as $item) {
            $refused[] = ['external' => true, 'label' => $drafts[$item['key']]['name'] ?? $item['key'], 'reason' => $item['reason']];
        }
        foreach ($groups as $videoId => $group) {
            $groups[$videoId]['rows'] = array_values(array_filter(
                $group['rows'],
                static fn(array $row): bool => !isset($refusedKeys[$row['key']]),
            ));
            if ($groups[$videoId]['rows'] === []) {
                unset($groups[$videoId]);
            }
        }
        $rows = array_values(array_filter($drafts, static fn(array $row): bool => !isset($refusedKeys[$row['key']])));
        $acceptedKeys = $routing->routes === [] ? [] : array_fill_keys($routing->routes[0]->sourceKeys, true);
        $accepted = array_values(array_filter(
            $entries,
            static fn(array $entry): bool => isset($acceptedKeys['received:' . $entry['received_id']]),
        ));
        $held = $undecided !== [];
        $plan['entries'] = $held ? [] : $accepted;
        $count = $held ? 0 : count($accepted);
        $targets = array_values(array_filter($rows, static fn(array $row): bool => $row['selected']));
        $targets = $targets === [] ? $rows : $targets;
        $takenTargets = array_values(array_filter($targets, static fn(array $row): bool => $row['taken']));
        $focused = Cast::toString($body['focused'] ?? '');
        $focus = $drafts[$focused] ?? ($rows[0] ?? null);
        $languages = array_map(
            static fn(CatalogEntry $entry): array => ['code' => $entry->value, 'name' => $entry->label],
            $this->languages->baseLanguagesByName(),
        );
        $matched = count(array_filter($received, static fn(array $item): bool => isset($videos[Cast::toInt($item['video_id'] ?? 0)])));
        $refusedCount = count($refused) - $needsVideo;

        return Result::successWithArray([
            'step' => [
                'action' => 'upload',
                'status' => CountFormatter::withNoun($matched, 'file', 'files') . ' for ' . CountFormatter::withNoun(count($videos), 'video', 'videos')
                    . ($needsVideo > 0 ? ', ' . CountFormatter::withNoun($needsVideo, 'needs', 'need') . ' a video' : '')
                    . ($refusedCount > 0 ? ', ' . $refusedCount . ' can\'t be processed' : ''),
                'groups' => array_values($groups), 'refused' => $refused,
                'footerNote' => self::footerNote($count, $undecided, $noLanguage, $skipped, $refused !== []),
                'applyCount' => $count, 'applyLabel' => $count === 0 ? 'Upload' : 'Upload ' . CountFormatter::withNoun($count, 'file', 'files'),
                'panel' => [
                    'rows' => $rows, 'languages' => $languages,
                    'controls' => [
                        'language' => self::common(array_column($targets, 'language')),
                        'type' => self::common(array_column($targets, 'type')),
                        'conflict' => $takenTargets === [] ? '' : self::common(array_column($takenTargets, 'conflict')),
                    ],
                    'hasTaken' => $takenTargets !== [],
                    'applies' => count($targets) === count($rows) ? 'Applies to all ' . count($rows) : 'Applies to ' . count($targets) . ' selected',
                    'focus' => $focus,
                ],
                'uploadPlan' => $plan,
            ],
            'videoPaths' => array_map(static fn($video): string => $video->path, $listed->getValue()->videos),
        ], 'Upload step ready.', LogLevel::Debug);
    }

    /**
     * What the Apply does, and what holds it or leaves a file out: a taken name with no
     * choice holds the whole Apply, and a file with no language or on Skip stays received.
     *
     * @param list<string> $undecided
     * @param list<string> $noLanguage
     * @param list<string> $skipped
     */
    private static function footerNote(int $count, array $undecided, array $noLanguage, array $skipped, bool $hasRefused): string
    {
        $parts = [];
        if ($undecided !== []) {
            $parts[] = NameMark::fromStars('Choose *Replace*, *Keep Both*, or *Skip* for ') . self::names($undecided) . '.';
        } elseif ($count > 0) {
            $parts[] = NameMark::fromStars('Runs *Upload Subtitles* on ') . CountFormatter::withNoun($count, 'file', 'files') . '.';
        }
        if ($noLanguage !== []) {
            $parts[] = 'Choose a language for ' . self::names($noLanguage) . '.';
        }
        if ($skipped !== []) {
            $parts[] = count($skipped) === 1 ? 'The skipped file stays received.' : 'The ' . CountFormatter::format(count($skipped)) . ' skipped files stay received.';
        }
        if ($parts !== []) {
            return implode(' ', $parts);
        }

        return $hasRefused
            ? 'The files listed under “Can’t be processed” cannot upload until their reasons are resolved.'
            : 'Choose a video for the received files.';
    }

    /**
     * The files a footer sentence names, or their count past three.
     *
     * @param list<string> $names
     */
    private static function names(array $names): string
    {
        if (count($names) > self::NAMED_FILES) {
            return count($names) . ' files';
        }

        return ListWords::joined($names);
    }

    /**
     * The saved name as the table shows it: from the episode code on, after an ellipsis, and
     * the suffix the upload adds apart from the video's stem.
     *
     * @return array{stem: string, suffix: string}
     */
    private static function shownName(string $targetName, string $videoStem, string $code): array
    {
        if (!str_starts_with($targetName, $videoStem)) {
            return ['stem' => '', 'suffix' => $targetName];
        }
        $at = $code === '' ? false : stripos($videoStem, $code);

        return [
            'stem' => $at === false || $at === 0 ? $videoStem : '…' . substr($videoStem, $at),
            'suffix' => substr($targetName, strlen($videoStem)),
        ];
    }

    /**
     * The name Keep Both gives a taken name: its first counter the folder listing does not
     * hold, as Upload Subtitles counts.
     *
     * @param array<string, true> $listedKeys
     */
    private static function keepBothName(string $targetName, string $videoStem, string $folder, array $listedKeys): string
    {
        $counter = 1;
        do {
            $candidate = SubtitleFileNamer::numbered($targetName, $videoStem, $counter++);
        } while ($counter < 10000 && isset($listedKeys[PathNormalizer::onDiskKey($folder . '/' . $candidate)]));

        return $candidate;
    }

    /** @return array{text: string, kind: string} the left row's chip for a taken name and its choice */
    private static function conflictChip(string $conflict): array
    {
        return match ($conflict) {
            'replace' => ['text' => 'Replace', 'kind' => 'note'],
            'keep_both' => ['text' => 'Keep both', 'kind' => 'note'],
            'skip' => ['text' => 'Skipped', 'kind' => 'muted'],
            default => ['text' => 'Decide', 'kind' => 'warn'],
        };
    }

    /** @param list<string> $values */
    private static function common(array $values): string
    {
        $unique = array_values(array_unique($values));

        return count($unique) === 1 ? $unique[0] : 'mixed';
    }
}
