<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Services;

use App\Connections\Servarr\Models\ServarrQualityChoice;
use App\Connections\Servarr\Models\ServarrReleaseTarget;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Library\Release\ReleaseFacts;

/** Builds a partial file editor payload while preserving untouched revision components. */
final class ServarrReleasePayload
{
    /** @var list<string> */
    private const array REVISION_FIELDS = ['proper', 'repack', 'version', 'revision_real'];

    /** @param list<string> $changed
     * @return Result<array<string, mixed>>
     */
    public function build(ServarrReleaseTarget $target, ReleaseFacts $facts, array $changed): Result
    {
        $fields = [];
        if (in_array('release_group', $changed, true)) {
            $fields['releaseGroup'] = $facts->releaseGroup ?? '';
        }
        if ($target->context->isRadarr() && in_array('edition', $changed, true)) {
            $fields['edition'] = $facts->edition ?? '';
        }
        if (array_intersect($changed, ['quality_name', ...self::REVISION_FIELDS]) === []) {
            return Result::successWithArray($fields);
        }
        $quality = $target->file->quality;
        $revision = $quality['revision'] ?? [];
        if (!is_array($quality['quality'] ?? null) || !is_array($revision) || !is_int($revision['version'] ?? null) || !is_int($revision['real'] ?? null) || !is_bool($revision['isRepack'] ?? null)) {
            return Result::commandFailure('The current remote quality revision is invalid.');
        }
        if (in_array('quality_name', $changed, true)) {
            $choice = $target->choices[ServarrQualityChoice::keyForName($facts->qualityName ?? '')] ?? null;
            if ($choice === null) {
                return Result::invalidArgumentFailure('The selected quality is unavailable in ' . LogText::name($target->context->getConnectionName()) . '.');
            }
            $quality['quality'] = $choice->quality;
        }
        if (in_array('version', $changed, true)) {
            $version = $facts->version ?? '1';
            if (preg_match('/^v?([1-9]\d*)$/i', $version, $match) !== 1 || strlen($match[1]) > 9) {
                return Result::invalidArgumentFailure('Revision version must be a positive whole number.');
            }
            $revision['version'] = Cast::toInt($match[1]);
        }
        if (in_array('repack', $changed, true)) {
            $revision['isRepack'] = $facts->repack;
            if (!in_array('version', $changed, true)) {
                // A version of 2 or more without Repack reads as Proper, so clearing Repack alone returns to version 1.
                $keepsProper = in_array('proper', $changed, true) && $facts->proper;
                $revision['version'] = $facts->repack ? max(2, $revision['version']) : ($keepsProper ? $revision['version'] : 1);
            }
        }
        if (in_array('proper', $changed, true)) {
            if ($facts->proper) {
                if (in_array('repack', $changed, true) && $facts->repack) {
                    return Result::invalidArgumentFailure('A remote revision cannot be both Proper and Repack.');
                }
                if (in_array('version', $changed, true) && $revision['version'] < 2) {
                    return Result::invalidArgumentFailure('Proper requires a revision version of 2 or greater.');
                }
                $revision['isRepack'] = false;
                $revision['version'] = max(2, $revision['version']);
            } elseif (!$revision['isRepack'] && !in_array('version', $changed, true)) {
                $revision['version'] = 1;
            }
        }
        if (in_array('revision_real', $changed, true)) {
            if (($facts->revisionReal ?? 0) < 0) {
                return Result::invalidArgumentFailure('Real revision must be a nonnegative whole number.');
            }
            $revision['real'] = $facts->revisionReal ?? 0;
        }
        if ($revision['isRepack'] && $revision['version'] < 2) {
            return Result::invalidArgumentFailure('Repack requires a revision version of 2 or greater.');
        }
        if (in_array('proper', $changed, true) && !$facts->proper && !$revision['isRepack'] && $revision['version'] > 1) {
            return Result::invalidArgumentFailure('A revision version of 2 or greater without Repack is Proper.');
        }
        $quality['revision'] = $revision;
        $fields['quality'] = $quality;
        return Result::successWithArray($fields);
    }

    /**
     * Names the local fields whose values a payload from {@see build()} carries to the remote.
     *
     * @param list<string> $changed
     * @return list<string>
     */
    public function pushedFields(ServarrReleaseTarget $target, array $changed): array
    {
        $pushed = [];
        if (in_array('release_group', $changed, true)) {
            $pushed[] = 'release_group';
        }
        if ($target->context->isRadarr() && in_array('edition', $changed, true)) {
            $pushed[] = 'edition';
        }
        if (in_array('quality_name', $changed, true)) {
            array_push($pushed, 'quality_name', 'source', 'resolution');
        }
        if (array_intersect($changed, self::REVISION_FIELDS) !== []) {
            array_push($pushed, ...self::REVISION_FIELDS);
        }
        return $pushed;
    }

    /** Keeps dependent local revision fields consistent with a submitted remote revision.
     * @param array<string, mixed> $fields
     * @param list<string> $changed
     */
    public function normalizeRevision(ReleaseFacts $facts, array $fields, array $changed): ReleaseFacts
    {
        if (array_intersect($changed, self::REVISION_FIELDS) === []) {
            return $facts;
        }
        $quality = $fields['quality'] ?? [];
        $revision = is_array($quality) ? ($quality['revision'] ?? []) : [];
        if (!is_array($revision)) {
            return $facts;
        }
        $version = Cast::toInt($revision['version'] ?? 1);
        $repack = Cast::toBool($revision['isRepack'] ?? false);
        return $facts->withChanged(['proper' => $version > 1 && !$repack, 'repack' => $repack,
            'version' => $version > 1 ? 'v' . $version : null, 'revision_real' => Cast::toInt($revision['real'] ?? 0)]);
    }
}
