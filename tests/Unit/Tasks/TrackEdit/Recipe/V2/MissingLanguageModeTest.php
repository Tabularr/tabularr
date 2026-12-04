<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\V2\MissingLanguageMode;
use App\Tasks\TrackEdit\StreamKind;
use PHPUnit\Framework\TestCase;

final class MissingLanguageModeTest extends TestCase
{
    public function testEveryTypeOffersAllThreeModes(): void
    {
        foreach (StreamKind::ordered() as $kind) {
            self::assertSame(
                [MissingLanguageMode::Leave, MissingLanguageMode::OriginalLanguage, MissingLanguageMode::Language],
                MissingLanguageMode::offeredFor($kind),
            );
        }
    }
}
