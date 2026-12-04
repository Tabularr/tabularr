<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * `secure_transport` is the one {@see \App\Core\Http\HttpClient} option that overrides
 * the operator's own certificate policy, so who may set it is a decision rather than a
 * convention.
 *
 * Settings, Security lets an operator relax certificate validation, which exists because
 * a Servarr box on a LAN often carries a self-signed certificate. The two update calls,
 * the icon proxy, and Online Presets address fixed public hosts written into this app rather than an
 * address an operator configured, so that leniency has nothing to say about them, and
 * they pin https and verify regardless of the policy.
 *
 * The option is one array key, so another caller costs one line and no review would
 * necessarily see it. This walks the tree instead, which is what makes the invariant in
 * `HttpClient`'s docblock a build failure rather than a sentence.
 */
final class SecureTransportCallersTest extends TestCase
{
    /**
     * Every file in `src/` entitled to set the option, repository-relative.
     *
     * Adding one here is the decision. It means the address being fetched is written
     * into this app rather than configured by an operator.
     *
     * @var list<string>
     */
    private const array ENTITLED = [
        'src/MediaTable/OnlinePresets/OnlinePresetClient.php',
        'src/Updates/UpdateFeed.php',
        'src/Updates/UpdateInstaller.php',
        'src/Web/Controllers/IconProxyController.php',
    ];

    public function testOnlyTheEntitledCallersSetSecureTransport(): void
    {
        self::assertSame(self::ENTITLED, self::filesThatSet('secure_transport'));
    }

    /**
     * A preview sends nothing but what sets `public_catalog`, so a second caller is a request
     * a preview makes without being asked.
     */
    public function testOnlyTheIconProxySetsPublicCatalog(): void
    {
        self::assertSame(['src/Web/Controllers/IconProxyController.php'], self::filesThatSet('public_catalog'));
    }

    /** The option still reaches the transport by that name, so the walk above is not blind. */
    public function testTheTransportStillReadsTheOptionByThatName(): void
    {
        $client = (string) file_get_contents(self::appRoot() . '/Core/Http/HttpClient.php');

        self::assertStringContainsString("\$options['secure_transport']", $client);
    }

    /**
     * The files under `src/` holding an array entry that sets the option, sorted.
     *
     * The pattern is the assignment rather than the bare name, so a docblock naming the
     * option does not read as a caller.
     *
     * @return list<string>
     */
    private static function filesThatSet(string $option): array
    {
        $root = self::appRoot();
        $found = [];

        /** @var iterable<SplFileInfo> $files */
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $contents = (string) file_get_contents($file->getPathname());
            if (preg_match("/'{$option}'\\s*=>/", $contents) !== 1) {
                continue;
            }
            $found[] = 'src/' . str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        }

        sort($found);

        return $found;
    }

    private static function appRoot(): string
    {
        return dirname(__DIR__, 4) . '/src';
    }
}
