<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Library\Release\ReleaseFacts;
use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Services\ServarrReleaseTargetFactory;
use App\Connections\Servarr\Models\ServarrQualityChoice;
use App\Connections\Servarr\Models\ServarrReleaseTarget;
use App\Connections\Servarr\Models\ServarrTypeMeta;

/** Remote records with intentionally different quality IDs between services. */
final class ReleaseEditFixtureFactory
{
    public static function target(string $type = 'sonarr', int $id = 1, int $version = 1, bool $repack = false): ServarrReleaseTarget
    {
        $meta = ServarrTypeMeta::forType($type);
        assert($meta !== null);
        $context = new ServarrContext($meta, '/media', 'http://' . $type, 'test-key', $type === 'sonarr' ? 1 : 2, ucfirst($type));
        $quality = ['id' => $type === 'sonarr' ? 20 : 30,
            'name' => $type === 'sonarr' ? 'Bluray-1080p Remux' : 'Remux-1080p',
            'source' => 'bluray', 'resolution' => 1080, 'modifier' => 'remux'];
        $choice = new ServarrQualityChoice($quality['name'], $quality);
        $file = ServarrApiFile::fromApiData(['id' => 100 + $id, 'path' => '/media/' . $id . '.mkv',
            $meta->idField => 8, 'releaseGroup' => 'REMOTE-' . $id, 'edition' => 'Extended',
            'quality' => ['quality' => $quality, 'revision' => ['version' => $version, 'real' => 4, 'isRepack' => $repack]]], $meta->idField);
        return (new ServarrReleaseTargetFactory())->create($id, $context, $file, [$choice->key() => $choice]);
    }

    public static function local(): ReleaseFacts
    {
        return new ReleaseFacts('webdl', 720, 'WEBDL-720p', 'nf', 'PARSED', null, false, false, null);
    }
}
