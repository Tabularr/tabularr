<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Web\Config\Icon;

/**
 * An action in the bottom bar of Edit Subtitles, which opens step 2 for the selected
 * subtitles.
 *
 * The value is the name a route and the page's markup use for it. The order of the cases is
 * the order of the buttons, and {@see inMoreMenu()} moves an action into the More menu.
 */
enum SubtitleAction: string
{
    case Label = 'name';
    case Clean = 'clean';
    case Fix = 'fix';
    case Edit = 'edit';
    case Spelling = 'spelling';
    case Sync = 'sync';
    case SpeechSync = 'speech';
    case Convert = 'convert';
    case Cover = 'cover';
    case Extract = 'extract';
    case Embed = 'embed';
    case Trash = 'trash';

    /** The button's name. */
    public function label(): string
    {
        return match ($this) {
            self::Label => 'Label',
            self::Clean => 'Clean',
            self::Fix => 'Fix',
            self::Edit => 'Edit',
            self::Spelling => 'Spelling',
            self::Sync => 'Basic Sync',
            self::SpeechSync => 'Sync to Audio',
            self::Convert => 'Convert',
            self::Cover => 'Cover Burned-in Subtitles',
            self::Extract => 'Extract',
            self::Embed => 'Embed into the Video',
            self::Trash => 'Move to Trash',
        };
    }

    /**
     * The button's icon. Clean, Basic Sync, and Cover draw glyphs the icon catalog does not own,
     * because the same glyphs mean other things elsewhere in the app. Basic Sync and Cover draw
     * the glyph of their tasks.
     */
    public function iconHtml(): string
    {
        return match ($this) {
            self::Label => Icon::SubtitleLabel->html(),
            self::Clean => '<i class="fa-solid fa-broom" aria-hidden="true"></i>',
            self::Fix => Icon::SubtitleFix->html(),
            self::Edit => Icon::EditItem->html(),
            self::Spelling => Icon::SubtitleSpelling->html(),
            self::Sync => '<i class="fa-solid fa-stopwatch" aria-hidden="true"></i>',
            self::SpeechSync => Icon::SubtitleSpeech->html(),
            self::Convert => Icon::SubtitleConvert->html(),
            self::Cover => '<i class="fa-solid fa-paint-roller" aria-hidden="true"></i>',
            self::Extract => Icon::SubtitleExtract->html(),
            self::Embed => Icon::SubtitleEmbed->html(),
            self::Trash => Icon::DeleteItem->html(),
        };
    }

    /**
     * Whether the action removes what it works on, which the More menu's row, the step's icon, and
     * its apply button mark in red. Move to Trash is one, though the trash gives the files back.
     */
    public function isDestructive(): bool
    {
        return $this === self::Trash;
    }

    /**
     * Whether the action's step 2 exists. An action without one has a button that says it is
     * not available yet.
     */
    public function hasStep(): bool
    {
        return match ($this) {
            self::Label, self::Clean, self::Fix, self::Edit, self::Spelling, self::Sync, self::SpeechSync, self::Convert, self::Cover, self::Extract, self::Embed, self::Trash => true,
        };
    }

    /** Whether the action sits in the bar's More menu rather than on its own button. */
    public function inMoreMenu(): bool
    {
        return in_array($this, [self::Sync, self::SpeechSync, self::Convert, self::Cover, self::Extract, self::Embed, self::Trash], true);
    }

    /** The verb that finishes "can't be …", for the reason a button is disabled. */
    public function pastParticiple(): string
    {
        return match ($this) {
            self::Label => 'labeled',
            self::Clean => 'cleaned',
            self::Fix => 'fixed',
            self::Edit => 'edited',
            self::Spelling => 'checked beside an image',
            self::Sync, self::SpeechSync => 'synced',
            self::Convert => 'converted',
            self::Cover => 'covered',
            self::Extract => 'extracted',
            self::Embed => 'embedded',
            self::Trash => 'moved to the trash',
        };
    }
}
