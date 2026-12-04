<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Catalog\GivenFile;
use PresetSite\Catalog\Preset;
use PresetSite\Collections\Collection;
use PresetSite\Ratings\Score;

/**
 * A collection's page: its presets as cards, and Copy All and Send All, which bring them into Tabularr together.
 */
final readonly class CollectionView
{
    public const string COPY_ALL = 'Copy All for import';
    public const string SEND_ALL = 'Send All to My Tabularr';

    /** The version of the shape Copy All gives. */
    public const int BUNDLE_VERSION = 1;

    /**
     * @param list<array{preset: Preset, score: Score}> $cards Its presets that still show, in its order.
     */
    public function __construct(
        public Collection $collection,
        private array $cards,
        private string $siteUrl,
        private int $now,
    ) {}

    /** @return list<array{preset: Preset, score: Score}> */
    public function shown(): array
    {
        return $this->cards;
    }

    public function now(): int
    {
        return $this->now;
    }

    /** "8 presets". */
    public function countText(): string
    {
        return count($this->cards) . (count($this->cards) === 1 ? ' preset' : ' presets');
    }

    public function kindsText(): string
    {
        return $this->collection->kindsText();
    }

    /** The author's page, or empty for the project's own. */
    public function authorUrl(): string
    {
        return $this->collection->login === '' ? '' : '/by/' . rawurlencode($this->collection->login);
    }

    /**
     * What Copy All gives: the collection's name and address, and each preset's file as Copy for import gives it,
     * which the app's import reads as one set.
     */
    public function bundle(): string
    {
        $files = array_map(static fn(array $card): mixed => json_decode(GivenFile::of($card['preset']), true), $this->cards);

        return json_encode([
            'version'    => self::BUNDLE_VERSION,
            'collection' => ['id' => $this->collection->id, 'name' => $this->collection->name, 'by' => $this->collection->by(), 'url' => $this->siteUrl . $this->collection->url()],
            'presets'    => $files,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) . "\n";
    }

    /** When it began to show: "Updated 4 days ago" within two weeks, then its month. */
    public function updatedText(): string
    {
        $at   = $this->collection->decidedAt;
        $when = $at === '' ? '' : Stars::when($at, 0, $this->now);

        return str_starts_with($when, 'Version') ? 'Since ' . gmdate('F Y', (int) strtotime($at . ' UTC')) : $when;
    }
}
