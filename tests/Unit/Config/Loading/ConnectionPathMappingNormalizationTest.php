<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Loading;

use App\Config\Loading\ConfigNormalizer;
use PHPUnit\Framework\TestCase;

/**
 * The single enforcement point for a connection's `path_mappings`.
 *
 * Everything that can write a mapping. The editor, a hand-edited config.json, a restored
 * settings bundle, the one-shot import out of the retired `connection_path_mappings`
 * table. Arrives here, so the rules below are the rules, full stop. The browser mirrors
 * the same normalization on blur (`normalizePathPrefix()` in settings-connections.js) for
 * the user's benefit; this is what actually decides what lands on disk.
 *
 * The dedupe is why normalization happens FIRST rather than after. `Z:` and `Z:/` are
 * one rule spelled two ways: normalize afterwards and both are stored, every lookup asks
 * the same question twice, and the editor shows a list that looks like two routes to one
 * place.
 */
final class ConnectionPathMappingNormalizationTest extends TestCase
{
    private function normalizer(): ConfigNormalizer
    {
        return new ConfigNormalizer();
    }

    /**
 * @param list<array<string, string>> $mappings
 * @return list<array{remote: string, local: string}>
 */
    private function normalize(array $mappings): array
    {
        $result = $this->normalizer()->normalizeConnections([
            'radarr' => [
                'type'          => 'radarr',
                'address'       => 'media-server.example.com',
                'port'          => 7878,
                'path_mappings' => $mappings,
            ],
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue()['radarr']->pathMappings;
    }

    public function testAConnectionWithNoMappingsNormalizesToAnEmptyList(): void
    {
        self::assertSame([], $this->normalize([]));
    }

    public function testTrailingSlashesAreDropped(): void
    {
        self::assertSame(
            [['remote' => '/srv/library/media', 'local' => 'Z:']],
            $this->normalize([['remote' => '/srv/library/media/', 'local' => 'Z:/']]),
        );
    }

    public function testBackslashesBecomeForwardSlashes(): void
    {
        self::assertSame(
            [['remote' => '/data/movies', 'local' => 'Z:/Videos/Anime']],
            $this->normalize([['remote' => '/data/movies', 'local' => 'Z:\\Videos\\Anime']]),
        );
    }

    /**
 * A UNC root is not a doubled separator. `//RaiDrive-Administrator/media` is one of
 * three live routes in production, and collapsing its leading pair would turn it into
 * `/RaiDrive-Administrator/media`. A path nothing can open, in a field whose failure
 * is silent.
 */
    public function testALeadingUncRootSurvives(): void
    {
        self::assertSame(
            [['remote' => '/srv/library/media', 'local' => '//RaiDrive-Administrator/media']],
            $this->normalize([['remote' => '/srv/library/media', 'local' => '//RaiDrive-Administrator/media/']]),
        );
    }

    public function testRepeatedInteriorSeparatorsCollapse(): void
    {
        self::assertSame(
            [['remote' => '/media/movies', 'local' => 'Z:/Videos']],
            $this->normalize([['remote' => '/media//movies', 'local' => 'Z://Videos']]),
        );
    }

    /** A root prefix is kept rather than emptied. An empty prefix is dropped entirely. */
    public function testARootPrefixIsNotEmptied(): void
    {
        self::assertSame(
            [['remote' => '/', 'local' => 'Z:']],
            $this->normalize([['remote' => '/', 'local' => 'Z:']]),
        );
    }

    /** The reason normalization runs before the duplicate check. */
    public function testRowsThatDifferOnlyInSpellingCollapseToOne(): void
    {
        self::assertSame(
            [['remote' => '/srv/library/media', 'local' => 'Z:']],
            $this->normalize([
                ['remote' => '/srv/library/media', 'local' => 'Z:'],
                ['remote' => '/srv/library/media/', 'local' => 'Z:\\'],
            ]),
        );
    }

    /**
 * A real configuration, and the case that must NOT be deduplicated: one
 * server tree reachable by three different local routes. Each is correct for part of
 * the library, and PathMapper tries all three.
 */
    public function testSeveralLocalRoutesToOneRemoteTreeAreAllKept(): void
    {
        self::assertSame(
            [
                ['remote' => '/srv/library/media', 'local' => 'Z:'],
                ['remote' => '/srv/library/media', 'local' => 'V:'],
                ['remote' => '/srv/library/media', 'local' => '//RaiDrive-Administrator/media'],
            ],
            $this->normalize([
                ['remote' => '/srv/library/media', 'local' => 'Z:'],
                ['remote' => '/srv/library/media', 'local' => 'V:'],
                ['remote' => '/srv/library/media', 'local' => '//RaiDrive-Administrator/media'],
            ]),
        );
    }

    public function testAHalfFilledRowIsDropped(): void
    {
        self::assertSame(
            [['remote' => '/data', 'local' => 'Z:']],
            $this->normalize([
                ['remote' => '/data', 'local' => 'Z:'],
                ['remote' => '/orphan', 'local' => ''],
                ['remote' => '', 'local' => 'V:'],
            ]),
        );
    }

    /** A hand-edited config.json can put anything here; nothing may fatal on it. */
    public function testGarbageIsIgnoredRatherThanFatal(): void
    {
        $result = $this->normalizer()->normalizeConnections([
            'radarr' => [
                'type'          => 'radarr',
                'address'       => 'media-server.example.com',
                'port'          => 7878,
                'path_mappings' => 'not-a-list',
            ],
        ]);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue()['radarr']->pathMappings);
    }
}
