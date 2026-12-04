<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Core\Files\ConfiguredMounts;
use App\Core\Files\PathAnswer;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\PathNormalizer;
use App\Library\Cleanup\TrashLocations;
use App\Library\Cleanup\TrashRootJudgment;
use App\Library\Cleanup\TrashSurvey;
use App\Library\Cleanup\TrashSurveyAnswer;
use Tests\Support\TrashLocationsFactory;

/**
 * A {@see TrashSurvey} that runs the child's own code in this process, so a test of a caller
 * needs no child. A root the locations' poller holds silent answers
 * {@see TrashSurveyAnswer::SILENT}, and every other root is judged and asked as the child does.
 * `$asked` counts the questions per root.
 */
final class InProcessTrashSurvey extends TrashSurvey
{
    /** @var array<string, int> */
    public array $asked = [];

    public function __construct(
        private readonly TrashLocations $trashLocations,
        LoggerInterface $logger,
        private readonly ?TrashRootJudgment $judgment = null,
    ) {
        parent::__construct($trashLocations, $logger, ProbeGuardFactory::probesEverything(), ['php']);
    }

    #[\Override]
    public function ask(array $questions): array
    {
        return $this->answerAll($questions, false);
    }

    #[\Override]
    public function delete(array $questions): array
    {
        return $this->answerAll($questions, true);
    }

    /**
     * @param array<string, array{root: string, volume: string|null, paths: array<string, string>, volumes?: bool, check?: bool}> $questions
     * @return array<string, TrashSurveyAnswer>
     */
    private function answerAll(array $questions, bool $delete): array
    {
        $answers = [];
        foreach ($questions as $key => $question) {
            $root = $question['root'];
            $this->asked[$root] = ($this->asked[$root] ?? 0) + 1;
            $recorded = $question['volume'] !== null && $question['volume'] !== '';
            if ($this->trashLocations->answerOf($root) !== PathAnswer::Answered) {
                $answers[$key] = new TrashSurveyAnswer(TrashSurveyAnswer::SILENT, volumeRecorded: $recorded);
                continue;
            }
            $answers[$key] = self::parse($this->childOutput([
                'root' => PathNormalizer::normalize($root),
                'volume' => $question['volume'],
                'claimed' => $this->trashLocations->isClaimed($root),
                'configured' => $this->trashLocations->configuredFolders(),
                'paths' => $question['paths'],
                'volumes' => ($question['volumes'] ?? false) === true,
                'check' => ($question['check'] ?? true) === true,
                'delete' => $delete,
            ]), $recorded);
        }

        return $answers;
    }

    /** @param array<string, mixed> $question */
    private function childOutput(array $question): string
    {
        $input = fopen('php://memory', 'w+b');
        $output = fopen('php://memory', 'w+b');
        if ($input === false || $output === false) {
            // No stream is no output, which reads as a root that did not answer.
            return '';
        }
        fwrite($input, (string) json_encode($question));
        rewind($input);
        TrashSurvey::answer($input, $output, $this->judgment ?? new TrashRootJudgment(new ConfiguredMounts(TrashLocationsFactory::NO_FSTAB)));
        rewind($output);

        return (string) stream_get_contents($output);
    }

    private static function parse(string $output, bool $recorded): TrashSurveyAnswer
    {
        $state = TrashSurveyAnswer::SILENT;
        $present = [];
        $volumes = [];
        $outcomes = [];
        foreach (explode("\n", trim($output)) as $line) {
            $decoded = json_decode($line, true);
            if (!is_array($decoded)) {
                continue;
            }
            $kind = $decoded['survey'] ?? null;
            $key = is_string($decoded['key'] ?? null) ? $decoded['key'] : '';
            if ($kind === 'state' && is_string($decoded['state'] ?? null)) {
                $state = $decoded['state'];
            } elseif ($kind === 'copy') {
                $present[$key] = ($decoded['present'] ?? false) === true;
                if (array_key_exists('volume', $decoded)) {
                    $volumes[$key] = is_string($decoded['volume']) ? $decoded['volume'] : null;
                }
            } elseif ($kind === 'deleted' && is_string($decoded['outcome'] ?? null)) {
                $outcomes[$key] = $decoded['outcome'];
            }
        }

        return new TrashSurveyAnswer($state, $present, $recorded, $volumes, $outcomes);
    }
}
