<?php

declare(strict_types=1);

namespace App\Connections\Servarr\FileRecords;

use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\Cast;
use App\MediaManager\FileRecords\FileRecordDetails;
use App\MediaManager\FileRecords\ManagedFileRecord;
use App\MediaManager\FileRecords\OwedFileRecord;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaManager\FileRecords\TitleFileRecords;

/**
 * Works out the record each renamed file of a title is to have, from what the media manager recorded for it
 * before the rename, what it has at the file's path now, and what the new file name states.
 *
 * The record at the path is one of three. The file's own, because the media manager renamed it itself, is
 * right. The one of the file that had the path before is for that file, so nothing of it is taken. A new one,
 * which a library scan made from the new name, is right about what the name states and a guess for the rest.
 */
class FileRecordPlanner
{
    public function __construct(
        private readonly ServarrNameReader $names,
        private readonly ServarrFileRecordLists $lists,
    ) {}

    /**
     * The plans of the files whose records are to change or may have to, without a file whose record a person
     * or the media manager changed since the rename.
     *
     * @param array<string, mixed> $item The series or the movie as the media manager answers it.
     * @param list<array<string, mixed>> $entries Its episodes, or the tracks of an album.
     * @param non-empty-list<OwedFileRecord> $files
     * @return Result<list<FileRecordPlan>>
     */
    public function plan(ServarrContext $context, int $titleId, array $item, TitleFileRecords $records, array $entries, array $files): Result
    {
        $this->lists->forget();
        $self = ProcessIdentity::current();
        $owners = [];
        foreach ($files as $file) {
            $owners[$file->own->id ?? $file->known['id'] ?? 0] = true;
        }
        unset($owners[0]);
        $places = [];
        $plans = [];
        $ours = [];
        $stays = [];
        foreach ($files as $file) {
            $own = $file->own ?? $this->ownOf($context, $file);
            $record = $records->at($file->newPath, $own->id ?? 0);
            $isLate = $file->isLate($self);
            $isMain = $context->isRadarr() && !$isLate && $own?->isMain === true && $file->itemId === $titleId;
            if ($own === null) {
                $guessed = $record !== null && $context->isRadarr() && $record->id === $file->former?->id && isset($owners[$record->id]);
                if ($guessed) {
                    $details = $this->guessedOf($context, basename($file->newPath), $record);
                    if ($details->isFailure()) {
                        return $details;
                    }
                    $places[] = ['wanted' => $record->on, 'own' => [], 'now' => $record->on];
                    $plans[] = new FileRecordPlan($file->newPath, $record, $details->getValue());
                }
                continue;
            }
            if ($record?->id === $own->id) {
                if ($isMain && !$record->isMain) {
                    $places[] = ['wanted' => $record->on, 'own' => $own->on, 'now' => $record->on];
                    $plans[] = new FileRecordPlan($file->newPath, $record, $record->details, isMain: true);
                }
                continue;
            }
            $isFormer = $record !== null && ($file->former !== null ? $record->id === $file->former->id : isset($owners[$record->id]));
            $isReread = $context->isLidarr() && $file->former !== null && $record?->isRereadOf($file->former) === true;
            if ($record !== null && ($isFormer ? $file->former !== null && !$isReread && !$record->isSameAs($file->former) : $file->isChanged)) {
                $stays[$record->id] = true;
                continue;
            }
            $read = $isFormer ? null : $record;
            $held = $file->itemId === $titleId && $file->connectionId === $records->connectionId ? $own->on : [];
            $isLate = $read !== null && $isLate;
            $wanted = $this->wantedOn($context, $titleId, $entries, $file, $held, $read, $isLate);
            if ($wanted->isFailure()) {
                return $wanted;
            }
            if ($wanted->isNoOp()) {
                $stays[$record->id ?? 0] = true;
                continue;
            }
            $on = $wanted->getValue();
            $titles = self::titlesOf($item, $entries, [...$held, ...$record->on ?? [], ...$on]);
            // An undo gives back the record the file had before the rename it undoes, while its record is still the
            // one that rename left, and a record a person or the media manager changed since stays as any other does.
            $details = $file->undoes !== null && $own->details->isSameAs($file->undoes->after)
                ? $this->undoneOf($context, basename($file->newPath), $titles, $file->undoes->before, $read, ($read ?? $own)->audioLanguages, $isLate)
                : $this->detailsOf($context, basename($file->newPath), $titles, $own->details, $read, ($read ?? $own)->audioLanguages, $isLate);
            if ($details->isFailure()) {
                return $details;
            }
            $places[] = ['wanted' => $on, 'own' => $held, 'now' => $record->on ?? []];
            $plans[] = new FileRecordPlan($file->newPath, $record, $details->getValue(), isMain: $isMain);
            $ours += [$own->id => true, $record->id ?? 0 => true];
        }
        $others = [];
        foreach ($records->all() as $record) {
            $others += isset($ours[$record->id]) && !isset($stays[$record->id]) ? [] : array_fill_keys($record->on, true);
        }
        // Every file of a movie is on the movie in Radarr, so only the others have to be kept apart.
        $on = $context->isRadarr() ? array_map(static fn(): array => [$titleId], $places) : FileRecordPlaces::of($places, $others);
        foreach ($plans as $index => $plan) {
            $plans[$index] = new FileRecordPlan($plan->path, $plan->record, $plan->details, $on[$index], $plan->isMain);
        }

        return Result::successWithArray($plans, count($plans) . ' files are to have their records again.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What the file is to be on: for a name that was made from the media manager's answer, what it had the file
     * on before, and for any other, what the name numbers, or else what it was on before. It is a no-op for a
     * file that something else than a library scan put elsewhere since the rename.
     *
     * @param list<array<string, mixed>> $entries
     * @param list<int> $held
     * @param ManagedFileRecord|null $read The record that a library scan made from the new name, or null.
     * @return Result<list<int>>
     */
    private function wantedOn(ServarrContext $context, int $titleId, array $entries, OwedFileRecord $file, array $held, ?ManagedFileRecord $read, bool $isLate): Result
    {
        $category = LogCategory::forClass(self::class);
        $keeps = $file->place === RenamedFilePlace::Held && $held !== [];
        $named = $read->on ?? [];
        if ($context->isSonarr() && ($read === null ? !$keeps : $isLate && $keeps && $read->on !== $held)) {
            $numbered = $this->names->episodes($context, $titleId, basename($file->newPath), $entries);
            if ($numbered->isFailure()) {
                return $numbered;
            }
            if ($read !== null && $numbered->getValue() !== $read->on) {
                return Result::noOp('The file was put on another episode since.', LogLevel::Debug)->withCategory($category);
            }
            $named = $numbered->getValue();
        }

        return Result::successWithArray($keeps || $named === [] ? $held : $named, 'The place of the file is known.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * What Tabularr last read of the record of a file whose media manager did not answer before the rename and
     * says nothing of the record now. It names no episode.
     */
    private function ownOf(ServarrContext $context, OwedFileRecord $file): ?ManagedFileRecord
    {
        $known = $file->known;
        if ($known === null) {
            return null;
        }

        return new ManagedFileRecord($known['id'], [], new FileRecordDetails(
            ['quality' => $this->lists->qualityNamed($context, $known['quality']) ?? [], 'revision' => []],
            $this->lists->languagesNamed($context, $known['languages']),
            $known['release_group'],
            $known['edition'],
        ));
    }

    /**
     * The details the file is to have.
     *
     * @param list<string> $titles
     * @param ManagedFileRecord|null $read The record that a library scan made from the new name, or null.
     * @param string $audio The languages of the file's audio tracks, as the media manager lists them.
     * @return Result<FileRecordDetails>
     */
    private function detailsOf(ServarrContext $context, string $name, array $titles, FileRecordDetails $own, ?ManagedFileRecord $read, string $audio, bool $isLate): Result
    {
        $stated = new ServarrNameReading();
        // Lidarr reads the quality from the audio and never from the name, and a record that has the file's own
        // quality and languages needs no look at the name for them.
        $isTitled = $read !== null && self::isFromTitle($read->details, $own, $titles);
        $asks = !$context->isLidarr() && ($read === null || $isTitled || $read->details->qualityId() !== $own->qualityId() || $read->details->languageIds() !== $own->languageIds());
        if ($asks) {
            $answer = $this->names->details($context, $name, $titles);
            if ($answer->isFailure()) {
                return $answer;
            }
            $stated = $answer->getValue();
        }
        $spoken = $read === null && $stated->languages !== null ? $this->lists->languagesSpoken($context, $audio) : [];
        $seen = $read?->details;
        if ($isTitled && $asks) {
            // What the record took from a title is not stated, unless the rest of the name states it too.
            $seen = $seen?->with([
                'quality'      => ['revision' => $stated->revision] + $seen->quality,
                'releaseGroup' => $stated->releaseGroup === '' ? '' : $seen->releaseGroup,
                'edition'      => $stated->edition === '' ? '' : $seen->edition,
            ]);
        }
        $details = FileRecordMerge::of($own, $seen, $stated, $spoken, fn(string $source, int $resolution): ?array => $this->lists->qualityOf($context, $source, $resolution));
        if ($asks && $isLate && $read !== null) {
            $changed = $this->changedSince($context, $name, $stated, $read, $audio);
            if ($changed->isFailure()) {
                return $changed;
            }
            $details = $details->with($changed->getValue());
        }

        return Result::successWithObject($details, 'The details of the file are known.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The details a file that an undo renamed is to have: the ones it had before the rename the undo takes back,
     * whatever its earlier file name states, and what a person changed since the undo where a library scan made
     * the record anew.
     *
     * @param list<string> $titles
     * @param ManagedFileRecord|null $read The record that a library scan made from the earlier file name, or null.
     * @return Result<FileRecordDetails>
     */
    private function undoneOf(ServarrContext $context, string $name, array $titles, FileRecordDetails $before, ?ManagedFileRecord $read, string $audio, bool $isLate): Result
    {
        if ($context->isLidarr() || !$isLate || $read === null) {
            return Result::successWithObject($before, 'The details the file had before the rename are known.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $stated = $this->names->details($context, $name, $titles);
        if ($stated->isFailure()) {
            return $stated;
        }
        $changed = $this->changedSince($context, $name, $stated->getValue(), $read, $audio);

        return $changed->isFailure() ? $changed : Result::successWithObject($before->with($changed->getValue()), 'The details the file had before the rename are known.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether the record can have its release group, its edition, or its revision from a title in the name, as
     * Sonarr reads the group "Man" from "Spider-Man" and a second release from "A Proper Burial".
     *
     * @param list<string> $titles
     */
    private static function isFromTitle(FileRecordDetails $read, FileRecordDetails $own, array $titles): bool
    {
        $letters = static fn(string $text): string => mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $text));
        $words = array_filter([
            $read->releaseGroup === $own->releaseGroup ? '' : $letters($read->releaseGroup),
            $read->edition === $own->edition ? '' : $letters($read->edition),
        ], static fn(string $word): bool => $word !== '');
        $hasRevision = $read->hasRevision() && $read->revision() !== $own->revision();

        return array_any($titles, static fn(string $title): bool => array_any($words, static fn(string $word): bool => str_contains($letters($title), $word))
            || ($hasRevision && preg_match('/(?<!\p{L})(?:proper|repack|rerip|real|v\d)(?!\p{L})/iu', $title) === 1));
    }

    /**
     * The details Radarr would give a file that it had no record of, which took the path of one that it had: the
     * quality of the name and of the file's resolution, the languages of the audio tracks, and nothing else.
     *
     * @return Result<FileRecordDetails>
     */
    private function guessedOf(ServarrContext $context, string $name, ManagedFileRecord $record): Result
    {
        $assumed = $this->names->assumed($context, $name);
        if ($assumed->isFailure()) {
            return $assumed;
        }
        $details = $assumed->getValue();
        $spoken = $this->lists->languagesSpoken($context, $record->audioLanguages);

        return Result::successWithObject($details->with(['languages' => $spoken !== [] ? $spoken : $details->languages]), 'The details of the file are guessed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The quality and the languages of a new record that no library scan gave it, so a person did since the
     * rename. A scan gives a name that states no quality the one it assumes for the file's extension, at the
     * resolution of the file's picture, and takes the languages from the audio tracks.
     *
     * @return Result<array<string, mixed>>
     */
    private function changedSince(ServarrContext $context, string $name, ServarrNameReading $stated, ManagedFileRecord $read, string $audio): Result
    {
        $assumed = $this->names->assumed($context, $name);
        if ($assumed->isFailure()) {
            return $assumed;
        }
        $quality = $read->details->qualityItself();
        $guess = $assumed->getValue()->qualityItself();
        $isGuess = $quality === $guess || (Cast::toString($quality['source'] ?? '') === Cast::toString($guess['source'] ?? '')
            && ($read->resolution === 0 || Cast::toInt($quality['resolution'] ?? 0) === $read->resolution));
        $changed = $stated->quality === null && !$isGuess ? ['quality' => $read->details->quality] : [];
        $spoken = new FileRecordDetails(languages: $stated->languages === null ? $this->lists->languagesSpoken($context, $audio) : []);
        if ($spoken->languages !== [] && $spoken->languageIds() !== $read->details->languageIds()) {
            $changed['languages'] = $read->details->languages;
        }

        return Result::successWithArray($changed, 'What was changed since is known.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The titles a file name of the title can hold, the series' or the movie's own first.
     *
     * @param array<string, mixed> $item
     * @param list<array<string, mixed>> $entries
     * @param list<int> $on
     * @return non-empty-list<string>
     */
    private static function titlesOf(array $item, array $entries, array $on): array
    {
        $title = Cast::toString($item['title'] ?? '');
        $others = [(string) preg_replace('/\s*\((?:19|20)\d{2}\)$/', '', $title), Cast::toString($item['originalTitle'] ?? '')];
        foreach (is_array($item['alternateTitles'] ?? null) ? $item['alternateTitles'] : [] as $other) {
            $others[] = is_array($other) ? Cast::toString($other['title'] ?? '') : '';
        }
        foreach ($entries as $entry) {
            if (in_array(Cast::toInt($entry['id'] ?? 0), $on, true)) {
                $others[] = Cast::toString($entry['title'] ?? '');
            }
        }
        $others = array_values(array_unique(array_filter($others, static fn(string $other): bool => $other !== '' && $other !== $title)));
        // A longer title goes first, so one that begins with another is taken out whole.
        usort($others, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

        return [$title, ...$others];
    }
}
