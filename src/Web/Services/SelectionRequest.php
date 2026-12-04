<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\AppSettingsRepository;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\MediaTable\Presets\MediaControlRegistry;
use App\Web\Http\Request;

/** Applies the remembered library and reads the media selection body. */
final class SelectionRequest
{
    /** How many times its cap a list may run before {@see capped()} refuses the request unread. */
    public const int REFUSED_PAST_CAP = 4;

    /**
     * @return array{files: list<int>, folders: list<string>}
     */
    public static function read(Request $request, AppSettingsRepository $settings): array
    {
        $descriptor = MediaControlRegistry::descriptor('library');
        if ($descriptor !== null && !self::namesLibrary($request)) {
            $setting = $settings->getByKey((string) $descriptor['settingKey']);
            if ($setting->isSuccess()) {
                $row = $setting->getValue();
                self::applyRememberedLibrary($request, Cast::toString($row['value'] ?? ''));
            }
        }

        return self::body($request);
    }

    /**
     * Applies the remembered library and reads files, folders and titles from the body or the
     * query, for a dialog that is fetched with its selection and posts it back.
     *
     * @return array{files: list<int>, folders: list<string>, titles: list<int>}
     */
    public static function input(Request $request, AppSettingsRepository $settings): array
    {
        self::read($request, $settings);

        return [
            'files' => Cast::toPositiveIntList($request->getInputParam('files', []), unique: true),
            'folders' => array_values(array_unique(array_filter(
                array_map(static fn(mixed $value): string => trim(Cast::toString($value)), (array) $request->getInputParam('folders', [])),
                static fn(string $path): bool => $path !== '',
            ))),
            'titles' => Cast::toPositiveIntList($request->getInputParam('titles', []), unique: true),
        ];
    }

    /**
     * Reads the media selection body alone, for a request that keeps the library the table's
     * query names.
     *
     * @return array{files: list<int>, folders: list<string>}
     */
    public static function body(Request $request): array
    {
        return self::clean((array) $request->getBodyParam('files', []), (array) $request->getBodyParam('folders', []));
    }

    /**
     * Reads the media selection body cut to the caps before any value is read, for a request
     * that answers about at most `$maxFiles` files and `$maxFolders` folders. A list longer than
     * {@see REFUSED_PAST_CAP} times its cap is refused unread, so a body of any length costs
     * what a capped one does once it is decoded.
     *
     * @return Result<array{files: list<int>, folders: list<string>}>
     */
    public static function capped(Request $request, int $maxFiles, int $maxFolders): Result
    {
        $files = (array) $request->getBodyParam('files', []);
        $folders = (array) $request->getBodyParam('folders', []);
        if (count($files) > $maxFiles * self::REFUSED_PAST_CAP || count($folders) > $maxFolders * self::REFUSED_PAST_CAP) {
            return Result::invalidArgumentFailure(sprintf(
                'The request named %s files and %s folders, and a check takes at most %s files and %s folders.',
                CountFormatter::format(count($files)),
                CountFormatter::format(count($folders)),
                CountFormatter::format($maxFiles),
                CountFormatter::format($maxFolders),
            ), LogLevel::Notice);
        }

        return Result::successWithArray(self::clean(array_slice($files, 0, $maxFiles), array_slice($folders, 0, $maxFolders)));
    }

    /**
     * The positive file ids and the non-empty folder paths, each once, in the order sent.
     *
     * @param array<mixed> $files
     * @param array<mixed> $folders
     * @return array{files: list<int>, folders: list<string>}
     */
    private static function clean(array $files, array $folders): array
    {
        return [
            'files' => array_values(array_unique(array_filter(
                array_map(static fn(mixed $value): int => Cast::toInt($value), $files),
                static fn(int $id): bool => $id > 0,
            ))),
            'folders' => array_values(array_unique(array_filter(
                array_map(static fn(mixed $value): string => trim(Cast::toString($value)), $folders),
                static fn(string $path): bool => $path !== '',
            ))),
        ];
    }

    /**
     * Scopes a request that names no library to the remembered one.
     *
     * A library_ids the request carries is the library the table shows, and an empty one is
     * every library, so it stands. Only its absence falls back to the remembered library.
     */
    public static function applyRememberedLibrary(Request $request, string $remembered): void
    {
        $remembered = trim($remembered);
        if (!self::namesLibrary($request) && $remembered !== '' && $remembered !== '__all__') {
            $request->withQueryParam('library_ids', $remembered);
        }
    }

    /** Whether the request carries library_ids, an empty value included. */
    private static function namesLibrary(Request $request): bool
    {
        return $request->getQueryParam('library_ids') !== null;
    }
}
