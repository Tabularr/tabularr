<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\NameMark;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\DetailsKept;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\MetadataProviderDetailsSwitch;
use App\MetadataProvider\Support\MetadataProviderDetailFields;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\DeleteProviderDetailsSystemTask;

/**
 * What a save of a TMDB or TheTVDB connection does when it changes {@see DetailsKept::SETTING}.
 *
 * Detailed makes every title the connection holds due within the daily refresh's spread, so the
 * details arrive over the next weeks. Standard queues Delete Provider Details, which the dialog
 * asks about first with the count {@see keptRows()} gives.
 */
readonly class ProviderDetailsChange
{
    public function __construct(
        private ConnectionRepository $repository,
        private MetadataProviderDetailsSwitch $details,
        private TaskHandler $taskHandler,
        private TaskRegistry $taskRegistry,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * Acts on a saved change of Details to Keep, and says what it did as sentences for the save's
     * notice, or none when the setting did not change.
     *
     * @return list<string>
     */
    public function afterSave(DetailsKept $before, DetailsKept $after, string $configKey, string $name): array
    {
        if ($before === $after) {
            return [];
        }
        if ($after === DetailsKept::Standard) {
            $launched = $this->taskHandler->launch([
                'task_key'       => $this->taskRegistry->keyFor(DeleteProviderDetailsSystemTask::class),
                'target_paths'   => [],
                'target_summary' => $name,
                'trigger_source' => 'manual',
            ])->log($this->resultHandler, __METHOD__);

            return [$launched->isSuccess()
                ? sprintf(NameMark::fromStars('*Delete Provider Details* is queued to delete the details %s kept.'), $name)
                : sprintf(NameMark::fromStars('The details %s kept stay until *Delete Provider Details* runs, because it could not be queued. The log says why.'), $name)];
        }
        $id = $this->repository->getIdByConfigKey($configKey)->log($this->resultHandler, __METHOD__);
        if ($id->isFailure() || $id->getValue() === 0) {
            return [];
        }
        $moved = $this->details->turnedOn($id->getValue(), new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure() || $moved->getValue() === 0) {
            return [];
        }

        return [sprintf(
            'Tabularr asks %s again about %s over the next %d days, a share each day, and keeps their details.',
            $name,
            CountFormatter::withNoun($moved->getValue(), 'title', 'titles'),
            SettingsRegistry::METADATA_PROVIDER_REFETCH_SPREAD_DAYS,
        )];
    }

    /** The name each field of a Details group goes by in a sentence. */
    private const array FIELD_NOUNS = [
        'keywords'  => 'keywords',
        'companies' => 'companies',
        'ratings'   => 'ratings',
        'lists'     => 'official lists',
    ];

    /**
     * What a save that turns Details to Keep to Standard deletes, as the dialog says it before it
     * asks, such as "Saving deletes the 12,400 rows of keywords, companies, ratings, and the other
     * details that TMDB keeps."
     */
    public static function deletionSentence(Connection $connection, int $rows): string
    {
        $fields = MetadataProviderDetailFields::fieldsFor($connection->type);
        $nouns = array_values(array_intersect_key(self::FIELD_NOUNS, array_flip($fields)));
        if (array_diff($fields, array_keys(self::FIELD_NOUNS)) !== []) {
            $nouns[] = 'the other details';
        }

        return sprintf(
            'Saving deletes %s of %s that %s keeps. A task deletes them while you go on working, and choosing Detailed again fills them in again in the background.',
            'the ' . CountFormatter::withNoun($rows, 'row', 'rows'),
            ListWords::joined($nouns),
            $connection->name,
        );
    }

    /**
     * The rows a connection keeps in its Details group, which turning Detailed off deletes.
     *
     * @return Result<int>
     */
    public function keptRows(string $configKey): Result
    {
        $id = $this->repository->getIdByConfigKey($configKey);
        if ($id->isFailure()) {
            return $id;
        }

        return $id->getValue() === 0
            ? Result::successWithInt(0, 'The connection holds no rows yet.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : $this->details->keptRows($id->getValue());
    }
}
