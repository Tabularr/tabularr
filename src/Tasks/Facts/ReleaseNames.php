<?php

declare(strict_types=1);

namespace App\Tasks\Facts;

use App\Config\SettingsRegistry;
use App\Core\ScriptTaskApi;
use App\Library\Release\ReleaseFactsParser;
use App\MediaInfo\ServarrQuality;

/**
 * The release facts a file name carries, such as its release group and resolution.
 *
 * The answer is an array of scalars, so the parser and its model stay out of a script task.
 */
#[ScriptTaskApi('Release facts parsed from a file name.')]
final readonly class ReleaseNames
{
    /**
     * The streaming service tags a name is read for when a run names none, so a
     * `#[Task(defaults:)]` entry can name them.
     *
     * @var list<string>
     */
    public const array DEFAULT_STREAMING_PLATFORMS = SettingsRegistry::RELEASE_STREAMING_SERVICES;

    public function __construct(
        private ReleaseFactsParser $parser,
    ) {}

    /**
     * The release group, the streaming service tag among `$streamingPlatforms`, the vertical
     * resolution and the quality name the file name carries, each null when it carries none.
     * A picture size, from the file's media information, fills in the resolution of a name that
     * gives a source and no resolution, such as a bare `WEB-DL`.
     *
     * @param list<string> $streamingPlatforms
     * @return array{release_group: ?string, streaming_service: ?string, resolution: ?int, quality_name: ?string}
     */
    public function parse(
        string $fileName,
        array $streamingPlatforms = self::DEFAULT_STREAMING_PLATFORMS,
        ?int $pictureWidth = null,
        ?int $pictureHeight = null,
    ): array {
        $facts = $this->parser->parse(
            $fileName,
            $streamingPlatforms,
            ServarrQuality::resolution($pictureWidth, $pictureHeight),
        );

        return [
            'release_group'     => $facts->releaseGroup,
            'streaming_service' => $facts->streamingService,
            'resolution'        => $facts->resolution,
            'quality_name'      => $facts->qualityName,
        ];
    }
}
