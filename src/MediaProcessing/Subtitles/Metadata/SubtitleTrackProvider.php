<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Metadata;

use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\TempPathProvider;
use App\MediaProcessing\Metadata\MkvMergeIdentifyProblem;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;

class SubtitleTrackProvider
{
    public function __construct(
        private readonly TempPathProvider     $tempPaths,
        private readonly SubtitleTrackFactory $subtitleTrackFactory,
        private readonly TaskRunFileFactory     $taskRunFileFactory,
        private readonly LanguageMatcher $languageMatcher,
    ) {}

    /**
     * Typed subtitle-track handling, which an IDE and static analysis can both read.
     *
     * @param string $realPath
     * @param array{tracks: array<int, array{type: string, id: int, properties: array<string, string|int|bool>}>} $data
     * @param array<string, list<string|int|bool>|string|int|bool>|null $filters a list is "any of", and a scalar is compared directly
     * @return Result<SubtitleTrackCollection>
     */
    public function getTrackCollection(string $realPath, array $data, ?array $filters = null): Result
    {
        if (!isset($data['tracks'])) {
            return Result::parsingFailure(
                'mkvmerge listed no tracks: ' . (MkvMergeIdentifyProblem::of($data) ?? 'its output has no track list.'),
            );
        }

        $tracks = [];
        foreach ($data['tracks'] as $trackData) {
            if ($trackData['type'] !== 'subtitles') {
                continue;
            }

            $subtitleTrack = $this->subtitleTrackFactory->create();
            $tracks[] = $this->createTrack($realPath, $subtitleTrack, $trackData);
        }
        foreach ($tracks as $index => $track) {
            $track->setSourcePosition($index, count($tracks));
        }
        $filteredTracks = $this->filterTracks(new SubtitleTrackCollection($tracks), $filters);
        return Result::successWithObject($filteredTracks);
    }

    /** @param array{type: string, id: int, properties: array<string, string|int|bool>} $trackData */
    private function createTrack(string $realPath, SubtitleTrack $subtitleTrack, array $trackData): SubtitleTrack
    {
        // The setters populate the SubtitleTrack object.
        $p = $trackData['properties'];
        $subtitleTrack->setId($trackData['id']);
        // mkvmerge numbers every track of a Matroska file in file order, as MediaInfo's
        // StreamOrder does, so its id is the stream order a plan names.
        $subtitleTrack->setStreamOrder($trackData['id']);
        $subtitleTrack->setEncoding(Cast::toString($p['encoding'] ?? ''));
        $subtitleTrack->setCodecId(Cast::toString($p['codec_id'] ?? ''));
        $subtitleTrack->setDefault(Cast::toBool($p['default_track'] ?? false));
        $subtitleTrack->setEnabled(Cast::toBool($p['enabled_track'] ?? true));
        $subtitleTrack->setCommentary(Cast::toBool($p['flag_commentary'] ?? false));
        $subtitleTrack->setHearingImpaired(Cast::toBool($p['flag_hearing_impaired'] ?? false));
        $subtitleTrack->setOriginal(Cast::toBool($p['flag_original'] ?? false));
        $subtitleTrack->setTextDescriptions(Cast::toBool($p['flag_text_descriptions'] ?? false));
        $subtitleTrack->setVisualImpaired(Cast::toBool($p['flag_visual_impaired'] ?? false));
        $subtitleTrack->setForced(Cast::toBool($p['forced_track'] ?? false));
        $subtitleTrack->setLanguage(Cast::toString($p['language'] ?? ''));
        $subtitleTrack->setLanguageIetf(Cast::toString($p['language_ietf'] ?? ''));
        $subtitleTrack->setTitle(Cast::toString($p['track_name'] ?? ''));
        $subtitleTrack->setBps(Cast::toString($p['tag_bps'] ?? '-1')); // not reliable
        $subtitleTrack->setDuration(Cast::toString($p['tag_duration'] ?? ''));
        $subtitleTrack->setNumberOfBytes(Cast::toString($p['tag_number_of_bytes'] ?? '-1')); // not reliable
        $subtitleTrack->setNumberOfFrames(Cast::toString($p['tag_number_of_frames'] ?? '-1')); // not reliable
        $subtitleTrack->setTextSubtitles(Cast::toBool($p['text_subtitles'] ?? false));
        $subtitleTrack->setUid(Cast::toString($p['uid'] ?? ''));

        $subtitleTrack->setExtension(SubtitleFormat::resolveExtension($subtitleTrack->getCodecId()));

        $subtitlePath = $this->tempPaths->extractedTrackPath(
            $realPath,
            '_track' . $subtitleTrack->getId() . '_[' . $subtitleTrack->getLanguageTag() . '].' . $subtitleTrack->getExtension(),
        );

        $subtitleFile = $this->taskRunFileFactory->createSubtitleFile($subtitlePath);
        $subtitleTrack->setSubtitleFile($subtitleFile);
        return $subtitleTrack;
    }

    /**
     * Filter the tracks based on the provided filters.
     *
     * A `language` list goes through {@see LanguageMatcher}, so `en` keeps a track mkvmerge
     * tags `eng` and one MediaInfo tags `en-US`. Every other key compares directly.
     *
     * @param SubtitleTrackCollection $tracks
     * @param array<string, list<string|int|bool>|string|int|bool>|null $filters a list is "any of", and a scalar is compared directly
     * @return SubtitleTrackCollection
     */
    public function filterTracks(SubtitleTrackCollection $tracks, ?array $filters = null): SubtitleTrackCollection
    {
        if ($filters === null) {
            return $tracks;
        }
        // Filter keys mapped to getter methods.
        $filterToGetterMap = [
            'id'                => 'getId',
            'encoding'          => 'getEncoding',
            'codec_id'          => 'getCodecId',
            'default'           => 'isDefault',
            'enabled'           => 'isEnabled',
            'commentary'        => 'isCommentary',
            'hearing_impaired'  => 'isHearingImpaired',
            'original'          => 'isOriginal',
            'text_descriptions' => 'hasTextDescriptions',
            'visual_impaired'   => 'isVisualImpaired',
            'force'             => 'isForced',
            'language'          => 'getLanguage',
            'title'             => 'getTitle',
            'bps'               => 'getBps',
            'duration'          => 'getDuration',
            'number_of_bytes'   => 'getNumberOfBytes',
            'number_of_frames'  => 'getNumberOfFrames',
            'text_subtitles'    => 'isTextSubtitles',
            'uid'               => 'getUid',
            'ext'               => 'getExtension',
            'sub_file'          => 'getSubtitleFile',
        ];

        return $tracks->filter(function (SubtitleTrack $track) use ($filters, $filterToGetterMap): bool {
            foreach ($filters as $key => $value) {
                // The filter key has to be supported.
                if (!isset($filterToGetterMap[$key])) {
                    return false; // Unsupported filter key
                }

                if ($key === 'language' && is_array($value)) {
                    if (!$this->languageMatcher->matches($track->getLanguageTag(), array_map(Cast::toString(...), $value))) {
                        return false;
                    }
                    continue;
                }

                // The getter method for this key.
                $getter = $filterToGetterMap[$key];
                $trackValue = $track->$getter();

                // Compare the value.
                if (is_array($value)) {
                    if (!in_array($trackValue, $value, true)) {
                        return false;
                    }
                } elseif ($trackValue !== $value) {
                    return false;
                }
            }
            return true;
        });
    }

    /**
     * Whether any track matches the given filters, so a caller does not have to build or
     * inspect the collection itself.
     *
     * @param SubtitleTrackCollection $tracks
     * @param array<string, list<string|int|bool>|string|int|bool>|null $filters
     * @return bool
     */
    public function hasTracks(SubtitleTrackCollection $tracks, ?array $filters = null): bool
    {
        $tracks = $this->filterTracks($tracks, $filters);
        return !$tracks->isEmpty();
    }
}
