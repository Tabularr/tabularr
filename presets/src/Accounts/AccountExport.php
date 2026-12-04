<?php

declare(strict_types=1);

namespace PresetSite\Accounts;

use PresetSite\Collections\Collection;
use PresetSite\Collections\Collections;
use PresetSite\Ratings\Bursts;
use PresetSite\Ratings\Downloads;
use PresetSite\Ratings\Ratings;
use PresetSite\Ratings\Voids;
use PresetSite\Reviews\Blocks;
use PresetSite\Reviews\Decision;
use PresetSite\Reviews\Decisions;
use PresetSite\Submissions\Drafts;
use PresetSite\Submissions\Submission;
use PresetSite\Submissions\Submissions;

/**
 * Everything the site keeps of a person, as the one file they can download.
 */
final readonly class AccountExport
{
    public function __construct(
        private Sessions $sessions,
        private Drafts $drafts,
        private Submissions $submissions,
        private Decisions $decisions,
        private Blocks $blocks,
        private Ratings $ratings,
        private Downloads $downloads,
        private Voids $voids,
        private Bursts $bursts,
        private int $now,
        private ?Collections $collections = null,
    ) {}

    public function json(Person $person): string
    {
        $draft = $this->drafts->find($person->id);
        $block = $this->blocks->find($person->id);
        $void  = $this->voids->find($person->id);

        return json_encode([
            'exported_at' => gmdate('Y-m-d H:i:s', $this->now),
            'times'       => 'UTC',
            'account'     => [
                'github_id'                => $person->id,
                'github_login'             => $person->login,
                'github_account_made_on'   => $person->since,
                'first_signed_in_on'       => $person->firstDay,
                'last_signed_in_on'        => $person->lastDay,
            ],
            'sessions'    => $this->sessions->of($person->id),
            'draft'       => $draft === null ? null : ['name' => $draft->name, 'file' => json_decode($draft->json)],
            'presets'     => array_map(static fn(Submission $preset): array => [
                'id'           => $preset->id,
                'version'      => $preset->number,
                'kind'         => $preset->kind->value,
                'state'        => match (true) {
                    !$preset->isPublic => $preset->state->value,
                    $preset->isHidden  => 'hidden',
                    default            => 'public',
                },
                'name'         => $preset->name,
                'category'     => $preset->category,
                'description'  => $preset->description,
                'search_words' => $preset->words,
                'what_changed' => $preset->changes,
                'license'      => $preset->license->value,
                'sent_at'      => $preset->sentAt,
                'decided_at'   => $preset->decidedAt,
                'edited'       => $preset->edited,
                'reason'       => $preset->reason?->sentence() ?? '',
                'note'         => $preset->note,
                'file'         => json_decode($preset->json),
            ], $this->submissions->of($person->id)),
            'decisions'   => array_map(static fn(Decision $decision): array => [
                'made_at' => $decision->madeAt,
                'what'    => $decision->what->value,
                'preset'  => $decision->preset,
                'version' => $decision->number,
                'name'    => $decision->name,
                'reason'  => $decision->reason?->sentence() ?? '',
                'note'    => $decision->note,
            ], $this->decisions->of($person->id)),
            'ratings'     => array_map(static fn(array $rating): array => ['preset' => $rating['preset'], 'name' => $rating['name'], 'stars' => $rating['stars'], 'rated_at' => $rating['ratedAt']], $this->ratings->of($person->id)),
            'downloads'   => $this->downloads->of($person->id),
            'ratings_void_since' => $void,
            'rating_bursts' => array_map(static fn(array $burst): array => ['kind' => $burst['kind'], 'preset' => $burst['preset'], 'found_at' => $burst['foundAt']], $this->bursts->of($person->id)),
            'block'       => $block === null ? null : ['made_at' => $block['madeAt'], 'reason' => $block['reason']?->sentence() ?? '', 'note' => $block['note']],
            'collections' => array_map(static fn(Collection $collection): array => [
                'id'          => $collection->id,
                'name'        => $collection->name,
                'description' => $collection->description,
                'state'       => $collection->state,
                'made_at'     => $collection->madeAt,
                'decided_at'  => $collection->decidedAt,
                'note'        => $collection->note,
                'presets'     => $collection->presets,
            ], $this->collections?->of($person->id) ?? []),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }
}
