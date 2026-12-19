<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;
use PHPUnit\Framework\TestCase;

final class OptionNameTest extends TestCase
{
    public function testItSetsTheNameInTheOptionNameSpan(): void
    {
        self::assertSame('<span class="option-name">Quick Select Mode</span>', OptionName::html('Quick Select Mode'));
    }

    public function testItEscapesTheName(): void
    {
        self::assertSame('<span class="option-name">Scan &amp; Update</span>', OptionName::html('Scan & Update'));
        self::assertSame('<span class="option-name">&lt;b&gt;</span>', OptionName::html('<b>'));
    }

    /** A list marks each name, escapes it, and isolates it, so a right-to-left name turns no other name around. */
    public function testNamesMarksEachNameOfAList(): void
    {
        self::assertSame('<span class="option-name"><bdi>Attic</bdi></span>', OptionName::names(['Attic']));
        self::assertSame('<span class="option-name"><bdi>A&amp;B</bdi></span> and <span class="option-name"><bdi>שרת</bdi></span>', OptionName::names(['A&B', 'שרת']));
    }

    public function testKeepMarksEscapesTheTextAndKeepsEachMark(): void
    {
        self::assertSame(
            'Paths &amp; &lt;b&gt; on the <span class="option-name">Libraries</span> page, and <span class="option-name">Scan &amp; Update</span>.',
            OptionName::keepMarks('Paths & <b> on the ' . OptionName::html('Libraries') . ' page, and ' . OptionName::html('Scan & Update') . '.'),
        );
        self::assertSame('&lt;script&gt;x&lt;/script&gt;', OptionName::keepMarks('<script>x</script>'));
        self::assertSame('<span class="option-name">&lt;i&gt;</span>', OptionName::keepMarks('<span class="option-name"><i></span>'));
    }

    public function testASettingsPathKeepsItsNoBreakSpaces(): void
    {
        self::assertSame(
            '<span class="option-name">' . SettingsPath::MediaTable->value . '</span>',
            OptionName::html(SettingsPath::MediaTable->value),
        );
    }

    /**
     * A text that carries its names in marks, such as a task's reason for a file, draws each name
     * in its mark in a sentence of the page, and an attribute, which escapes it, reads plain words.
     */
    public function testATextThatCarriesItsNamesDrawsThemInASentenceAndReadsPlainInAnAttribute(): void
    {
        $text = NameMark::fromStars('Press *Install* beside *Scan & Update*, <b>not</b> a tag.');

        self::assertSame(
            'Press <span class="option-name">Install</span> beside <span class="option-name">Scan &amp; Update</span>, &lt;b&gt;not&lt;/b&gt; a tag.',
            OptionName::marked($text),
        );
        self::assertSame('Press Install beside Scan &amp; Update, &lt;b&gt;not&lt;/b&gt; a tag.', ViewEscape::escape($text));
        self::assertSame('Plain &amp; simple.', OptionName::marked('Plain & simple.'));
    }
}
