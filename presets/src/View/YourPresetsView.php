<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Releases\ReleaseResult;
use PresetSite\Submissions\Submission;

/**
 * What the list of a person's own presets shows.
 */
final readonly class YourPresetsView
{
    /**
     * @param list<Submission> $versions Every version the person sent, the newest first.
     * @param array<string, array{result: ReleaseResult, notes: list<string>}> $less The presets the release does not take as they were, by id.
     */
    public function __construct(
        private array $versions,
        private array $less,
    ) {}

    /**
     * Each preset with its newest version, and what else there is to know.
     *
     * @return list<array{version: Submission, states: string, less: string}>
     */
    public function presets(): array
    {
        $presets = [];
        foreach ($this->versions as $version) {
            $presets[$version->id][] = $version;
        }
        $rows = [];
        foreach ($presets as $id => $versions) {
            $newest = array_reduce($versions, static fn(?Submission $best, Submission $version): Submission => $best === null || $version->number > $best->number ? $version : $best);
            if ($newest === null) {
                continue;
            }
            $public = array_find($versions, static fn(Submission $version): bool => $version->isPublic);
            $rows[] = [
                'version' => $newest,
                'states'  => $public === null || $public->number === $newest->number ? $newest->stateText() : "Version {$public->number} is public, version {$newest->number}: " . lcfirst($newest->stateText()),
                'less'    => match ($this->less[$id]['result'] ?? null) {
                    ReleaseResult::Loses   => 'The present release leaves a part out',
                    ReleaseResult::Refused => 'The present release does not take it',
                    default                => '',
                },
            ];
        }

        return $rows;
    }
}
