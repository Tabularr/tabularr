<?php

declare(strict_types=1);

namespace App\Web\Help;

use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * Reads the help pages `tools/build-help.php` writes into the program folder's `help/`.
 *
 * The index is read on first use and kept for the life of the process. It is read again when
 * its modification time changes, so a page rebuilt in a checkout shows on reload. A page's
 * fragment is read when the page opens. See docs/HELP_PAGES.md.
 */
final class HelpPages
{
    /** Every help address starts here, and the path after it is the website's own. */
    public const string PREFIX = '/help';

    /** The website's sections the app ships. The API section stays on the website. */
    public const array SECTIONS = ['guides', 'manual'];

    /** The website's address, which a link to a page the app does not ship points at. Empty renders such a link as its text. */
    public const string WEBSITE = '';

    public const string INDEX_FILE = 'index.json';

    /** Each page's text by its path, which a search reads and no page does. */
    public const string SEARCH_FILE = 'search.json';

    /** The index's shape. The build writes it and this class refuses any other. */
    public const int FORMAT = 4;

    /** The command that builds the folder in a checkout. */
    public const string BUILD_COMMAND = 'php tools/build-help.php --out=help';

    private const array THEMES = ['dark', 'light'];

    private const string SHOT_FILE = '/^[a-z0-9]+(?:-[a-z0-9]+)*\.jpg$/';

    private ?HelpIndex $index = null;

    private int $indexTime = 0;

    /**
     * @param string $dir The built folder, `help/` at the program folder's root.
     */
    public function __construct(
        private readonly string $dir,
    ) {}

    /**
     * Every shipped page, or a failure when the folder is missing or its index does not parse.
     *
     * @return Result<HelpIndex>
     */
    public function index(): Result
    {
        $file = $this->dir . '/' . self::INDEX_FILE;
        clearstatcache(true, $file);
        $time = is_file($file) ? filemtime($file) : false;
        if ($time === false) {
            return Result::fileNotFoundFailure('No help pages are built at ' . LogText::path($this->dir));
        }
        if ($this->index !== null && $time === $this->indexTime) {
            return Result::successWithObject($this->index);
        }

        $json = file_get_contents($file);
        $data = $json === false ? null : Json::decodeValue($json, $error);
        $index = is_array($data) && ($data['format'] ?? null) === self::FORMAT ? HelpIndex::fromArray($data) : null;
        if ($index === null) {
            return Result::invalidJsonFailure('The help index at ' . LogText::path($file) . ' is not a format ' . self::FORMAT . ' index: ' . ($error ?? 'it has another shape'));
        }

        $this->index = $index;
        $this->indexTime = $time;

        return Result::successWithObject($index);
    }

    /**
     * One page with its body, by its path such as `guides/your-library/add-a-library`. A group's
     * own page has the group's path, such as `manual/subtitle-tasks`.
     *
     * A path the index does not hold is a not-found failure, so no request names a file.
     *
     * @return Result<HelpPage>
     */
    public function page(string $path): Result
    {
        $index = $this->index();
        if ($index->isFailure()) {
            return $index;
        }

        $entry = $index->getValue()->find($path);
        if ($entry === null) {
            return Result::fileNotFoundFailure('No help page has the path ' . LogText::path($path), LogLevel::Notice);
        }

        $file = $this->dir . '/pages/' . $entry->path . '.html';
        $html = is_file($file) ? file_get_contents($file) : false;
        if ($html === false) {
            return Result::fileNotFoundFailure('The help page ' . LogText::path($entry->path) . ' has no fragment at ' . LogText::path($file));
        }

        return Result::successWithObject(new HelpPage($entry, $html));
    }

    /**
     * The pages that hold every word of a search. The text is read for each search and not kept,
     * because it is larger than the index and few processes are ever asked.
     *
     * @return Result<list<HelpSearchHit>>
     */
    public function search(string $query): Result
    {
        $index = $this->index();
        if ($index->isFailure()) {
            return $index;
        }
        if (HelpSearch::words($query) === []) {
            return Result::successWithArray([]);
        }

        $file  = $this->dir . '/' . self::SEARCH_FILE;
        $json  = is_file($file) ? file_get_contents($file) : false;
        $texts = $json === false ? null : Json::decodeValue($json, $error);
        if (!is_array($texts)) {
            return Result::invalidJsonFailure('The text of the help pages cannot be read from ' . LogText::path($file) . ': ' . ($error ?? 'it is missing or no list'));
        }

        $byPath = [];
        foreach ($texts as $path => $text) {
            $byPath[(string) $path] = Cast::toString($text);
        }

        return Result::successWithArray((new HelpSearch($byPath))->hits($index->getValue(), $query));
    }

    /**
     * The topics the shipped pages claim, or none when the folder cannot be read.
     *
     * The layout asks on every request, so a missing folder answers with no button rather than
     * a log line per page. The Help page and the help addresses report the failure.
     */
    public function topics(): HelpTopics
    {
        $index = $this->index();

        return $index->isSuccess() ? new HelpTopics($index->getValue()->topics()) : HelpTopics::none();
    }

    /**
     * The file of a shot the build copied, or null for a theme or a name it never writes.
     */
    public function shotFile(string $theme, string $file): ?string
    {
        if (!in_array($theme, self::THEMES, true) || preg_match(self::SHOT_FILE, $file) !== 1) {
            return null;
        }
        $path = $this->dir . '/shots/' . $theme . '/' . $file;

        return is_file($path) ? $path : null;
    }
}
