<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Notify;

use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFileRenamer;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerPathContext;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerUpdateOptionsResolver;
use App\MediaServer\Notify\AskConnectionsOptionsResolver;
use App\MediaServer\Notify\MediaServerNotifyOptionsResolver;
use PHPUnit\Framework\TestCase;

/** The one box names every connection that takes the change, of either kind, and says why none does. */
final class AskConnectionsOptionsResolverTest extends TestCase
{
    public function testItNamesTheMediaManagerThenTheMediaServers(): void
    {
        $answer = $this->resolver('Sonarr Main', ['Plex', 'Living Room'])->resolve(['/tv/Show/E01.mkv']);

        self::assertSame([
            'enabled' => true,
            'label'   => 'Ask Connections to Rescan',
            'reason'  => '',
            'names'   => ['Sonarr Main', 'Plex', 'Living Room'],
        ], $answer);
    }

    public function testOneKindIsEnough(): void
    {
        self::assertSame(['Plex'], $this->resolver(null, ['Plex'])->resolve(['/tv/Show'])['names']);
        self::assertSame(['Sonarr Main'], $this->resolver('Sonarr Main', [])->resolve(['/tv/Show'])['names']);
    }

    public function testWithNeitherTheBoxIsDeadAndCarriesBothReasons(): void
    {
        $answer = $this->resolver(null, [])->resolve(['/tv/Show']);

        self::assertFalse($answer['enabled']);
        self::assertSame('No media manager connection has a root folder covering this selection. No media server.', $answer['reason']);
    }

    /** The rename takes its names from the media manager, so a media server alone offers none. */
    public function testTheRenameNeedsAMediaManager(): void
    {
        $servers = $this->resolver(null, ['Plex'])->resolveWithRename(['/tv/Show']);
        $both = $this->resolver('Sonarr Main', ['Plex'])->resolveWithRename(['/tv/Show']);

        self::assertTrue($servers['ask']['enabled']);
        self::assertFalse($servers['rename']['enabled']);
        self::assertNotSame('', $servers['rename']['reason']);
        self::assertTrue($both['rename']['enabled']);
    }

    /** Delete Title tells the media manager itself, so its box speaks for the media servers alone. */
    public function testABoxForTheMediaServersAloneLeavesTheMediaManagerOut(): void
    {
        $resolver = $this->resolver('Sonarr Main', ['Plex']);

        self::assertSame(['Plex'], $resolver->resolveMediaServers(['/tv/Show'])['names']);
        self::assertSame(['Sonarr Main', 'Plex'], $resolver->resolveWithUnmonitor(['/tv/Show'])['ask']['names']);
        self::assertTrue($resolver->resolveWithUnmonitor(['/tv/Show'])['unmonitor']['enabled']);
    }

    /** @param list<string> $servers */
    private function resolver(?string $manager, array $servers): AskConnectionsOptionsResolver
    {
        $contexts = self::createStub(MediaManagerPathContexts::class);
        $contexts->method('contextFor')->willReturn($manager === null ? null : new MediaManagerPathContext('sonarr', $manager, notifiesOnChanges: true));
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturnArgument(0);
        $renamer = self::createStub(MediaManagerFileRenamer::class);
        $renamer->method('types')->willReturn(['sonarr']);
        $notify = self::createStub(MediaServerNotifyOptionsResolver::class);
        $notify->method('resolve')->willReturn(['names' => $servers, 'reason' => $servers === [] ? 'No media server.' : '']);

        return new AskConnectionsOptionsResolver(
            new MediaManagerUpdateOptionsResolver($contexts, $titles, new MediaManagerFileRenamers(['sonarr' => $renamer])),
            $notify,
        );
    }
}
