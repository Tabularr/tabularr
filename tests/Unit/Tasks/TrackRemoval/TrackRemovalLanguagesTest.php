<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackRemoval;

use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackRemoval\TrackRemovalLanguages;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** A Norwegian film is on record as Norwegian, and its tracks are mostly tagged Bokmål. */
final class TrackRemovalLanguagesTest extends TestCase
{
    /** @param list<string> $list */
    #[TestWith(['nb', ['original', 'en'], 'Norwegian', true])]
    #[TestWith(['nno', ['original'], 'Norwegian', true])]
    #[TestWith(['no', ['original'], 'Norwegian Bokmal', true])]
    #[TestWith(['nb-NO', ['no'], '', true])]
    #[TestWith(['nob', ['Norwegian'], '', true])]
    #[TestWith(['no', ['nb'], '', false])]
    #[TestWith(['nn', ['nb'], '', false])]
    #[TestWith(['nb', ['no-NO'], '', false])]
    #[TestWith(['sv', ['original', 'no'], 'Norwegian', false])]
    #[TestWith(['en', ['original', 'en'], 'Norwegian', true])]
    #[TestWith(['nb', ['original'], '', false])]
    #[TestWith(['und', ['no'], 'Norwegian', false])]
    public function testNorwegianNamesItsWrittenForms(string $track, array $list, string $original, bool $matches): void
    {
        $utils = new LanguageUtils();

        self::assertSame($matches, (new TrackRemovalLanguages(new LanguageMatcher($utils), new TrackLanguageNormalizer($utils)))->matches($track, $list, $original));
    }
}
