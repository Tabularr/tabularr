<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

/**
 * The two sets of Tesseract language models Settings → Media Tools installs, each behind a button
 * of its own: English, which the Tesseract button installs, and every other language Tabularr
 * reads picture subtitles in, which the Other Subtitle Languages button installs.
 *
 * The case value is the package name the install task and its button send, so it stays stable.
 * English's is `tesseract`, the same as {@see ToolPackage::Tesseract}, because the one button
 * installs what Tabularr installs of Tesseract, which is its English model.
 */
enum OcrModelSet: string
{
    case English = 'tesseract';
    case OtherLanguages = 'tesseract-languages';

    /** The name of the set's row and button on Settings → Media Tools. */
    public function label(): string
    {
        return match ($this) {
            self::English => 'Tesseract',
            self::OtherLanguages => 'Other Subtitle Languages',
        };
    }

    /** What the task's progress and summary call the set. */
    public function downloadName(): string
    {
        return match ($this) {
            self::English => 'the English model of Tesseract',
            self::OtherLanguages => 'the Tesseract models of other subtitle languages',
        };
    }

    /** What an install says when every model of the set is there already, its verb agreeing with one model or several. */
    public function alreadyInstalled(): string
    {
        return $this->downloadName() . match ($this) {
            self::English => ' is already installed',
            self::OtherLanguages => ' are already installed',
        };
    }
}
