<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Connections\Servarr\Clients\ServarrReleaseProfileClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerReleaseProfileEditor;
use App\MediaManager\Models\MediaManagerReleaseProfile;
use App\MediaManager\Models\ReleaseProfileFailure;

/**
 * Reads the release profiles of Sonarr and Radarr and adds one for the titles of one tag.
 *
 * Both apps hold a profile without a tag for every title, which would stop most downloads, so a new
 * profile is sent only with a tag the app just answered by its ID, is read back, and is deleted again
 * when the app kept it without that tag. A request that ran out of time may still have added the
 * profile, so the list is read again for it before the add is called failed.
 */
final readonly class ServarrReleaseProfiles implements MediaManagerReleaseProfileEditor
{
    public function __construct(
        private ServarrContextProcessor     $contexts,
        private ServarrReleaseProfileClient $profiles,
        private ServarrTagClient            $tags,
        private ResultHandler               $resultHandler,
    ) {}

    public function types(): array
    {
        return ['radarr', 'sonarr'];
    }

    public function releaseProfiles(string $path): Result
    {
        $context = $this->contexts->create($path);
        if ($context === null) {
            return self::noConnection();
        }
        $read = $this->profiles->all($context)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        $rows = $read->getValue()['rows'];
        $labels = $this->tags->getAllTagsMap($context)['id'];
        if (array_any($rows, static fn(array $row): bool => array_any(self::tagIds($row), static fn(int $id): bool => !isset($labels[$id])))) {
            $this->tags->invalidate($context);
            $labels = $this->tags->getAllTagsMap($context)['id'];
        }
        // Without the tag list every tagged profile would read as one for another tag.
        if ($rows !== [] && !$this->tags->hasCachedTags($context)) {
            return self::failure($context, 'did not answer with its tags');
        }

        return Result::successWithArray(
            array_map(static fn(array $row): MediaManagerReleaseProfile => self::profile($row, $labels), $rows),
            'Read the release profiles.',
            LogLevel::Debug,
        );
    }

    public function addReleaseProfile(string $path, string $name, string $term, string $tag): Result
    {
        $context = $this->contexts->create($path);
        if ($context === null) {
            return self::noConnection();
        }
        $label = strtolower(trim($tag));
        $this->tags->invalidate($context);
        $tagId = $this->tags->findTagIdByLabel($context, $label);
        $held = $tagId === null ? null : $this->profiles->tagLabel($context, $tagId)->log($this->resultHandler, __METHOD__);
        if ($tagId === null || $held === null || $held->isFailure() || $held->getValue() !== $label) {
            return self::failure($context, sprintf('did not answer with the tag %s, so no release profile was added', $label));
        }
        $before = $this->profiles->all($context)->log($this->resultHandler, __METHOD__);
        if ($before->isFailure()) {
            return $before;
        }
        ['restrictions' => $restriction, 'rows' => $rows] = $before->getValue();
        // Another run may have added it since the caller read the list.
        foreach ($rows as $row) {
            if (self::terms($row) === [$term] && self::tagIds($row) === [$tagId]) {
                return Result::successWithObject(self::profile($row, [$tagId => $label]), 'The release profile is there already.', LogLevel::Debug);
            }
        }

        $sent = $this->profiles->create($context, $name, $term, $tagId, $restriction)->log($this->resultHandler, __METHOD__);
        $id = $sent->isSuccess() ? Cast::toInt($sent->getValue()['id'] ?? 0) : 0;
        if ($id < 1) {
            $id = $this->addedAnyway($context, array_map(self::id(...), $rows), $restriction ? '' : $name, $term);
        }
        if ($id < 1) {
            return $sent->isFailure() ? $sent : self::failure($context, 'answered without the release profile it was asked to add');
        }

        $kept = $this->profiles->find($context, $id, $restriction)->log($this->resultHandler, __METHOD__);
        if ($kept->isSuccess() && self::tagIds($kept->getValue()) === [$tagId]) {
            return Result::successWithObject(self::profile($kept->getValue(), [$tagId => $label]), 'Added the release profile.', LogLevel::Debug);
        }
        // The app's answer to the add showed the tag, so a read that only failed leaves a good profile.
        if ($kept->isFailure() && $sent->isSuccess() && self::tagIds($sent->getValue()) === [$tagId]) {
            return $kept;
        }

        return $this->takeBack($context, $id, $name, $restriction);
    }

    /**
     * Deletes the profile this call added, which the app kept without its tag or did not show.
     *
     * @return Result<never>
     */
    private function takeBack(ServarrContext $context, int $id, string $name, bool $restriction): Result
    {
        $deleted = $this->profiles->delete($context, $id, $restriction)->log($this->resultHandler, __METHOD__);

        return $deleted->isSuccess()
            ? self::failure($context, sprintf('kept the release profile "%s" without its tag, so Tabularr deleted that profile again', $name))->withFailureReason(ReleaseProfileFailure::KeptWithoutTag)
            : self::failure($context, sprintf('may hold the release profile "%s" without its tag, and Tabularr could not delete it', $name))->withCause($deleted)->withFailureReason(ReleaseProfileFailure::LeftWithoutTag);
    }

    /**
     * The ID of a profile with this name and term that the app did not hold before, or 0. An add
     * whose answer was lost leaves such a profile.
     *
     * @param list<int> $before
     */
    private function addedAnyway(ServarrContext $context, array $before, string $name, string $term): int
    {
        $after = $this->profiles->all($context)->log($this->resultHandler, __METHOD__);
        foreach ($after->isSuccess() ? $after->getValue()['rows'] : [] as $row) {
            if (!in_array(self::id($row), $before, true) && Cast::toString($row['name'] ?? '') === $name && self::terms($row) === [$term]) {
                return self::id($row);
            }
        }

        return 0;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string> $labels
     */
    private static function profile(array $row, array $labels): MediaManagerReleaseProfile
    {
        $named = static fn(int $id): string => $labels[$id] ?? '#' . $id;

        return new MediaManagerReleaseProfile(
            self::id($row),
            trim(Cast::toString($row['name'] ?? '')),
            Cast::toBool($row['enabled'] ?? true, true),
            self::terms($row),
            array_map($named, self::tagIds($row)),
            array_map($named, self::ids($row['excludedTags'] ?? [])),
            Cast::toInt($row['indexerId'] ?? 0) > 0 || self::ids($row['indexerIds'] ?? []) !== [],
        );
    }

    /** @param array<string, mixed> $row */
    private static function id(array $row): int
    {
        return Cast::toInt($row['id'] ?? 0);
    }

    /**
     * @param array<string, mixed> $row
     * @return list<int>
     */
    private static function tagIds(array $row): array
    {
        return self::ids($row['tags'] ?? []);
    }

    /** @return list<int> */
    private static function ids(mixed $value): array
    {
        return array_values(array_map(Cast::toInt(...), Cast::toList($value)));
    }

    /**
     * The terms of a profile, which an older app keeps as one text with commas between them.
     *
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private static function terms(array $row): array
    {
        $required = $row['required'] ?? [];

        return Cast::toNonEmptyStringList(is_string($required) ? array_map(trim(...), explode(',', $required)) : $required);
    }

    /** @return Result<never> */
    private static function noConnection(): Result
    {
        return Result::dependencyFailure('No Sonarr or Radarr connection covers the title.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<never> */
    private static function failure(ServarrContext $context, string $what): Result
    {
        return Result::commandFailure(LogText::name($context->label()) . ' ' . $what . '.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }
}
