<?php

declare(strict_types=1);

namespace Tests\Unit\Deployment;

use PHPUnit\Framework\TestCase;

/**
 * The app carries no path for an install made before 0.1.0-beta, so none comes back unnoticed.
 *
 * Three such paths were removed once every supported install had passed through 0.1.0-beta:
 * Windows Setup's offer to move a service off Local System, the removal of a claim code nobody
 * had entered with its notice and Events row, and the move of a Desktop install that had no
 * `server.listen` to this computer alone, with its notice, its Events row, its Status check, and
 * the Desktop window's dialog. A 0.1.0-beta install already runs its service as Network Service,
 * has no claim code unless one was turned on, and, as a Desktop install, stores `server.listen`,
 * so none of them can apply to it. This test reads every file that ships and fails on a name any of those paths used.
 */
final class PreBetaUpgradePathsTest extends TestCase
{
    /** The folders whose files ship in a package, an image, or an installer. */
    private const array SHIPPED = ['src', 'bin', 'deploy', 'desktop/src', 'web/assets/js'];

    /**
     * Each name a removed path used, with the path it belonged to.
     *
     * @var array<string, string>
     */
    private const array RETIRED_NAMES = [
        'RetiredClaimCode'         => 'the removal of a claim code nobody entered',
        'claim-code-removed'       => 'the removal of a claim code nobody entered',
        'ListenScopeNotice'        => 'the move of a Desktop install to this computer',
        'ListenScopeProvisioner'   => 'the move of a Desktop install to this computer',
        'ListenScopeDecision'      => 'the move of a Desktop install to this computer',
        'ListenScopeMove'          => 'the move of a Desktop install to this computer',
        'listen-scope-moved'       => 'the move of a Desktop install to this computer',
        'listen_move'              => 'the move of a Desktop install to this computer',
        'ServiceAccountOffer'      => 'Setup\'s offer to move a service off Local System',
        'OfferServiceAccountMove'  => 'Setup\'s offer to move a service off Local System',
        'MoveServiceAccount'       => 'Setup\'s offer to move a service off Local System',
        'ServiceAccount|'          => 'Setup\'s /SERVICEACCOUNT switch, which moved a kept service',
    ];

    public function testNoShippedFileNamesAPathForAnInstallFromBeforeTheBeta(): void
    {
        $root  = dirname(__DIR__, 3);
        $found = [];
        foreach (self::SHIPPED as $folder) {
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($items as $item) {
                if (!$item instanceof \SplFileInfo || !$item->isFile() || $item->getSize() > 2_000_000) {
                    continue;
                }
                $text = (string) file_get_contents($item->getPathname());
                foreach (self::RETIRED_NAMES as $name => $path) {
                    if (str_contains($text, $name)) {
                        $found[] = substr(str_replace('\\', '/', $item->getPathname()), strlen($root) + 1) . ' names ' . $name . ', from ' . $path;
                    }
                }
            }
        }

        self::assertSame([], $found, 'A path for installs made before 0.1.0-beta came back.');
    }
}
