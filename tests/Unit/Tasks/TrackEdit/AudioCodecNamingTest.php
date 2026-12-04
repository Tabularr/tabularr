<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Core\Utils\LanguageUtils;
use App\Library\Rename\ArrMediaInfoFormatter;
use App\Tasks\TrackEdit\AudioCodecMatcher;
use App\Tasks\TrackEdit\Compiler\TrackCompileContext;
use App\Tasks\TrackEdit\Compiler\TrackCompiledStream;
use App\Tasks\TrackEdit\Compiler\TrackConditionEvaluator;
use App\Tasks\TrackEdit\Compiler\TrackConditionMatch;
use App\Tasks\TrackEdit\Compiler\TrackTitleTransformer;
use App\Tasks\TrackEdit\Recipe\TrackCondition;
use App\Tasks\TrackEdit\Recipe\TrackConditionGroup;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TitleFormat\TrackTitleDisplay;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackSnapshot;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\MediaInfo\AudioCodecRows;

/**
 * Real MediaInfo fields feed filename tokens, title tokens and preset matching.
 * @phpstan-import-type AudioCodecRow from AudioCodecRows
 */
final class AudioCodecNamingTest extends TestCase
{
    /** @param AudioCodecRow $row */
    #[DataProviderExternal(AudioCodecRows::class, 'cases')]
    public function testRecordedSonarrToken(array $row): void
    {
        self::assertSame($row['arr'], ArrMediaInfoFormatter::audioCodec($row['format'], $row['format_profile'], $row['codec_id'], $row['format_additional_features'], $row['format_commercial_if_any']));
    }

    /** @param AudioCodecRow $row */
    #[DataProviderExternal(AudioCodecRows::class, 'cases')]
    public function testRecordedTitleTokensAndMatching(array $row): void
    {
        $source = new TrackSnapshot(null, StreamKind::Audio, 1, 0, 'en', 'eng', '', $row['format'], 6, '', '', [], formatCommercial: $row['format_commercial_if_any'], formatProfile: $row['format_profile'], codecId: $row['codec_id']);
        $tokens = (new TrackTitleTransformer())->tokenValues(new TrackCompiledStream($source), []);
        self::assertSame($row['title'], $tokens['codec']);
        self::assertContains($row['title'], TrackCompileContext::formatNames($source));
        $editor = (new \ReflectionClass(\App\Web\Services\TrackEditor\TrackEditorPresenter::class))->newInstanceWithoutConstructor();
        $audio = new \App\MediaInfo\Models\MediaInfoAudio(format: $row['format'], formatProfile: $row['format_profile'], codecId: $row['codec_id'], formatCommercialIfAny: $row['format_commercial_if_any'], channels: 6);
        $editorTokens = (new \ReflectionMethod($editor, 'titleTokensFromTrack'))->invoke($editor, $audio);
        self::assertIsArray($editorTokens);
        self::assertSame($row['title'], $editorTokens['codec_display']);
        $presenter = (new \ReflectionClass(\App\Web\Services\TrackEditor\TrackPresetResultPresenter::class))->newInstanceWithoutConstructor();
        self::assertSame($row['title'] . ' 5.1', (new \ReflectionMethod($presenter, 'describe'))->invoke($presenter, $source));
        $context = (new \ReflectionClass(TrackCompileContext::class))->newInstanceWithoutConstructor();
        self::assertTrue($context->matchesFormat(new TrackCompiledStream($source), $row['title']));
        $conditions = new TrackConditionEvaluator(new TrackLanguageNormalizer(new LanguageUtils()));
        self::assertSame(TrackConditionMatch::Match, $conditions->evaluate(
            new TrackConditionGroup('all', false, [new TrackCondition('format', 'equals', $row['title'])]),
            new TrackCompiledStream($source),
            '',
            [],
        ));
        if ($row['family'] !== null) {
            self::assertTrue(AudioCodecMatcher::matches($source, [$row['family']]));
        }
        if ($row['format_commercial_if_any'] === 'Dolby Digital Plus' && $row['format'] === 'AC-3') {
            self::assertFalse(AudioCodecMatcher::matches($source, ['ac3']));
        }
    }

    public function testAtmosOnBothDolbyDigitalPlusShapes(): void
    {
        foreach (['AC-3', 'E-AC-3'] as $format) {
            self::assertSame('EAC3 Atmos', ArrMediaInfoFormatter::audioCodec($format, 'Blu-ray Disc', 'A_EAC3', 'JOC', 'Dolby Digital Plus with Dolby Atmos'));
            self::assertSame('E-AC-3', TrackTitleDisplay::codec($format, 'Blu-ray Disc', 'Dolby Digital Plus with Dolby Atmos', 'A_EAC3'));
        }
        self::assertSame('AC3', ArrMediaInfoFormatter::audioCodec('AC-3', null, 'A_AC3', null, 'AC-3 Dolby Surround EX'));
    }

    public function testOwnerAppendedDisplayEntriesApplyAfterFamilyResolution(): void
    {
        $script = <<<'PHP'
namespace App\Config {
    class SettingsRegistry {
        public const array TRACK_CODEC_DISPLAY = ['E-AC-3' => 'My DD+'];
        public const array TRACK_CODEC_PROFILE_DISPLAY = ['E-AC-3' => ['Blu-ray Disc' => 'My disc DD+']];
    }
}
namespace {
    require getcwd() . '/vendor/autoload.php';
    echo \App\Tasks\TrackEdit\TitleFormat\TrackTitleDisplay::codec('AC-3', null, 'Dolby Digital Plus', 'A_EAC3'), '|';
    echo \App\Tasks\TrackEdit\TitleFormat\TrackTitleDisplay::codec('AC-3', 'Blu-ray Disc', 'Dolby Digital Plus', 'A_EAC3'), '|';
    echo \App\Tasks\TrackEdit\TitleFormat\TrackTitleDisplay::codec('E-AC-3', 'Blu-ray Disc');
}
PHP;
        $process = new Process([PHP_BINARY, '-r', $script], dirname(__DIR__, 4));
        $process->run();
        self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
        self::assertSame('My DD+|My disc DD+|My disc DD+', $process->getOutput());
    }
}
