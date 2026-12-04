<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Each Windows supervisor manifest is a template with exactly one renderer:
 * `tabularr.xml` with `install-service.ps1`, and `tabularr-task.xml` with
 * `install-logon-task.ps1`. A placeholder that nobody substitutes ships a literal `{{…}}`
 * into the manifest, and neither WinSW nor Task Scheduler names the placeholder or the file
 * when it refuses. The supervisor simply fails to install, at the end of a wizard.
 *
 * Nothing else catches this. The templates are not PHP, the renderers are not PHP, and the
 * PowerShell suite this repo runs is a lint rather than an execution. So the pairing is
 * asserted directly: every placeholder in the template has a `.Replace('{{…}}', …)` in the
 * script, and every `.Replace('{{…}}', …)` in the script has a placeholder in the template.
 * The second direction matters as much as the first. A renamed placeholder leaves a
 * substitution firing at nothing, which fails exactly the same way.
 */
final class ServiceManifestPlaceholdersTest extends TestCase
{
    private function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return list<string> */
    private function matchesIn(string $file, string $pattern): array
    {
        $contents = (string) file_get_contents($this->repoRoot() . '/' . $file);
        self::assertNotSame('', $contents, $file . ' is missing or empty.');

        preg_match_all($pattern, $contents, $matches);
        $names = array_values(array_unique($matches[1]));
        sort($names);

        return $names;
    }

    /** @return array<string, array{string, string}> template file => renderer file */
    public static function manifestPairs(): array
    {
        return [
            'service (WinSW)' => ['deploy/windows/tabularr.xml', 'deploy/windows/install-service.ps1'],
            'logon task' => ['deploy/windows/tabularr-task.xml', 'deploy/windows/install-logon-task.ps1'],
        ];
    }

    #[DataProvider('manifestPairs')]
    public function testEveryTemplatePlaceholderIsSubstitutedByItsRenderer(string $template, string $renderer): void
    {
        $placeholders = $this->matchesIn($template, '/\{\{([A-Z_]+)\}\}/');
        // A floor: if the regex ever stops matching, the test must fail rather than pass by
        // comparing two empty lists.
        self::assertGreaterThanOrEqual(4, count($placeholders), 'No placeholders found in ' . $template . '.');

        // No leading `\.`: the calls are written as a wrapped fluent chain, so the dot sits
        // at the end of the *previous* line and never adjoins `Replace(`.
        $substituted = $this->matchesIn($renderer, "/Replace\\('\\{\\{([A-Z_]+)\\}\\}'/");

        self::assertSame(
            $placeholders,
            $substituted,
            $template . ' and ' . $renderer . ' disagree about placeholders. '
            . "An unsubstituted one ships a literal {{...}} into the manifest and the install "
            . "fails with a message naming neither; a substitution with no placeholder is dead code "
            . "hiding the same bug.",
        );
    }

    /**
 * The optional ones must render to nothing rather than to an empty element: WinSW reads
 * `<serviceaccount></serviceaccount>` as "run as an account with no name" and refuses
 * the logon, which is a worse outcome than the default it was meant to leave alone.
 */
    public function testTheServiceAccountPlaceholderStandsAloneOnItsLine(): void
    {
        $template = (string) file_get_contents($this->repoRoot() . '/deploy/windows/tabularr.xml');

        self::assertMatchesRegularExpression(
            '/^\s*\{\{SERVICE_ACCOUNT\}\}\s*$/m',
            $template,
            'The {{SERVICE_ACCOUNT}} placeholder must be the whole line, so substituting an empty '
            . 'string leaves no element behind for WinSW to misread.',
        );
    }

    /**
     * The service manager stores a display name that equals the service name apart from case
     * as the service name itself. WinSW installs `Tabularr` for the id `tabularr`, and
     * Services then lists `tabularr`, measured on a Windows 11 lab clone on 2026-11-02.
     */
    public function testTheServiceDisplayNameIsMoreThanTheIdInAnotherCase(): void
    {
        $template = (string) file_get_contents($this->repoRoot() . '/deploy/windows/tabularr.xml');

        preg_match('#<id>([^<]+)</id>#', $template, $id);
        preg_match('#<name>([^<]+)</name>#', $template, $name);
        $serviceId = $id[1] ?? '';
        $displayName = $name[1] ?? '';
        self::assertNotSame('', $serviceId, 'No <id> in tabularr.xml.');
        self::assertNotSame('', $displayName, 'No <name> in tabularr.xml.');
        self::assertNotSame(
            strtolower($serviceId),
            strtolower($displayName),
            'The service display name must differ from its id by more than case, or Services '
            . 'shows the id instead.',
        );
    }
}
