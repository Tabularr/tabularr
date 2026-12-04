<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;

/**
 * Holds the quadlet that the rootless Podman guide asks a person to paste to the quadlet that comes
 * with Tabularr, `deploy/podman/tabularr.container`, line for line, because a newcomer builds the
 * install from the guide's copy alone. The guide's copy once lacked the five health check lines, so
 * an install made from it showed no health in `podman ps` while the shipped file's did.
 *
 * The comparison reads each section header, each directive, and each directive that a `#` turns
 * off, in order, and leaves the explaining comments out, because the guide explains its lines in a
 * table beside the file instead. A line may differ only where the guide says why in its own words,
 * which {@see EXPLAINED} lists with the sentence that says it.
 */
final class PodmanGuideQuadletTest extends TestCase
{
    private const string GUIDE = __DIR__ . '/../../../site/content/guides/getting-started/install-with-rootless-podman.md';

    private const string SHIPPED = __DIR__ . '/../../../deploy/podman/tabularr.container';

    /**
     * The lines the guide's quadlet may write differently, each as the shipped line, the guide's
     * line, and the sentence of the guide that tells the reader to change it.
     */
    private const array EXPLAINED = [
        ['Image=ghcr.io/tabularr/tabularr:latest', 'Image=<the image from the download page>', 'Put the image the download page names in `Image`'],
        ['# Volume=/srv/media:/media', 'Volume=/srv/media:/media', 'your own library folder in place of `/srv/media`'],
    ];

    public function testTheGuideQuadletIsTheShippedQuadletLineForLine(): void
    {
        $guide = (string) file_get_contents(self::GUIDE);
        $shipped = $this->lines((string) file_get_contents(self::SHIPPED));
        foreach (self::EXPLAINED as [$from, $to, $because]) {
            self::assertContains($from, $shipped, "The shipped quadlet no longer has the line {$from}, so this test's list of explained lines is out of date.");
            if (str_contains($guide, $because)) {
                $shipped = array_map(static fn(string $line): string => $line === $from ? $to : $line, $shipped);
            }
        }

        self::assertSame(
            $shipped,
            $this->lines($this->guideQuadlet($guide)),
            'The quadlet in install-with-rootless-podman.md differs from deploy/podman/tabularr.container, so an install made from the guide differs from one made from the shipped file.',
        );
    }

    /** The shipped quadlet has the health check this test was written for, so a copy without it fails. */
    public function testTheComparisonReadsTheHealthCheck(): void
    {
        $shipped = $this->lines((string) file_get_contents(self::SHIPPED));

        self::assertContains('HealthCmd=/usr/local/bin/frankenphp php-cli /app/deploy/docker/healthcheck.php', $shipped);
        self::assertNotSame($shipped, array_values(array_filter($shipped, static fn(string $line): bool => !str_starts_with($line, 'Health'))));
    }

    private function guideQuadlet(string $guide): string
    {
        preg_match_all('/```ini title="tabularr\.container"\n(\[Unit\].*?)```/s', $guide, $found);
        self::assertCount(1, $found[1], 'install-with-rootless-podman.md should give one whole quadlet.');

        return (string) preg_replace('/\[\[(.*?)\]\]/', '$1', $found[1][0]);
    }

    /**
     * The section headers and directives of a quadlet in order, with a directive a `#` turns off
     * written as `# Key=value`, and every other comment and every blank line left out.
     *
     * @return list<string>
     */
    private function lines(string $file): array
    {
        $lines = [];
        foreach (explode("\n", str_replace("\r\n", "\n", $file)) as $line) {
            $line = trim($line);
            if (preg_match('/^\[[A-Za-z]+\]$|^[A-Z][A-Za-z]*=/', $line) === 1) {
                $lines[] = $line;
            } elseif (preg_match('/^#\s*([A-Z][A-Za-z]*=\S.*)$/', $line, $match) === 1) {
                $lines[] = '# ' . $match[1];
            }
        }

        return $lines;
    }
}
