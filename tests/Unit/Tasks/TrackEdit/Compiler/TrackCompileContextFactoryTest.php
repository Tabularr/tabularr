<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Compiler;

use App\Core\Utils\LanguageUtils;
use App\Tasks\TrackEdit\Compiler\TrackCompileContextFactory;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use PHPUnit\Framework\TestCase;

final class TrackCompileContextFactoryTest extends TestCase
{
    public function testCreateCarriesTheOriginalLanguageAndContainer(): void
    {
        $context = TrackCompileContextFactory::create(new TrackLanguageNormalizer(new LanguageUtils()), new TrackRoleDetector(), 'ja', 'mp4');

        self::assertSame('ja', $context->originalLanguage);
        self::assertSame('jpn', $context->writableCode('ja'));
    }
}
