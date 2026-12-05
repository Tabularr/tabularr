<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Holds every whole compose file a guide asks a person to paste to the compose file that comes with
 * Tabularr, `deploy/docker/compose.yaml`, line for line and in its order, because a newcomer builds the
 * install from the guide's copy alone. The guides' files once left out `init: false` and the `user:` line,
 * put the keys in another order, and two of them kept `/data` in a folder where the shipped file uses the
 * volume `tabularr-data`. {@see PodmanGuideQuadletTest} holds the rootless Podman guide's quadlet the same way.
 *
 * The comparison reads each key, each list item, and each key or list item that a `#` turns off, with its
 * indentation, and leaves out every comment that only explains, because the guides explain their lines in
 * the page instead. A line may differ only where the guide says why in its own words, which {@see EXPLAINED}
 * lists with the sentence that says it, and a block a guide adds, such as the reverse proxy's Traefik
 * service, stands in {@see ADDED} with its sentence too.
 */
final class DockerGuideComposeTest extends TestCase
{
    private const string GUIDES = __DIR__ . '/../../../site/content/guides/getting-started/';

    private const string SHIPPED = __DIR__ . '/../../../deploy/docker/compose.yaml';

    private const array IMAGE = ['    image: ghcr.io/tabularr/tabularr:latest', '    image: <the image from the download page>', 'Put the image the download page names in `image`'];

    private const array PUID = [
        ['      # PUID: "1000"', '      PUID: "1000"', 'Tabularr runs as the account `PUID` and `PGID` name'],
        ['      # PGID: "1000"', '      PGID: "1000"', 'Tabularr runs as the account `PUID` and `PGID` name'],
    ];

    private const array LOCAL_PORT = ['      - "0.0.0.0:7676:7676"', '      - "127.0.0.1:7676:7676"', '`127.0.0.1:7676:7676` lets only this'];

    /**
     * For each guide, the lines its compose file may write differently, each as the shipped line, the
     * guide's line, and the sentence of the guide that tells the reader why.
     */
    private const array EXPLAINED = [
        'install-with-docker.md' => [
            self::IMAGE,
            ['      # - /srv/media:/media', '      - /srv/media:/media', 'your own library folder in place of `/srv/media`'],
            ...self::PUID,
        ],
        'behind-a-reverse-proxy.md' => [
            ['    image: ghcr.io/tabularr/tabularr:latest', '    image: <the image from the download page>', 'Open that compose file and add the `labels`'],
            ['      # - /srv/media:/media', '      - /srv/media:/media', 'Keep the `PUID`, `PGID`, and library folder you set there'],
            ['      # PUID: "1000"', '      PUID: "1000"', 'Keep the `PUID`, `PGID`, and library folder you set there'],
            ['      # PGID: "1000"', '      PGID: "1000"', 'Keep the `PUID`, `PGID`, and library folder you set there'],
        ],
        'docker-desktop-on-a-mac.md' => [
            ['    image: ghcr.io/tabularr/tabularr:latest', '    image: <the image from the download page>', 'put the image the download page names in `image`'],
            self::LOCAL_PORT,
            ['      # - /srv/media:/media', '      - ~/Movies:/media', 'put your library folder in place of `~/Movies`'],
        ],
        'docker-desktop-on-windows.md' => [
            ['    image: ghcr.io/tabularr/tabularr:latest', '    image: <the image from the download page>', 'put the image the download page names in `image`'],
            self::LOCAL_PORT,
            ['      # - /srv/media:/media', '      - C:/Media:/media', 'put your library folder in place of `C:/Media`'],
        ],
    ];

    /** For each guide, the first line of each block its compose file adds, with the sentence that says why. */
    private const array ADDED = [
        'behind-a-reverse-proxy.md' => [
            ['    labels:', 'add the `labels` to Tabularr and the `traefik` service below it'],
            ['  traefik:', 'add the `labels` to Tabularr and the `traefik` service below it'],
        ],
    ];

    /** @return iterable<string, array{string}> */
    public static function guides(): iterable
    {
        foreach (array_keys(self::EXPLAINED) as $guide) {
            yield $guide => [$guide];
        }
    }

    #[DataProvider('guides')]
    public function testTheGuideComposeFileIsTheShippedFileLineForLine(string $guide): void
    {
        $page    = (string) file_get_contents(self::GUIDES . $guide);
        $shipped = $this->lines((string) file_get_contents(self::SHIPPED));
        foreach (self::EXPLAINED[$guide] as [$from, $to, $because]) {
            self::assertContains($from, $shipped, "The shipped compose file no longer has the line {$from}, so this test's list of explained lines is out of date.");
            if (str_contains($page, $because)) {
                $shipped = array_map(static fn(string $line): string => $line === $from ? $to : $line, $shipped);
            }
        }

        $files = $this->composeFiles($page);
        self::assertNotSame([], $files, "{$guide} should give a whole compose file.");
        foreach ($files as $index => $file) {
            $lines = $this->lines($file);
            foreach (self::ADDED[$guide] ?? [] as [$first, $because]) {
                if (str_contains($page, $because)) {
                    $lines = $this->without($lines, $first);
                }
            }
            self::assertSame(
                $shipped,
                $lines,
                "Compose file " . ($index + 1) . " of {$guide} differs from deploy/docker/compose.yaml in a line the guide does not explain, so an install made from the guide differs from one made from the shipped file.",
            );
        }
    }

    /**
     * A newcomer meets `init: false`, the `user:` line, and the volume `tabularr-data` in the file, so the page
     * says what each is for, in a fold an experienced reader passes by.
     */
    #[DataProvider('guides')]
    public function testTheGuideExplainsTheLinesANewcomerWouldNotKnow(string $guide): void
    {
        $page = (string) file_get_contents(self::GUIDES . $guide);
        preg_match_all('/<!-- fold [^\n]*-->\n(.*?)<!-- \/fold -->/s', $page, $folds);
        $folded = implode("\n", $folds[1]);

        foreach (['`init: false`', '`# user: "568:568"`', '`container_name: tabularr`'] as $line) {
            self::assertStringContainsString($line, $folded, "{$guide} explains {$line} in no fold.");
        }
        self::assertStringContainsString('`tabularr-data`', $page, "{$guide} does not say what the volume tabularr-data is.");
    }

    /** The shipped file has the lines this test was written for, so a copy without them fails. */
    public function testTheComparisonReadsTheInitTheUserAndTheVolume(): void
    {
        $shipped = $this->lines((string) file_get_contents(self::SHIPPED));

        foreach (['    init: false', '    # user: "568:568"', '      - tabularr-data:/data', 'volumes:', '  tabularr-data:', '      # TABULARR_CLAIM_CODE: "1"'] as $line) {
            self::assertContains($line, $shipped);
        }
        self::assertNotContains('# Guide: https://tabularr.com/guides/getting-started/install-with-docker', $shipped, 'A comment that only explains is not a line of the file.');
    }

    /** @return list<string> The whole compose files a page gives, whose first service is Tabularr's. */
    private function composeFiles(string $page): array
    {
        preg_match_all('/```yaml title="compose\.yaml"\n(services:\n  tabularr:\n.*?)```/s', $page, $found);

        return array_map(static fn(string $file): string => (string) preg_replace('/\[\[(.*?)\]\]/', '$1', $file), $found[1]);
    }

    /**
     * The keys and list items of a compose file in order, with their indentation, and each key or list item
     * a `#` turns off written as `# key: value`. A comment that only explains, and every blank line, is left
     * out, and so is every comment at the start of a line, which names no setting.
     *
     * @return list<string>
     */
    private function lines(string $file): array
    {
        $lines = [];
        foreach (explode("\n", str_replace("\r\n", "\n", $file)) as $line) {
            $line = rtrim($line);
            if (preg_match('/^(\s*)#\s*(.*)$/', $line, $match) === 1) {
                if ($match[1] !== '' && preg_match('/^(?:- \S.*|[A-Za-z_][A-Za-z0-9_]*:(?: .*)?)$/', $match[2]) === 1) {
                    $lines[] = $match[1] . '# ' . $match[2];
                }
            } elseif (trim($line) !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * The lines without the block that starts with `$first` and every line under it.
     *
     * @param list<string> $lines
     * @return list<string>
     */
    private function without(array $lines, string $first): array
    {
        $start = array_search($first, $lines, true);
        self::assertIsInt($start, "The block {$first} that the guide says it adds is not in its file.");
        $depth = strlen($first) - strlen(ltrim($first));
        $end   = $start + 1;
        while ($end < count($lines) && strlen($lines[$end]) - strlen(ltrim($lines[$end])) > $depth) {
            $end++;
        }
        array_splice($lines, $start, $end - $start);

        return $lines;
    }
}
