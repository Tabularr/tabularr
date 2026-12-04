<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * The packaged unit's hardening set, and the three directives that must stay out of it.
 *
 * A hardening directive fails quietly in both directions. One that is missing costs nothing
 * visible, so nothing notices its removal. One that is wrong hides a path or a syscall, and
 * the app reports the missing media or the failed conversion rather than the sandbox that
 * caused it. Neither shows up in a suite that boots the app on this machine, because none of
 * it applies outside a systemd service, which is why the set is asserted against the file.
 *
 * The omissions are the half worth guarding. `ProtectSystem` and `ProtectHome` are the two a
 * reader reaches for first, and either one makes a library under /home read as a library that
 * vanished. `RestrictSUIDSGID` refuses the setgid bit a folder the app creates in a
 * group-shared library inherits.
 */
final class SystemdHardeningDirectivesTest extends TestCase
{
    private const string UNIT = 'deploy/linux/tabularr.service';

    /**
     * The hardening set, each with the only value that means what the unit claims.
     *
     * `UMask` is here as a hardening directive rather than a formatting one: it is what keeps
     * a database, a log and config.json's credentials off a group-readable mode in the data
     * root.
     */
    private const array REQUIRED = [
        'NoNewPrivileges' => 'yes',
        'PrivateTmp' => 'yes',
        'ProtectKernelTunables' => 'yes',
        'ProtectKernelModules' => 'yes',
        'ProtectControlGroups' => 'yes',
        'RestrictRealtime' => 'yes',
        'LockPersonality' => 'yes',
        'SystemCallArchitectures' => 'native',
        'UMask' => '0027',
    ];

    /**
     * The three that break this app, with the reason each is refused.
     */
    private const array REFUSED = [
        'ProtectSystem' => 'Media roots live wherever the operator put them, and a read-only '
            . '/usr or /etc is not the problem. The app also writes its own runtime tree under '
            . 'the data root, which a strict setting hides unless every path is allowlisted, and '
            . 'that allowlist cannot be written because the paths are configuration.',
        'ProtectHome' => 'A library under /home is ordinary, and hiding /home makes it read as a '
            . 'library that vanished. The app reports missing media rather than a permission '
            . 'error, so the cause is invisible from the symptom.',
        'RestrictSUIDSGID' => 'A folder the app creates in a 2775 library takes the mode of its '
            . 'parent, setgid bit included. The directive refuses every chmod that sets the bit, '
            . 'so the folder stays 2750 and the other members of the group cannot write into it.',
    ];

    private function unit(): string
    {
        $path = dirname(__DIR__, 3) . '/' . self::UNIT;
        self::assertFileExists($path, 'The packaged systemd unit is missing.');

        return (string) file_get_contents($path);
    }

    /**
     * The unit's directives, keyed by the section they appear under.
     *
     * The section matters. systemd accepts a `[Service]` directive written under `[Unit]` by
     * logging a warning and starting anyway, so a hardening line in the wrong section reads as
     * present and does nothing.
     *
     * @return array<string, list<string>> section name to that section's directive lines
     */
    private function directivesBySection(): array
    {
        $sections = [];
        $current = '';
        foreach (explode("\n", $this->unit()) as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            if (str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']')) {
                $current = substr($trimmed, 1, -1);
                $sections[$current] ??= [];
                continue;
            }
            $sections[$current][] = $trimmed;
        }

        return $sections;
    }

    public function testEveryHardeningDirectiveIsPresentInTheServiceSection(): void
    {
        $service = $this->directivesBySection()['Service'] ?? [];
        self::assertNotSame([], $service, 'The unit has no [Service] section.');

        foreach (self::REQUIRED as $directive => $value) {
            self::assertContains(
                $directive . '=' . $value,
                $service,
                sprintf(
                    'The unit no longer sets %s=%s in [Service]. A hardening directive costs '
                    . 'nothing visible when it goes missing, which is why it is asserted here '
                    . 'rather than noticed.',
                    $directive,
                    $value,
                ),
            );
        }
    }

    /**
     * A hardening directive outside `[Service]` is accepted, warned about and ignored.
     */
    public function testNoHardeningDirectiveSitsInTheWrongSection(): void
    {
        foreach ($this->directivesBySection() as $section => $lines) {
            if ($section === 'Service') {
                continue;
            }
            foreach ($lines as $line) {
                $name = strstr($line, '=', true);
                self::assertArrayNotHasKey(
                    $name === false ? $line : $name,
                    self::REQUIRED,
                    sprintf(
                        'A hardening directive is under [%s]. systemd warns and starts anyway, '
                        . 'so the line reads as present and applies nothing. Line: %s',
                        $section,
                        $line,
                    ),
                );
            }
        }
    }

    /**
     * Every refusal is reasoned, and the reason is in the unit beside it rather than only
     * here, because the next reader is editing the unit.
     */
    public function testTheDirectivesThatBreakThisAppStayOut(): void
    {
        $unit = $this->unit();
        $service = $this->directivesBySection()['Service'] ?? [];

        foreach (self::REFUSED as $directive => $why) {
            foreach ($service as $line) {
                self::assertStringStartsNotWith(
                    $directive . '=',
                    $line,
                    $directive . ' is set. ' . $why,
                );
            }

            self::assertStringContainsString(
                $directive,
                $unit,
                sprintf(
                    'The unit no longer explains why %s is absent, so the next reader adds it. '
                    . 'The reason: %s',
                    $directive,
                    $why,
                ),
            );
        }
    }

    /**
     * 0027 is the value the data root needs, and the unit says that a library is governed by
     * its folders instead. A unit that still sent operators to the tabularr group, or to
     * a looser umask, would undo what the folder rule gives them.
     */
    public function testTheUnitSaysTheUmaskGovernsTheDataRootAndNotALibrary(): void
    {
        $unit = $this->unit();

        self::assertStringContainsString('takes the group and mode of the folder it lands in', $unit);
        self::assertStringContainsString('usermod -aG <group> tabularr', $unit);
        self::assertStringNotContainsString('UMask=0022', $unit, 'A looser umask would reach the data root too.');
    }
}
