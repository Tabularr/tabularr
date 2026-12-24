<?php

declare(strict_types=1);

namespace App\Tasks\Scripts;

use App\Core\DataFolder\HandFilledFolder;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\TaskOptionSchemaProvider;
use App\Tasks\Contracts\TaskOptionValidator;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskOptionSchemaCheck;
use ReflectionClass;

/**
 * Checks one script task file and answers its declaration, in the probe's child process.
 *
 * It checks the file's tokens, requires it, reflects the class and reads `#[Task]`. It then
 * refuses what a script cannot declare: a key outside the key pattern, a scope other than user,
 * a category outside {@see CATEGORIES}, a plan, built-in presets, a schema provider and an
 * option validator, each of which makes the web side run the class's own code, an adjustment of
 * staged output, and a key or name {@see ScriptTaskKeyCheck} finds taken. The option schema must pass
 * {@see TaskOptionSchemaCheck}. A fatal error while loading ends the process,
 * which the parent reads as the file's error.
 */
final class ScriptTaskInspector
{
    /** The categories a script may declare, each a category that built-in user tasks declare. */
    public const array CATEGORIES = ['audio', 'check', 'connections', 'convert', 'find', 'fix', 'manage', 'rename', 'report', 'subtitles'];

    public function __construct(
        private readonly ScriptTaskFileShape $fileShape,
        private readonly TaskOptionSchemaCheck $schemaCheck,
        private readonly ScriptTaskKeyCheck $keyCheck,
    ) {}

    /** @return Result<ScriptTaskInspection> */
    public function inspect(HandFilledFolder $folder, string $fileName): Result
    {
        $twins = self::caseTwinProblem($folder->names(), $fileName);
        if ($twins !== null) {
            return $this->refusal($twins);
        }

        $read = $folder->read($fileName);
        if ($read->isFailure()) {
            return $read;
        }
        $file = $read->getValue();

        $shape = $this->fileShape->check($fileName, $file->contents);
        if ($shape->isFailure()) {
            return $shape;
        }
        $className = $shape->getValue();
        if (class_exists($className, false)) {
            return $this->refusal('The class ' . $className . ' was loaded before ' . $fileName . ' was read.');
        }

        ScriptTaskLoader::requireFile($file->path);

        $after = $folder->fingerprint($fileName);
        if ($after->isFailure() || $after->getValue() !== $file->sha256) {
            return $this->refusal($fileName . ' changed while it was checked. Check it again once it is saved.');
        }

        $declaration = $this->declaration($fileName, $className);
        if ($declaration->isFailure()) {
            return $declaration;
        }
        $taken = $this->keyCheck->problem($fileName, $declaration->getValue()->task);
        if ($taken !== null) {
            return $this->refusal('The #[Task] attribute of ' . $className . ' ' . $taken . '.');
        }

        return Result::successWithObject(
            new ScriptTaskInspection($fileName, $file->sha256, $declaration->getValue()),
            LogText::name($fileName) . ' declares the task ' . LogText::name($declaration->getValue()->task->label) . '.',
            LogLevel::Info,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<ScriptTaskDeclaration> */
    private function declaration(string $fileName, string $className): Result
    {
        if (!class_exists($className, false)) {
            return $this->refusal($fileName . ' does not declare the class ' . $className . '.');
        }
        $class = new ReflectionClass($className);
        if (!$class->isSubclassOf(AbstractBatchProcessor::class) || !$class->isInstantiable()) {
            return $this->refusal($className . ' is not a class that extends ' . AbstractBatchProcessor::class . ' and can be built.');
        }
        foreach ([TaskOptionSchemaProvider::class, TaskOptionValidator::class] as $interface) {
            if ($class->implementsInterface($interface)) {
                return $this->refusal($className . ' implements ' . $interface . ', which runs the class in the web worker, and a script task never loads there.');
            }
        }

        $attributes = $class->getAttributes(Task::class);
        if (count($attributes) !== 1) {
            return $this->refusal($className . ' carries no #[Task] attribute.');
        }
        try {
            $task = $attributes[0]->newInstance();
        } catch (\Error $error) {
            return Result::invalidArgumentFailure('The #[Task] attribute of ' . LogText::name($className) . ' cannot be read: ' . $error->getMessage(), LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        // The runner builds the #[ReadsConnections] mark when the run ends, after the script changed
        // its files, so a mark that cannot be built is refused here rather than failing that run.
        foreach ($class->getAttributes(ReadsConnections::class) as $mark) {
            try {
                $mark->newInstance();
            } catch (\Error $error) {
                return Result::invalidArgumentFailure('The #[ReadsConnections] attribute of ' . LogText::name($className) . ' cannot be read: ' . $error->getMessage(), LogLevel::Warning)
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        $problem = $this->attributeProblem($task);
        if ($problem !== null) {
            return $this->refusal('The #[Task] attribute of ' . $className . ' ' . $problem . '.');
        }

        $declaration = new ScriptTaskDeclaration($className, $task);
        $problems = $this->schemaCheck->problems($declaration->definition());
        if ($problems !== []) {
            return $this->refusal('The options of ' . $className . " break the option rules:\n" . implode("\n", $problems));
        }

        return Result::successWithObject($declaration, 'Read the declaration of ' . LogText::name($className) . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** What the attribute declares that a script cannot, or null when it declares nothing so. */
    private function attributeProblem(Task $task): ?string
    {
        return match (true) {
            preg_match(TaskDefinition::KEY_PATTERN, $task->key) !== 1 => 'has the key "' . $task->key . '", and a key is eight lowercase hexadecimal characters with at least one letter',
            $task->scope !== TaskDefinition::SCOPE_USER => 'declares the scope "' . $task->scope . '", and a script is a user task',
            !in_array($task->category, self::CATEGORIES, true) => 'declares the category "' . $task->category . '", which is none of ' . implode(', ', self::CATEGORIES),
            $task->planClass !== null || $task->requiresPlan => 'declares a plan, which only a built-in dialog can write',
            $task->builtInPresets !== [] => 'declares built-in presets, which are written at every boot of the web worker',
            $task->stagesOutput && !$task->mutatesFiles => NameMark::fromStars('declares stagesOutput without mutatesFiles, and only a new version that takes the place of a file can wait in *Staged Files*'),
            $task->stagedAdjustment !== null => 'declares stagedAdjustment, which only a built-in task offers',
            $task->offersUndo => 'declares offersUndo, and only a built-in task has an undo',
            $task->fileHistoryRestores => NameMark::fromStars('declares fileHistoryRestores, and only a built-in task records the track properties that *File History* writes back'),
            default => null,
        };
    }

    /**
     * The refusal of $fileName when the folder listing $names holds another name that differs
     * from it only in case, or null. It reads the listing alone, so a test holds it on any
     * filesystem, including one that ignores case and never lists two such files.
     *
     * @param list<string> $names
     */
    public static function caseTwinProblem(array $names, string $fileName): ?string
    {
        $twins = array_values(array_filter(
            $names,
            static fn(string $name): bool => $name !== $fileName && strcasecmp($name, $fileName) === 0,
        ));

        return $twins === [] ? null : ListWords::joined([$fileName, ...$twins]) . ' differ only in case, and PHP reads class names without case.';
    }

    /** @return Result<never> */
    private function refusal(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }
}
