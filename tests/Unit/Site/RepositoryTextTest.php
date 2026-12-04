<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\TestCase;
use Site\Content\ContentScanner;
use Site\Content\RepositoryText;
use Site\Releases\Releases;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\Site\WritesSiteContent;

/**
 * Text about the package repository waits until `releases.yaml` gives its address.
 */
final class RepositoryTextTest extends TestCase
{
    use WritesSiteContent;

    private const string SITE = __DIR__ . '/../../../site';

    private const string PAGE = "before\n<!-- repository -->\nlive\n<!-- until then -->\nwaiting\n<!-- /repository -->\nafter";

    public function testTheMarkedTextFollowsWhetherTheRepositoryIsLive(): void
    {
        self::assertSame("before\n\nlive\n\n\n\nafter", RepositoryText::apply(self::PAGE, true));
        self::assertSame("before\n\n\n\nwaiting\n\nafter", RepositoryText::apply(self::PAGE, false));
    }

    public function testTextWithNothingToSayUntilThenIsLeftOut(): void
    {
        $page = "before\n<!-- repository -->\nlive\n<!-- /repository -->\nafter";

        self::assertSame("before\n\nlive\n\nafter", RepositoryText::apply($page, true));
        self::assertSame("before\n\n\n\nafter", RepositoryText::apply($page, false));
    }

    public function testAMarkOutsideAPairIsAProblem(): void
    {
        self::assertSame([], RepositoryText::problems(self::PAGE));
        self::assertSame(['line 1 opens <!-- repository --> and nothing closes it'], RepositoryText::problems("<!-- repository -->\nlive"));
        self::assertSame(['line 1 has <!-- until then --> outside <!-- repository -->'], RepositoryText::problems('<!-- until then -->'));
        self::assertSame(['line 1 has <!-- /repository --> outside <!-- repository -->'], RepositoryText::problems('<!-- /repository -->'));
        self::assertSame(['line 2 opens <!-- repository --> inside another'], RepositoryText::problems("<!-- repository -->\n<!-- repository -->\n<!-- /repository -->"));
    }

    public function testASecondTurnInOnePairIsAProblem(): void
    {
        $page = "<!-- repository -->\na\n<!-- until then -->\nb\n<!-- until then -->\nc\n<!-- /repository -->\n";

        self::assertSame(['line 5 has a second <!-- until then --> in one pair'], RepositoryText::problems($page));
        self::assertSame([], RepositoryText::problems("<!-- repository -->\n<!-- until then -->\n<!-- /repository -->\n<!-- repository -->\n<!-- until then -->\n<!-- /repository -->"));
    }

    public function testTheSiteCheckReadsAHeldPageBothWays(): void
    {
        $page = static fn(string $live, string $waiting): string => "---\ntitle: A\ndescription: A page.\norder: 1\n---\n\n<!-- repository -->\n\n[x](#{$live})\n\n## Live\n\n<!-- until then -->\n\n[x](#{$waiting})\n\n## Waiting\n\n<!-- /repository -->\n";
        $group = "---\ntitle: G\norder: 1\n---\n";
        $links = function (string $live, string $waiting) use ($page, $group): string {
            $root = $this->writeSite(['guides/a/_group.md' => $group, 'guides/a/page.md' => $page($live, $waiting)]);

            return implode("\n", array_filter($this->contentChecker($root)->check(), static fn(string $problem): bool => str_contains($problem, 'has no such heading')));
        };

        self::assertSame('', $links('live', 'waiting'));
        self::assertStringContainsString('#waiting', $links('waiting', 'waiting'));
        self::assertStringContainsString('#live', $links('live', 'live'));
    }

    public function testAnAddressThatIsNotHttpsIsAProblem(): void
    {
        $data = Yaml::parseFile(self::SITE . '/content/releases.yaml');
        self::assertIsArray($data);

        self::assertSame(['releases.yaml has a "repository" that is not an https URL'], Releases::from(['repository' => 'http://packages.tabularr.com'] + $data));
    }

    public function testTheAddressInTheReleasesFileDecides(): void
    {
        $root = $this->writeSite(['guides/a/page.md' => "---\ntitle: A\n---\n" . self::PAGE, 'releases.yaml' => "repository: ''\n"]);
        self::assertFalse(Releases::repositoryIsLive($root . '/content'));
        self::assertStringContainsString('waiting', new ContentScanner($root . '/content')->body('guides/a/page.md'));

        file_put_contents($root . '/content/releases.yaml', "repository: https://packages.tabularr.com\n");
        self::assertTrue(Releases::repositoryIsLive($root . '/content'));
        $body = new ContentScanner($root . '/content')->body('guides/a/page.md');
        self::assertStringContainsString('live', $body);
        self::assertStringNotContainsString('waiting', $body);
    }

    /**
     * The release steps and the guides give the same commands, and only once the host serves them.
     */
    public function testTheLinuxStepsShowTheRepositoryOnlyOnceItIsLive(): void
    {
        $data = Yaml::parseFile(self::SITE . '/content/releases.yaml');
        self::assertIsArray($data);
        $setup = [
            'deb'      => ['debian-and-ubuntu', 'https://packages.tabularr.com/tabularr.sources'],
            'rpm'      => ['fedora-rocky-and-rhel', 'https://packages.tabularr.com/tabularr.repo'],
            'opensuse' => ['opensuse', 'https://packages.tabularr.com/tabularr-opensuse.repo'],
        ];

        foreach (['' => false, 'https://packages.tabularr.com' => true] as $address => $live) {
            $releases = Releases::from(['repository' => $address] + $data);
            self::assertInstanceOf(Releases::class, $releases, implode("\n", is_array($releases) ? $releases : []));
            foreach ($releases->platforms as $platform) {
                if (!isset($setup[$platform->id])) {
                    continue;
                }
                [$guide, $command] = $setup[$platform->id];
                $body              = RepositoryText::apply((string) file_get_contents(self::SITE . "/content/guides/getting-started/{$guide}.md"), $live);
                self::assertSame($live, str_contains($platform->steps(), $command), $platform->id);
                self::assertSame($live, str_contains($body, $command), $guide);
                self::assertStringNotContainsString('<!-- ', $platform->steps());
                // openSUSE's zypper installs the file only with the key, which comes with the repository.
                self::assertSame(!$live && $platform->id !== 'opensuse', str_contains($platform->steps(), 'folder you saved it in'), $guide);
                self::assertStringNotContainsString('--allow-unsigned-rpm', $platform->steps() . $body, 'zypper refuses the signed file with it as well.');
                self::assertSame($live && $platform->id === 'opensuse', str_contains($platform->steps(), 'rpm --import https://packages.tabularr.com/tabularr.asc'), $guide);
                if (!$live) {
                    self::assertStringNotContainsString('https://packages.tabularr.com', $platform->steps() . $body, "{$guide} names an address of the repository, which answers 404 until it is up.");
                }
            }
        }
    }
}
