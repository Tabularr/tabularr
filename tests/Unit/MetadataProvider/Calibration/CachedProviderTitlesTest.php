<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Calibration;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\Calibration\CachedProviderTitles;
use App\MetadataProvider\Calibration\CalibrationAnswerRepository;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderPass;
use PHPUnit\Framework\TestCase;
use Tests\Support\MetadataProvider\FakeMetadataProviderTitles;

/**
 * A calibration reads no change list, so it asks no title of either kind whether it changed, and an
 * ask it is handed anyway answers that it holds no record, which sends no request.
 */
final class CachedProviderTitlesTest extends TestCase
{
    public function testACalibrationAsksNoTitleAndAnswersAnAskWithNoRecord(): void
    {
        $inner = new FakeMetadataProviderTitles();
        $titles = new CachedProviderTitles($inner, self::createStub(CalibrationAnswerRepository::class), new ResultHandler(self::createStub(LoggerInterface::class)), 'themoviedb', false);
        $pass = new MetadataProviderPass();

        $answers = $titles->changedBetween(new Connection('tmdb', 'TMDB', 'themoviedb', true, 'api.themoviedb.org', 443, true, '', '', ''), MediaKind::Series, [4 => '1399'], '2026-12-13', '2026-12-21', $pass);

        self::assertNull($titles->titleChangeWindowDays(MediaKind::Movie));
        self::assertNull($titles->titleChangeWindowDays(MediaKind::Series));
        self::assertSame([4], array_keys($answers));
        self::assertSame(MetadataProviderFailure::PassEnded, $answers[4]->getFailureReason());
        self::assertSame(0, $pass->answeredRequests());
        self::assertSame([], $inner->dayChecks, 'Nothing reaches the provider.');
    }
}
