<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Issues;

use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;

/** Finds competing choices using language, role, and known audio channel evidence. */
final class TrackSelectionGroups
{
    public function __construct(private readonly TrackLanguageNormalizer $languages, private readonly TrackRoleDetector $roles) {}

    public function language(TrackSnapshot $track): ?string
    {
        return $this->languages->comparisonTag($track->rawLanguage !== '' ? $track->rawLanguage : $track->language);
    }

    /**
     * @param list<TrackSnapshot> $tracks
     * @return list<list<TrackSnapshot>>
     */
    public function defaults(array $tracks): array
    {
        $groups = [];
        foreach ($tracks as $track) {
            if ($track->flag('enabled') !== TrackFlagState::KnownTrue || $track->flag('default') !== TrackFlagState::KnownTrue) {
                continue;
            }
            if ($track->streamKind === StreamKind::Video) {
                $groups['video'][] = $track;
                continue;
            }
            $language = $this->language($track);
            if ($language === null) {
                continue;
            }
            $key = $track->streamKind->value . ':' . $language . ':' . $this->roles->selectionSignature($track);
            if ($track->streamKind === StreamKind::Audio && !$this->roles->isCommentary($track) && !$this->roles->isDescriptive($track)) {
                if ($track->channels === null || $track->channels < 1) {
                    continue;
                }
                $key .= ':' . $track->channels;
            }
            $groups[$key][] = $track;
        }
        $result = [];
        foreach ($groups as $group) {
            if (count($group) < 2) {
                continue;
            }
            $layouts = [];
            foreach ($group as $track) {
                $layout = strtolower(trim((string) preg_replace('/\s+/', ' ', $track->channelLayout)));
                $layouts[$layout][] = $track;
            }
            if ($group[0]->streamKind !== StreamKind::Audio || $this->roles->selectionSignature($group[0]) !== 'regular' || count($layouts) === 1) {
                $result[] = $group;
                continue;
            }
            $unspecified = $layouts[''] ?? [];
            unset($layouts['']);
            foreach ($layouts as $layoutGroup) {
                $comparable = [...$layoutGroup, ...$unspecified];
                if (count($comparable) > 1) {
                    $result[] = $comparable;
                }
            }
        }
        return $result;
    }
}
