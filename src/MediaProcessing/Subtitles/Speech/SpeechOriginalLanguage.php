<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\RowCast;

/**
 * The original language of the film or series a media file belongs to, as a two-letter code,
 * from what Tabularr already holds: the language a metadata provider such as TMDB or TheTVDB
 * gave for the title first, in the order the matches were made, and the title's merged details
 * after them. It reads nothing from a provider.
 */
class SpeechOriginalLanguage
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly LanguageUtils $languages,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The original language of this media file's title, or an empty string when no source gave one.
     *
     * @return Result<string>
     */
    public function of(int $mediaFileId): Result
    {
        $provider = $this->runner->fetchOne(
            'SELECT mp.original_language_code, mp.original_language
               FROM media_files mf
               JOIN media_items mi ON mi.id = mf.media_item_id
               JOIN metadataprovider_titles mp ON mp.media_title_id = mi.media_title_id
              WHERE mf.id = :id AND (mp.original_language_code IS NOT NULL OR mp.original_language IS NOT NULL)
              ORDER BY mp.id',
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'Read the original language a metadata provider gave',
            self::category(),
        );
        if ($provider->isFailure()) {
            return $provider;
        }
        $row = $provider->getValue();
        if ($row !== null) {
            $code = RowCast::nullableString($row['original_language_code']);
            $name = $code === null ? RowCast::nullableString($row['original_language']) : $this->languages->nameFromProviderCode($code);
            $language = $this->languages->normalizeToIso2($name);
            if ($language !== null) {
                return Result::successWithString($language, 'A metadata provider gave the original language.', LogLevel::Debug);
            }
        }

        $details = $this->runner->fetchOne(
            'SELECT d.original_language
               FROM media_files mf
               JOIN media_items mi ON mi.id = mf.media_item_id
               JOIN media_title_details d ON d.media_title_id = mi.media_title_id
              WHERE mf.id = :id',
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'Read the original language of a title',
            self::category(),
        );
        if ($details->isFailure()) {
            return $details;
        }
        $merged = $details->getValue();
        $language = $merged === null ? null : $this->languages->normalizeToIso2(RowCast::nullableString($merged['original_language']));

        return $language === null
            ? Result::successWithString('', 'No source gave the original language.', LogLevel::Debug)
            : Result::successWithString($language, 'The title details give the original language.', LogLevel::Debug);
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
