<?php

declare(strict_types=1);

namespace PresetSite\View;

use PresetSite\Catalog\Catalog;
use PresetSite\Catalog\Kind;
use PresetSite\Catalog\Preset;
use PresetSite\CommunityPages;
use PresetSite\Releases\ReleaseResult;
use Site\View\SiteUrls;

/**
 * What a preset's own page shows.
 */
final readonly class PresetView
{
    public const string COPY_BUTTON = 'Copy for import';

    /** The website's own button that opens a preset in the visitor's Tabularr. */
    public const string SEND_BUTTON = 'Send to My Tabularr';

    /**
     * The names How to use it gives to the app's own controls. `PresetGuideTest` holds each to
     * the app's views.
     */
    public const string IMPORT_ITEM = 'Import…';
    public const string IMPORT_BUTTON = 'Review…';
    public const string SAVE_BUTTON = 'Save';
    public const string TEMPLATES_ITEM = 'Templates…';
    public const string TEMPLATE_BUTTON = 'Import Template';
    public const string LOAD_BUTTON = 'Load from File…';
    public const string PRESET_LABEL = 'Preset';

    /** The names How to use it gives to the Title Tags page's controls, for a tag set. */
    public const string TAG_SETS_VIEW = 'Tag Sets';
    public const string TAG_SET_IMPORT = 'Import…';
    public const string TAG_SET_FROM_FILE = 'Import from File…';
    public const string TAG_SET_REVIEW = 'Review';
    public const string TAG_SET_ADD = 'Add Tag Set';
    public const string TAG_SET_USE_YOURS = 'Use Yours';
    public const string TAG_SET_RENAME = 'Rename';

    /** How many files the preview shows before it scrolls. */
    private const int ROWS = 15;

    /** The height of a row as the preview's stylesheet draws it. */
    private const int ROW_HEIGHT = 36;

    /** How tall the table of what a style marks grows before it scrolls. */
    private const int MARKS_HEIGHT = 560;

    /**
     * @param StandingView|null $standing    What people do with it, or null where nobody sees that and for Tabularr's own.
     * @param bool              $canReport   Whether the visitor can report it.
     * @param bool              $cameFromApp Whether the app's Rate it opened the page.
     */
    public function __construct(
        private Catalog $catalog,
        public Preset $preset,
        public SiteUrls $urls,
        public ?StandingView $standing = null,
        public bool $canReport = false,
        public bool $cameFromApp = false,
    ) {}

    /** The page of the presets its author shared, or empty for Tabularr's own and a former user's. */
    public function authorUrl(): string
    {
        $login = $this->preset->published->login ?? '';

        return $login === '' ? '' : '/by/' . rawurlencode($login);
    }

    /** Its version and the day it became public, such as "Version 3, 2026-11-22". */
    public function versionText(): string
    {
        $made = $this->preset->published;

        return $made === null ? '' : 'Version ' . $made->number . ($made->updated === '' ? '' : ', ' . substr($made->updated, 0, 10));
    }

    public function reportUrl(): string
    {
        return CommunityPages::REPORT . $this->preset->id;
    }

    /** The version of Tabularr that drew the preview, with the app's name. */
    public function drawnWith(): string
    {
        return 'Tabularr ' . ($this->preset->published === null || $this->preset->published->drawnWith === '' ? $this->catalog->version : $this->preset->published->drawnWith);
    }

    /** Whether the release the site shows takes less of it than the one it was made for, or none. */
    public function isLess(): bool
    {
        return in_array($this->preset->published?->result, [ReleaseResult::Loses, ReleaseResult::Refused], true);
    }

    /** What that release does with it, as a sentence, or empty. */
    public function lessText(): string
    {
        return match ($this->preset->published?->result) {
            ReleaseResult::Loses   => 'Tabularr ' . $this->catalog->version . ' takes it without a part it had when it was made.',
            ReleaseResult::Refused => 'Tabularr ' . $this->catalog->version . ' does not take it any more.',
            default                => '',
        };
    }

    /** How many files a filter matches, after their number, such as "of 40 files match", or how many titles a tag set tags. */
    public function matchText(): string
    {
        if ($this->isTagSet()) {
            return $this->preset->matches === 1 ? 'invented title gets a tag' : 'invented titles get a tag';
        }

        return 'of ' . number_format($this->catalog->files) . ($this->preset->matches === 1 ? ' files matches' : ' files match');
    }

    /**
     * The height of the preview's frame. A tag set's is as tall as its table of rules, however many it has, so none of
     * them sits behind a scroll inside the frame, and the rules are listed below it as well. A filter's shows its first
     * files and scrolls.
     */
    public function previewHeight(): int
    {
        return $this->isTagSet() ? $this->preset->marks + 2 : self::ROW_HEIGHT * (min(self::ROWS, $this->catalog->files) + 1) + 2;
    }

    public function isTagSet(): bool
    {
        return $this->preset->kind === Kind::TagSet;
    }

    /** The rules of a tag set that tag no invented title, as a sentence names them, or empty. */
    public function untaggedText(): string
    {
        return $this->isTagSet() && $this->preset->empty !== [] ? $this->emptyText() : '';
    }

    public function marksHeight(): int
    {
        return min(self::MARKS_HEIGHT, $this->preset->marks) + 2;
    }

    /** What the app's list above the table calls the entry that opens the builder. */
    public function editItem(): string
    {
        return 'Edit ' . $this->preset->kind->value . ' presets…';
    }

    /** The columns the preview shows empty, as a sentence names them. */
    public function emptyText(): string
    {
        $names = $this->preset->empty;
        $last  = (string) array_pop($names);

        return $names === [] ? $last : implode(', ', $names) . (count($names) > 1 ? ', and ' : ' and ') . $last;
    }

    public function isStyle(): bool
    {
        return $this->preset->kind === Kind::Style;
    }

    public function isFilter(): bool
    {
        return $this->preset->kind === Kind::Filter;
    }

    public function kindUrl(): string
    {
        return '/?kind=' . $this->preset->kind->value;
    }

    public function categoryUrl(): string
    {
        return $this->kindUrl() . '&category=' . rawurlencode($this->preset->category);
    }
}
