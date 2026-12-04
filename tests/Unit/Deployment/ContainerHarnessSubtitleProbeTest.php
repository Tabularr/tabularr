<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use App\MediaProcessing\Subtitles\Fixing\SubFixerTaskOptionsMapper;
use PHPUnit\Framework\TestCase;

/**
 * The subtitle write that `deploy/linux/verify-install.sh` rows T23, T24, and T26 make in a
 * probe container turns on every master switch that covers a step it asks for.
 *
 * Those rows prove that an app running under PUID and PGID can write into media owned by that
 * account, and they decide it by whether Fix Subtitle Files merged the two repeated cues the
 * probe writes. Merge Duplicate Cues does nothing while its master switch, Merge and Split
 * Cues, is off, and that switch is off by default, so a probe that turns on only the step finds
 * the subtitle unchanged and fails the row on an image that writes correctly. That is how T23
 * and T26 failed on every image from 2026-11-30 to 2026-12-04.
 */
final class ContainerHarnessSubtitleProbeTest extends TestCase
{
    /**
     * The options the harness's `probe_fix_srt` sets to true, read from its `--option` arguments.
     *
     * @return list<string>
     */
    private function probeOptionsTurnedOn(): array
    {
        $path = dirname(__DIR__, 3) . '/deploy/linux/verify-install.sh';
        self::assertFileExists($path, 'deploy/linux/verify-install.sh has moved, so this test checks nothing.');
        $harness = (string) file_get_contents($path);

        $matched = preg_match('/^probe_fix_srt\(\) \{\n(.*?)\n\}/ms', $harness, $function);
        self::assertSame(1, $matched, 'verify-install.sh no longer defines probe_fix_srt(), so this test cannot read the probe\'s options.');

        preg_match_all('/--option ([a-z_]+)=true\b/', $function[1], $options);
        self::assertNotEmpty($options[1], 'probe_fix_srt() turns no option on, so this test checks nothing.');

        return $options[1];
    }

    public function testEveryStepTheProbeTurnsOnHasItsMasterSwitchOn(): void
    {
        $turnedOn = $this->probeOptionsTurnedOn();

        foreach ($turnedOn as $option) {
            foreach (SubFixerTaskOptionsMapper::MASTER_SWITCHES as $master => $covered) {
                if (!in_array($option, $covered, true)) {
                    continue;
                }

                self::assertContains(
                    $master,
                    $turnedOn,
                    sprintf(
                        'verify-install.sh probe_fix_srt() turns %s on, but %s covers it and stays off, '
                        . 'so the step does nothing and T23, T24, and T26 read an unchanged subtitle as a '
                        . 'failed write. Add --option %s=true to the probe.',
                        $option,
                        $master,
                        $master,
                    ),
                );
            }
        }
    }

    public function testTheProbeTurnsOnTheStepThatMergesItsRepeatedCues(): void
    {
        self::assertContains(
            'merge_repeating_lines',
            $this->probeOptionsTurnedOn(),
            'probe_write_srt() writes two repeated cues for Merge Duplicate Cues to merge, and '
            . 'probe_fix_srt() no longer turns that step on, so the rows cannot tell a write from no write.',
        );
    }
}
