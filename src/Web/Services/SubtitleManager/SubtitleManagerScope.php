<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\Web\Http\Request;

/**
 * What Edit Subtitles was opened on: a list of files, or one folder.
 *
 * The modal carries it into each request it makes, so the tree, a file's details and the
 * preview all answer for the same scope. `openedFileIds` are the subtitle files the person
 * opened, and `openedTrackKeys` the embedded tracks, by {@see SubtitleSource::key()}, which
 * the first tree checks and shows. No later request carries them, so a refresh checks nothing.
 */
final readonly class SubtitleManagerScope
{
    /**
     * @param list<int> $fileIds
     * @param list<int> $openedFileIds
     * @param list<string> $openedTrackKeys
     * @param bool $keepsOrder Whether the tree lists the videos in the order of `$fileIds`, and not by path.
     */
    private function __construct(
        public array $fileIds,
        public string $folderPath,
        public array $openedFileIds = [],
        public array $openedTrackKeys = [],
        public bool $keepsOrder = false,
    ) {}

    /**
     * The scope a request names with `folder_path`, or else with `file_ids[]`, with the subtitle
     * files it opens on in `opened_ids[]` and the embedded tracks in `opened_keys[]`.
     */
    public static function fromRequest(Request $request): self
    {
        $opened = self::ids($request, 'opened_ids');
        $tracks = self::trackKeys($request);
        $folder = trim($request->getStringQuery('folder_path'));
        if ($folder !== '') {
            return new self([], $folder, $opened, $tracks);
        }

        return new self(self::ids($request, 'file_ids', SettingsRegistry::SUBTITLE_MANAGER_MAX_VIDEOS + 1), '', $opened, $tracks, $request->getStringQuery('keep_order') === '1');
    }

    /**
     * The embedded track keys `opened_keys[]` names, such as `embedded:12:uid:9876`, in their
     * order and without repeats. Any other value is dropped, because an external file is
     * opened by its id.
     *
     * @return list<string>
     */
    private static function trackKeys(Request $request): array
    {
        $keys = [];
        foreach ((array) $request->getQueryParam('opened_keys', []) as $value) {
            $key = is_string($value) ? trim($value) : '';
            if (preg_match('/^embedded:[1-9][0-9]*:(?:uid:[0-9A-Za-z]+|order:[0-9]+)$/D', $key) === 1) {
                $keys[$key] = $key;
            }
        }

        return array_values($keys);
    }

    /**
     * The positive ids a list parameter names, in its order and without repeats, at most `$most`.
     *
     * The tree reads the first {@see SettingsRegistry::SUBTITLE_MANAGER_MAX_VIDEOS} files and asks
     * only whether there are more, so the scope's files stop one past that, and the list is
     * walked only that far, which keeps a selection of a whole library from being copied.
     *
     * @return list<int>
     */
    private static function ids(Request $request, string $name, int $most = PHP_INT_MAX): array
    {
        $ids = [];
        foreach ((array) $request->getQueryParam($name, []) as $value) {
            $id = Cast::toInt($value, 0);
            if ($id > 0 && !isset($ids[$id])) {
                $ids[$id] = $id;
                if (count($ids) >= $most) {
                    break;
                }
            }
        }

        return array_values($ids);
    }

    /**
     * The same scope, on other files, keeping the subtitle files and the tracks it opens on.
     *
     * @param list<int> $fileIds
     */
    public function withFiles(array $fileIds): self
    {
        return new self($fileIds, '', $this->openedFileIds, $this->openedTrackKeys, $this->keepsOrder);
    }

    /**
     * The same scope with its videos listed in the order of its files, as a Review of New Subtitles
     * opens it, so the tree and its walk follow the order of the page. A folder lists by path.
     */
    public function keepingOrder(): self
    {
        return new self($this->fileIds, $this->folderPath, $this->openedFileIds, $this->openedTrackKeys, true);
    }

    /**
     * The scope an editor opens on for a staged output: its video, or the folder of its subtitle
     * file, with that file or the video's embedded tracks checked.
     *
     * @param list<int> $videoIds
     * @param list<int> $openedFileIds
     * @param list<string> $openedTrackKeys
     */
    public static function opening(array $videoIds, string $folder, array $openedFileIds, array $openedTrackKeys): self
    {
        return new self($folder === '' ? $videoIds : [], $folder, $openedFileIds, $openedTrackKeys);
    }

    public static function ofFiles(int ...$fileIds): self
    {
        return new self(array_values($fileIds), '');
    }

    /**
     * The same scope, opened on the subtitle files among `$fileIds`.
     *
     * @param list<int> $fileIds
     */
    public function openedOn(array $fileIds): self
    {
        return new self($this->fileIds, $this->folderPath, $fileIds, $this->openedTrackKeys, $this->keepsOrder);
    }

    public function isFolder(): bool
    {
        return $this->folderPath !== '';
    }

    public function isEmpty(): bool
    {
        return $this->folderPath === '' && $this->fileIds === [];
    }

    /**
     * The scope as query parameters, for the requests the modal makes.
     *
     * A scope read from a request names at most one file more than the tree reads, so a
     * selection of the whole library does not fill the dialog's markup with ids no request reads.
     * A scope of the files a mixed selection resolved to is cut the same way here.
     *
     * @return array<string, string|list<int>>
     */
    public function query(): array
    {
        return $this->isFolder()
            ? ['folder_path' => $this->folderPath]
            : ['file_ids' => array_slice($this->fileIds, 0, SettingsRegistry::SUBTITLE_MANAGER_MAX_VIDEOS + 1), ...($this->keepsOrder ? ['keep_order' => '1'] : [])];
    }

    /** The scope as a query string, `file_ids[]` repeated, with `keep_order` when it keeps their order, or one `folder_path`. */
    public function queryString(): string
    {
        return http_build_query($this->query(), '', '&', PHP_QUERY_RFC3986);
    }
}
