<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPort;
use App\MediaManager\Models\MediaManagerLanguageFile;
use App\MediaManager\Models\MediaManagerLanguageVocabulary;

/**
 * Reads and corrects the audio languages a media manager records for a title's files.
 *
 * {@see MediaManagerFileLanguageEditors} holds one service per type. Languages cross the port
 * as ISO 639-1 codes, and the service maps them to its own vocabulary.
 */
interface MediaManagerFileLanguageEditor extends ConnectionPort
{
    /**
     * The files the media manager tracks for the title, or null when it could not be asked.
     *
     * @return list<MediaManagerLanguageFile>|null
     */
    public function languageFiles(string $titlePath): ?array;

    /** The languages the media manager holding the title can name, or null when it could not be asked. */
    public function languageVocabulary(string $titlePath): ?MediaManagerLanguageVocabulary;

    /**
     * Sets each file's languages to the ones the vocabulary names, and returns which files
     * each change covered and whether it held, or null when it could not be asked. A file
     * left with no language it can name is not sent and does not hold.
     *
     * @param list<array{fileId: int, languages: list<string>}> $changes Each file by the media manager's id, with ISO 639-1 codes, in the order they are sent.
     * @return list<array{fileIds: list<int>, success: bool}>|null
     */
    public function updateLanguages(string $titlePath, MediaManagerLanguageVocabulary $vocabulary, array $changes): ?array;
}
