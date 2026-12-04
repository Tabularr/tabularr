<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

use App\Config\Model\MediaKind;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * One refresh owed: the run that fills what a migration step or a service upgrade left empty.
 *
 * {@see self::$preset} is a `ScanGates` preset name or {@see self::REREAD_NAMES}. It is a
 * string because `App\Core` may not name `ScanGates`, and `OwedRefreshCatalogTest` holds every
 * declared name to the parser. See docs/HEALTH.md "Owed refreshes".
 */
final readonly class OwedRefresh
{
    /** The preset of a refresh that Re-read Names fills rather than a scan. */
    public const string REREAD_NAMES = 'reread-names';

    /**
     * @param string          $key        The row's key after `refresh.`, unique across every declaration.
     * @param string          $preset     The run that fills it.
     * @param list<MediaKind> $mediaKinds The kinds of library it affects. Empty means every library.
     * @param string          $title      A noun phrase naming the data.
     * @param string          $benefit    The sentences that say what the data is for.
     * @param OwedRefreshCost $cost       Whether the run asks before it starts.
     * @param string|null     $prerequisite One sentence naming a step to take before the run, or null.
     */
    public function __construct(
        public string          $key,
        public string          $preset,
        public array           $mediaKinds,
        public string          $title,
        public string          $benefit,
        public OwedRefreshCost $cost,
        public ?string         $prerequisite = null,
    ) {}

    /** Whether a library path of `$pathType` makes its library owe this refresh. */
    public function affectsPathType(?string $pathType): bool
    {
        return $this->mediaKinds === [] || in_array(MediaKind::fromPathType($pathType), $this->mediaKinds, true);
    }

    /**
     * The stored payload of a row that owes this refresh to `$libraryIds`.
     *
     * @param list<int> $libraryIds
     */
    public static function encodeLibraryIds(array $libraryIds): string
    {
        $ids = array_values(array_unique($libraryIds));
        sort($ids);

        return (string) Json::encodeValue($ids);
    }

    /**
     * The library ids a stored payload names. A payload that is no list of ids names none.
     *
     * @return list<int>
     */
    public static function decodeLibraryIds(?string $payloadJson, ?string &$problem): array
    {
        $problem = null;
        $jsonError = null;
        $decoded = $payloadJson === null ? null : Json::decodeValue($payloadJson, $jsonError);
        if ($jsonError !== null) {
            $problem = $jsonError;
        }
        if (!is_array($decoded)) {
            return [];
        }

        $ids = [];
        foreach ($decoded as $id) {
            $libraryId = Cast::toInt($id);
            if ($libraryId > 0) {
                $ids[] = $libraryId;
            }
        }

        return array_values(array_unique($ids));
    }
}
