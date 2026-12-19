<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

use App\Core\Health\HealthCheck;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Platform\HostPlatform;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolAvailability;
use App\Core\Utils\NameMark;

/**
 * Reports the external binaries this installation cannot run.
 *
 * Without it a missing tool announces itself as `Command failed with return code: 127` on a
 * task the user ran hours later, naming neither the tool nor the fix. {@see ToolAvailability}
 * could always answer the question, and nothing asked it outside the settings field the user
 * was typing into.
 *
 * Every issue here is a warning. A box with no mkvpropedit is an installation that cannot do
 * in-place MKV property edits, and the app still starts, browses and scans. Only the feature
 * that needs the binary refuses, and it names the binary, in {@see ToolAvailability} and the
 * task pre-flight. Promoting one of these to an error would make the badge red on a serviceable
 * setup and teach its owner to ignore red.
 *
 * The tools of one {@see ToolPackage} that are not installed are one issue, because one install
 * brings them all, and on Windows its action opens the page with that install. A tool that is there and cannot
 * run, or whose configured path is wrong, is an issue of its own, because its fix is the path.
 */
final class ExternalToolHealthCheck implements HealthCheck
{
    /** The card on Settings, Media Tools that installs and updates the tools. */
    public const string TOOLS_PAGE = '/settings/tools#external-tools';

    public function __construct(private readonly ToolAvailability $toolAvailability) {}

    /** @return list<HealthIssue> */
    public function issues(): array
    {
        $issues = [];

        foreach (ToolPackage::cases() as $package) {
            $absent = [];
            foreach ($package->tools() as $tool) {
                if ($this->toolAvailability->isAvailable($tool)) {
                    continue;
                }
                if ($this->toolAvailability->isNotInstalled($tool)) {
                    $absent[] = $tool;
                    continue;
                }
                // The copy Tabularr installed that an antivirus emptied is put back by installing
                // it again, where every other fault of one program is fixed where its path is set.
                $reinstall = (HostPlatform::current()->isWindows() || !$package->isMediaTool()) && $this->toolAvailability->isEmptiedInstalledCopy($tool);
                $issues[] = new HealthIssue(
                    key: 'tool.' . $tool->value,
                    severity: HealthSeverity::Warning,
                    title: $tool->label() . ' cannot run',
                    message: $this->toolAvailability->unavailableReason($tool) . self::neededFor([$tool]),
                    actionUrl: self::TOOLS_PAGE,
                    actionLabel: $reinstall ? 'Install ' . $package->label() : 'Set Its Location',
                );
            }
            // dovi_tool is needed only by the Dolby Vision tasks, which name it when they start, so
            // a machine without it is not short of anything until one of them runs.
            if ($absent !== [] && $package->isMediaTool()) {
                $issues[] = $this->notInstalled($package, $absent);
            }
        }

        return $issues;
    }

    /** @param non-empty-list<ExternalTool> $absent */
    private function notInstalled(ToolPackage $package, array $absent): HealthIssue
    {
        // The project's name when all of it is missing, and else the programs that are.
        $names = count($absent) === count($package->tools())
            ? [$package->label()]
            : array_map(static fn(ExternalTool $tool): string => $tool->label(), $absent);
        $subject = implode(' and ', $names);

        // A copy Tabularr installed is installed, so what is gone from it is named as missing
        // from that copy, and only a package with no copy is called not installed.
        $installed = ToolInstallMarker::version($package, $markerProblem) !== null;
        $what = $installed
            ? sprintf(
                'The copy of %s that Tabularr installed is missing these programs: %s.',
                $package->label(),
                implode(' and ', array_map(static fn(ExternalTool $tool): string => $tool->label(), $absent)),
            )
            : $subject . (count($names) === 1 ? ' is' : ' are') . ' not installed, or not on this machine\'s PATH.';

        return new HealthIssue(
            key: 'tools.' . $package->value,
            severity: HealthSeverity::Warning,
            title: $subject . ' cannot run',
            message: $what . self::neededFor($absent),
            actionUrl: self::TOOLS_PAGE,
            actionLabel: HostPlatform::current()->isWindows() ? 'Install ' . $package->label() : 'Set Its Location',
        );
    }

    /**
     * What stops working without the tools. Whatever needs one refuses by its name, in
     * CommandRunner's pre-flight. The health check shows the purposes plain, so the names they
     * mark are given as plain words.
     *
     * @param non-empty-list<ExternalTool> $tools
     */
    private static function neededFor(array $tools): string
    {
        return ' It is needed for this: '
            . implode(' ', array_map(static fn(ExternalTool $tool): string => NameMark::plain($tool->purpose()), $tools));
    }
}
