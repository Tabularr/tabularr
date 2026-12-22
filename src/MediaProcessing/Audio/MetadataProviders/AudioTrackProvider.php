<?php

declare(strict_types=1);

namespace App\MediaProcessing\Audio\MetadataProviders;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\TempPathProvider;
use App\MediaProcessing\Audio\Factories\AudioTrackFactory;
use App\MediaProcessing\Audio\Models\AudioTrack;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use DI\DependencyException;
use DI\NotFoundException;

class AudioTrackProvider
{
    public function __construct(
        private readonly TempPathProvider  $tempPaths,
        private readonly LoggerInterface   $logger,
        private readonly AudioTrackFactory $audioTrackFactory,
        private readonly TaskRunFileFactory  $taskRunFileFactory,
    ) {}

    /**
     * Get audio tracks from the MKV file using mkvmerge metadata.
     *
     * @param string $realPath Absolute path to the MKV file
     * @param array{tracks: array<int, array{type: string, id: int, codec?: string, codec_id?: string, properties: array<string, string|int|bool>}>} $data mkvmerge JSON metadata
     * @param array<string, mixed>|null $filters Optional filters, such as ['delay' => true]
     * @return Result<array<int, AudioTrack>> Array of AudioTrack objects
     */
    public function getTracks(string $realPath, array $data, ?array $filters = null): Result
    {
        if (!isset($data['tracks']) || !is_array($data['tracks'])) {
            return Result::invalidMetadataFailure('No tracks found in mkvmerge metadata.');
        }

        $tracks = [];
        foreach ($data['tracks'] as $trackData) {
            if ($trackData['type'] !== 'audio') {
                continue;
            }

            try {
                $audioTrack = $this->audioTrackFactory->create();
            } catch (DependencyException|NotFoundException $e) {
                return Result::dependencyFailure('Create AudioTrack object failed: ' . $e->getMessage());
            }
            $createResult = $this->createTrack($realPath, $audioTrack, $trackData);
            if ($createResult->isFailure()) {
                return Result::commandFailure($createResult->getMessage())->withCause($createResult);
            }
            $tracks[] = $createResult->getValue();
        }

        /** @var array<int, AudioTrack> $tracks */
        /** @var array<int, AudioTrack> $tracks */
        $tracks = $this->filterTracks($tracks, $filters);
        /** @var array<int, AudioTrack> $result */
        $result = $tracks;
        /** @var Result<array<int, AudioTrack>> $getTracksResult */
        $getTracksResult = Result::successWithArray($result);
        return $getTracksResult;
    }

    /**
     * Create an AudioTrack from mkvmerge track data.
     *
     * @param string $realPath
     * @param AudioTrack $audioTrack
     * @param array{type: string, id: int, codec?: string, codec_id?: string, properties: array<string, string|int|bool>} $trackData mkvmerge track data
     * @return Result<AudioTrack>
     */
    private function createTrack(string $realPath, AudioTrack $audioTrack, array $trackData): Result
    {
        $properties = $trackData['properties'] ?? [];

        // Track id, which mkvmerge numbers from 0.
        $trackId = Cast::toInt($trackData['id'] ?? -1, -1);
        if ($trackId < 0) {
            $this->logger->warning('Invalid track ID in mkvmerge metadata: ' . Json::encodeDisplayValue($trackData));
            return Result::invalidMetadataFailure('Invalid track ID.');
        }
        $audioTrack->setId($trackId);

        // Codec, such as "AAC" or "E-AC-3".
        $codec = Cast::toString($trackData['codec'] ?? 'Unknown');
        $audioTrack->setCodec($codec);

        // Codec ID
        $codecId = Cast::toString($trackData['codec_id'] ?? 'Unknown');
        $audioTrack->setCodecId($codecId);

        // Bitrate, from tag_bps, in bits per second.
        $bitrate = Cast::toString($properties['tag_bps'] ?? '');
        $audioTrack->setBitrate($bitrate);

        // Channels
        $channels = Cast::toString($properties['audio_channels'] ?? '');
        $audioTrack->setChannels($channels);

        // Language, read from language_ietf.
        $language = Cast::toString($properties['language_ietf'] ?? $properties['language'] ?? '');
        $audioTrack->setLanguage($language);

        // Title
        $title = Cast::toString($properties['track_name'] ?? '');
        $audioTrack->setTitle($title);

        // Default and Forced flags
        $audioTrack->setDefault(Cast::toBool($properties['default_track'] ?? false));
        $audioTrack->setForced(Cast::toBool($properties['forced_track'] ?? false));
        // The role flags, which the embed writes back, so a commentary stays a commentary.
        $audioTrack->setEnabled(Cast::toBool($properties['enabled_track'] ?? true, true));
        $audioTrack->setCommentary(Cast::toBool($properties['flag_commentary'] ?? false));
        $audioTrack->setHearingImpaired(Cast::toBool($properties['flag_hearing_impaired'] ?? false));
        $audioTrack->setVisualImpaired(Cast::toBool($properties['flag_visual_impaired'] ?? false));
        $audioTrack->setTextDescriptions(Cast::toBool($properties['flag_text_descriptions'] ?? false));
        $audioTrack->setOriginal(isset($properties['flag_original']) ? Cast::toBool($properties['flag_original']) : null);

        // Delay, from minimum_timestamp in nanoseconds, converted to seconds.
        $delay = Cast::toFloat($properties['minimum_timestamp'] ?? 0) / 1_000_000_000;
        $audioTrack->setDelay($delay);

        // Set file extension based on codec
        $extension = $this->getCodecExtension($audioTrack->getCodec());
        $audioTrack->setExtension($extension);

        // Generate audio file path
        $audioPath = $this->tempPaths->extractedTrackPath(
            $realPath,
            '_audio_track' . $audioTrack->getId() . '_[' . ($language ?: 'und') . '].' . $extension,
        );

        // The FFmpeg encoder that pads the track, or empty for a codec the map does not
        // know. Only a delayed track needs one, so the task decides whether that fails.
        $audioTrack->setEncoder($this->getEncoder($audioTrack->getCodec()) ?? '');

        // Create AudioFile
        try {
            $audioFile = $this->taskRunFileFactory->createAudioFile($audioPath);
        } catch (DependencyException|NotFoundException $e) {
            return Result::dependencyFailure('Create AudioFile object failed: ' . $e->getMessage());
        }
        $audioTrack->setAudioFile($audioFile);


        $this->logger->verbose([
            'Created audio track: ID=#' . $audioTrack->getId()
            . ', Codec=' . $audioTrack->getCodec()
            . ', Language=' . $language
            . ', Delay=' . $delay . 's'
            . ', Channels=' . $channels
            . ', Bitrate=' . $bitrate
            . ', Title=' . $title
            . ', Default=' . ($audioTrack->isDefault() ? 'yes' : 'no')
            . ', Forced=' . ($audioTrack->isForced() ? 'yes' : 'no')
            . ', File=' . $audioPath
            . ', Encoder=' . $audioTrack->getEncoder(),
        ]);

        return Result::successWithObject($audioTrack);
    }

    /**
     * Map codec to file extension.
     *
     * @param string $codec
     * @return string
     */
    private function getCodecExtension(string $codec): string
    {
        $codecMap = [
            'AAC'                          => 'aac',
            'MP1'                          => 'mp1',
            'A_MPEG/L1'                    => 'mp1',
            'MP2'                          => 'mp2',
            'MP3'                          => 'mp3',
            'AC-3'                         => 'ac3',
            'AC-3 DOLBY SURROUND EX'       => 'ac3',
            'DTS'                          => 'dts',
            'DTS-HD'                       => 'dts',
            'DTS-HD MASTER AUDIO'          => 'dts',
            'DTS-HD HIGH RESOLUTION AUDIO' => 'dts',
            'DTS-ES'                       => 'dts',
            'DTS EXPRESS'                  => 'dts',
            'DTS 96/24'                    => 'dts',
            'FLAC'                         => 'flac',
            'OPUS'                         => 'opus',
            'E-AC-3 JOC'                   => 'eac3',
            'E-AC-3'                       => 'eac3',
            'VORBIS'                       => 'ogg',
            'PCM'                          => 'pcm',
            'WMA'                          => 'wma',
            'WMA_PRO'                      => 'wma',
            'UNKNOWN, FORMAT TAG 0X0161'   => 'wma',
            'ALAC'                         => 'alac',
            'TRUEHD'                       => 'thd',
            'TRUEHD ATMOS'                 => 'thd',

            // missing/unknown
            // A_QUICKTIME
        ];

        $codecUpper = strtoupper($codec);
        if (!array_key_exists($codecUpper, $codecMap)) {
            $this->logger->warning('No matching extension found for codec: ' . $codec . '. Defaulting to "mka".');
            return 'mka';
        }

        return $codecMap[$codecUpper];
    }

    private function getEncoder(string $codec): ?string
    {
        return FfmpegAudioEncoders::forCodec($codec);
    }


    /**
     * Filter tracks by the given filters, such as delay greater than 0.
     *
     * @param AudioTrack[] $tracks
     * @param array<string, mixed>|null $filters
     * @return AudioTrack[]
     */
    private function filterTracks(array $tracks, ?array $filters = null): array
    {
        if ($filters === null) {
            return $tracks;
        }

        $filterToGetterMap = [
            'id'        => 'getId',
            'codec'     => 'getCodec',
            'bitrate'   => 'getBitrate',
            'channels'  => 'getChannels',
            'language'  => 'getLanguage',
            'title'     => 'getTitle',
            'default'   => 'isDefault',
            'force'     => 'isForced',
            'delay'     => 'getDelay',
            'extension' => 'getExtension',
            'encoder'   => 'getEncoder',
        ];

        return array_filter($tracks, function (AudioTrack $track) use ($filters, $filterToGetterMap) {
            foreach ($filters as $key => $value) {
                if (!isset($filterToGetterMap[$key])) {
                    return false;
                }
                $getter = $filterToGetterMap[$key];
                $trackValue = $track->$getter();
                if ($key === 'delay' && $value === true) {
                    return $trackValue > 0;
                }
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
}
