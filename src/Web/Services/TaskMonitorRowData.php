<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\StoredJsonProblem;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Staging\StagedDecisionReport;
use App\Tasks\Staging\StagedFileRole;

/** Decodes the stored values a task monitor row displays. */
final class TaskMonitorRowData
{
    /**
     * @param array<string, mixed> $file
     * @return Result<array<string, mixed>>
     */
    public static function fromRow(array $file): Result
    {
        $problems = [];
        $file['report'] = FileReport::fromJson(isset($file['report_json']) ? Cast::toString($file['report_json']) : null, $problem);
        // A rejected row says the task skips the file on later runs while the skip stands, read as Allow Again is.
        if ($file['report'] instanceof FileReport) {
            $file['report'] = StagedDecisionReport::shown($file['report'], isset($file['effect']) ? Cast::toString($file['effect']) : null, Cast::toInt($file['skip_stands'] ?? 0) === 1);
        }
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('runtime.job_files', 'report_json', Cast::toInt($file['id'] ?? 0), $problem, 'no report');
        }
        $trashRaw = Cast::toString($file['trash_copies_json'] ?? '');
        $jsonError = null;
        $copies = $trashRaw !== '' ? Json::decodeStored($trashRaw, $jsonError) : [];
        $file['trash_copies'] = is_array($copies) ? $copies : [];
        if ($jsonError !== null) {
            $problems[] = StoredJsonProblem::row('task_trash_copies', 'trash_copies_json', Cast::toInt($file['media_file_id'] ?? 0), $jsonError, 'no trash copies');
        }
        $file['output_files'] = Json::decodeStored(Cast::toString($file['output_files_json'] ?? '[]'), $jsonError);
        if ($jsonError !== null || !is_array($file['output_files'])) {
            $problems[] = StoredJsonProblem::row('runtime.job_files', 'output_files_json', Cast::toInt($file['id'] ?? 0), $jsonError ?? 'Expected an array or object.', 'no output links');
        }
        $added = Json::decodeStored(Cast::toString($file['added_files_json'] ?? '[]'), $jsonError);
        $file['added_files'] = is_array($added) ? $added : [];
        if ($jsonError !== null) {
            $problems[] = StoredJsonProblem::row('media_file_events', 'details_json', Cast::toInt($file['media_file_id'] ?? 0), $jsonError, 'no added files');
        }
        $written = Json::decodeStored(Cast::toString($file['written_files_json'] ?? '[]'), $jsonError);
        $file['written_files'] = self::writtenFiles(is_array($written) ? $written : []);
        if ($jsonError !== null) {
            $problems[] = StoredJsonProblem::row('media_file_events', 'details_json', Cast::toInt($file['media_file_id'] ?? 0), $jsonError, 'no written files');
        }
        $file['staged_outputs'] = [];
        $stagedRaw = Cast::toString($file['staged_outputs_json'] ?? '');
        if ($stagedRaw !== '') {
            $staged = Json::decodeStored($stagedRaw, $jsonError);
            if ($jsonError !== null || !is_array($staged)) {
                $problems[] = StoredJsonProblem::row('staged_outputs', 'outputs_json', Cast::toInt($file['staged_output_id'] ?? 0), $jsonError ?? 'Expected an array.', 'no staged previews');
            } else {
                $file['staged_outputs'] = self::playableStagedOutputs($staged);
            }
        }
        return Result::successWithArray($file, implode(' ', $problems), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The files the run wrote beside the row's file, such as a `.plexmatch` or an NFO file, each
     * with the id of the event that recorded it, which the row opens it by, and its name. The path
     * stays out, because the view reads it from the event and the row never names it.
     *
     * @param array<array-key, mixed> $stored
     * @return list<array{id: int, name: string}>
     */
    private static function writtenFiles(array $stored): array
    {
        $written = [];
        foreach ($stored as $entry) {
            $id = is_array($entry) ? Cast::toInt($entry['id'] ?? 0) : 0;
            $name = is_array($entry) ? trim(Cast::toString($entry['name'] ?? '')) : '';
            if ($id > 0 && $name !== '') {
                $written[] = ['id' => $id, 'name' => $name];
            }
        }

        return $written;
    }

    /**
     * The staged outputs a person can play before Accept: the new version of the file and each
     * part cut from it, each with its index in the staged row, which the staged player's routes
     * take. A part's subtitle plays with its part, and the original's archive is no output.
     *
     * @param array<array-key, mixed> $outputs
     * @return list<array{index: int, role: string, name: string, ext: string, start: float}>
     */
    public static function playableStagedOutputs(array $outputs): array
    {
        $playable = [];
        foreach (array_values($outputs) as $index => $output) {
            if (!is_array($output)) {
                continue;
            }
            $role = StagedFileRole::tryFrom(Cast::toString($output['role'] ?? ''));
            if ($role === null || !in_array($role, [StagedFileRole::Replacement, StagedFileRole::InPlace, StagedFileRole::Part, StagedFileRole::Joined], true)) {
                continue;
            }
            $finalPath = Cast::toString($output['final_path'] ?? '');
            $name = PathNormalizer::baseName($finalPath);
            $playable[] = [
                'index' => $index,
                'role'  => $role->value,
                'name'  => $name,
                'ext'   => strtolower((string) TempDirectoryNames::extensionOf($name)),
                'start' => is_numeric($output['start_seconds'] ?? null) ? (float) $output['start_seconds'] : 0.0,
            ];
        }
        return $playable;
    }
}
