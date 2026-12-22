<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Files\FileExtension;
use App\Core\Utils\PathNormalizer;
use App\Library\Rename\SidecarFiles;

/**
 * A subtitle file of a multi-episode video, which a split cuts with the video or sends to the
 * trash with it.
 *
 * `suffix` is the name after the video's stem, such as `.en.forced.srt`, which each part's
 * subtitle keeps after the part's own stem. A subtitle whose name does not start with the video's,
 * such as `English.srt` beside the only video of its folder, has its whole name as the suffix
 * after a dot. `subsFolder` names the `Subs` folder a subtitle is in, as it is spelled on disk,
 * and a part's subtitle then goes into that part's own folder in it, under the same name.
 * `cuttable` says whether Tabularr can move the file's times: the text formats SRT, WebVTT, ASS,
 * and SSA, PGS pictures, and VobSub pictures when the `.idx` and the `.sub` are both there.
 * `partner` is the other file of such a VobSub pair, which is cut with its `.idx`.
 */
final readonly class SplitSubtitleFile
{
    public function __construct(
        public string  $path,
        public string  $suffix,
        public bool    $cuttable,
        public ?string $partner = null,
        public ?string $subsFolder = null,
    ) {}

    /** Where the part's subtitle goes, for the part installed at this path. */
    public function partPath(string $partFinalPath): string
    {
        $stem = SidecarFiles::stem(basename($partFinalPath));

        return $this->subsFolder === null
            ? PathNormalizer::join(dirname($partFinalPath), $stem . $this->suffix)
            : PathNormalizer::join(dirname($partFinalPath), $this->subsFolder . '/' . $stem . '/' . basename($this->path));
    }

    /** Whether this is the `.sub` file of a VobSub pair, which the split cuts with its `.idx`. */
    public function isCutWithItsIndex(): bool
    {
        return $this->partner !== null && strtolower(FileExtension::of($this->path)) === 'sub';
    }
}
