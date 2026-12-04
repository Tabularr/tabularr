<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Help;

use App\Core\Notices\NoticeKind;
use App\Web\Help\HelpTip;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every help tip has a key of its own and a version, and some view renders it, as a help tip
 * callout, or as a callout given the tip or a place that draws it once a view asks whether it shows.
 *
 * A tip whose view was removed leaves a case nothing renders, which this fails on.
 */
final class HelpTipTest extends TestCase
{
    public function testEveryKeyIsUniqueAndCarriesNoPrefix(): void
    {
        $keys = array_map(static fn(HelpTip $tip): string => $tip->value, HelpTip::cases());

        self::assertSame(array_unique($keys), $keys);
        foreach (HelpTip::cases() as $tip) {
            self::assertMatchesRegularExpression('/^[a-z0-9]+(?:[.-][a-z0-9]+)*$/', $tip->value, $tip->name);
            foreach (NoticeKind::cases() as $kind) {
                self::assertFalse(str_starts_with($tip->value, $kind->prefix()), $tip->name . ' carries the ' . $kind->value . ' prefix.');
            }
            self::assertNotSame('', $tip->version(), $tip->name);
        }
    }

    public function testEveryCaseIsRenderedByAView(): void
    {
        $source = '';
        $views = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 4) . '/src/Web/Views'));
        foreach ($views as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $source .= (string) file_get_contents($file->getPathname());
            }
        }

        foreach (HelpTip::cases() as $tip) {
            self::assertMatchesRegularExpression(
                '/(?:->tipHtml\(\s*|->shows\(|tip: )HelpTip::' . $tip->name . '\b/',
                $source,
                'No view renders HelpTip::' . $tip->name . '. Remove the case with its view.',
            );
        }
    }
}
