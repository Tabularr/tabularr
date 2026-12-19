<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Process\ExternalTool;
use App\Core\Utils\NameMark;
use App\Tools\Provisioning\ExternalToolHealthCheck;
use App\Web\Services\SettingsSearchIndex;
use PHPUnit\Framework\TestCase;

/**
 * A tool's purpose names a task in its mark, so the tool's row under Settings → Media Tools →
 * Custom Executable Paths draws the task in semibold as every other name is drawn, while the
 * health check and the settings search, which show the text plain, carry no mark.
 */
final class ToolPurposeNamesTest extends TestCase
{
    private const string TASK = 'Set Languages of Undetermined Audio Tracks';

    public function testThePurposeMarksTheTaskItNames(): void
    {
        self::assertStringContainsString(NameMark::of(self::TASK), ExternalTool::SherpaLanguageId->purpose());
    }

    public function testTheToolsRowDrawsTheTaskInItsMark(): void
    {
        $tools = ['tools.sherpa_language_id_path' => [
            'label' => ExternalTool::SherpaLanguageId->label(),
            'desc' => ExternalTool::SherpaLanguageId->purpose(),
            'path' => '',
            'resolved' => 'sherpa',
            'status' => '',
        ]];
        $sectionHead = static fn(string $id): string => '';
        $val = static fn(string $key): ?string => null;

        ob_start();
        (static function () use ($tools, $sectionHead, $val): void {
            require dirname(__DIR__, 4) . '/src/Web/Views/partials/settings/tools/section-executables.php';
        })();
        $html = (string) ob_get_clean();

        self::assertStringContainsString('<span class="option-name">' . self::TASK . '</span>', $html);
        self::assertStringNotContainsString(NameMark::OPEN, $html);
    }

    public function testTheHealthCheckSaysThePurposePlain(): void
    {
        $neededFor = new \ReflectionMethod(ExternalToolHealthCheck::class, 'neededFor');
        $text = $neededFor->invoke(null, [ExternalTool::SherpaLanguageId]);

        self::assertIsString($text);
        self::assertStringContainsString('so ' . self::TASK . ' can confirm it', $text);
        self::assertStringNotContainsString(NameMark::OPEN, $text);
    }

    public function testTheSettingsSearchSaysThePurposePlain(): void
    {
        $descriptions = [];
        foreach ((new SettingsSearchIndex(dirname(__DIR__, 4) . '/src/Web/Views'))->entries() as $entry) {
            if ($entry->label === ExternalTool::SherpaLanguageId->label()) {
                $descriptions[] = $entry->description;
            }
        }

        self::assertNotSame([], $descriptions);
        foreach ($descriptions as $description) {
            self::assertStringContainsString('so ' . self::TASK . ' can confirm it', $description);
            self::assertStringNotContainsString(NameMark::OPEN, $description);
        }
    }
}
