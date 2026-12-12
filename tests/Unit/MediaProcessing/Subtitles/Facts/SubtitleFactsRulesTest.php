<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Facts;

use App\Config\Config;
use App\Core\Utils\DisplayUtils;
use App\MediaProcessing\Subtitles\Facts\SubtitleContentFactsReader;
use App\MediaProcessing\Subtitles\Facts\SubtitleFactsRules;
use App\MediaProcessing\Subtitles\Facts\SubtitleFixChecks;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\CueListLoaderFactory;
use Tests\Support\Subtitles\FixPreviewFactory;
use Tests\Support\Subtitles\SubtitleCleanerFactory;
use Tests\Support\Subtitles\TextLanguageDetectorFactory;

/**
 * The key of the rules the facts of a subtitle were worked out under, which a process can read
 * without building the reader that works them out.
 */
final class SubtitleFactsRulesTest extends TestCase
{
    public function testTheKeyFollowsTheVersionAndTheShippedPatterns(): void
    {
        $key = $this->rules(dirname(__DIR__, 5))->key();

        self::assertMatchesRegularExpression('/^' . SubtitleFactsRules::VERSION . ':[0-9a-f]{16}$/', $key);
        self::assertSame(SubtitleFactsRules::VERSION . ':none', $this->rules(sys_get_temp_dir() . '/no-such-app-' . bin2hex(random_bytes(4)))->key());
    }

    /** The facts are kept under the reader's key, so a look for owed ones must ask with the same key. */
    public function testTheKeyIsTheReadersKey(): void
    {
        $config = $this->config(dirname(__DIR__, 5));
        [$preview] = SubtitleCleanerFactory::pipeline($config, self::createStub(DisplayUtils::class));
        $reader = new SubtitleContentFactsReader(CueListLoaderFactory::real(), $preview, TextLanguageDetectorFactory::real(), new SubtitleFixChecks((new FixPreviewFactory($config, self::createStub(DisplayUtils::class)))->preview), new SubtitleFactsRules($config));

        self::assertSame($reader->rulesKey(), $this->rules(dirname(__DIR__, 5))->key());
    }

    private function rules(string $appDir): SubtitleFactsRules
    {
        return new SubtitleFactsRules($this->config($appDir));
    }

    private function config(string $appDir): Config
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn($appDir);

        return $config;
    }
}
