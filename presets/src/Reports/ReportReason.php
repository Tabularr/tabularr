<?php

declare(strict_types=1);

namespace PresetSite\Reports;

/**
 * What a report says is wrong with a preset.
 */
enum ReportReason: string
{
    case Logo = 'logo';
    case Copy = 'copy';
    case Text = 'text';
    case Broken = 'broken';
    case Spam = 'spam';
    case Other = 'other';

    public function sentence(): string
    {
        return match ($this) {
            self::Logo   => 'It uses a company’s name or logo, or a person’s name.',
            self::Copy   => 'It copies work whose license does not allow it.',
            self::Text   => 'Its name or its text insults or deceives.',
            self::Broken => 'It does not do what it says.',
            self::Spam   => 'It is spam.',
            self::Other  => 'Something else, which the text says.',
        };
    }
}
