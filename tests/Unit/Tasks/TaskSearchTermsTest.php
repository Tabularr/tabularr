<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Core\Utils\NameMark;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskClassScanner;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;

/**
 * A task's search terms, the words Run Task's search and every other search of tasks match beside
 * its name and description, which nobody sees. A term the name or the description already holds
 * finds nothing new, so the list holds only words a person would not find the task by otherwise.
 * See the `searchTerms` declaration of the #[Task] attribute.
 */
final class TaskSearchTermsTest extends TestCase
{
    private const string USER_TASK_DIR = __DIR__ . '/../../../src/Tasks/User';

    public function testNoTermIsAlreadyInTheTasksNameOrDescription(): void
    {
        $found = [];
        foreach ($this->definitions() as $definition) {
            $text = mb_strtolower(NameMark::plain($definition->getLabel() . ' ' . $definition->getDescription()));
            foreach ($definition->searchTerms() as $term) {
                if (str_contains($text, mb_strtolower($term))) {
                    $found[] = $definition->getLabel() . ': ' . $term;
                }
            }
        }

        self::assertSame([], $found, 'Run Task already finds these tasks by these words, so they are no search terms.');
    }

    public function testEachTermIsAWordOrAPhraseOnce(): void
    {
        $bad = [];
        foreach ($this->definitions() as $definition) {
            $terms = $definition->searchTerms();
            $lower = array_map(mb_strtolower(...), $terms);
            if (count(array_unique($lower)) !== count($terms)) {
                $bad[] = $definition->getLabel() . ' lists a term twice';
            }
            foreach ($terms as $term) {
                if (trim($term) !== $term || $term === '') {
                    $bad[] = $definition->getLabel() . ': "' . $term . '"';
                }
            }
        }

        self::assertSame([], $bad);
    }

    /** Run Task's search for OCR finds the tasks that read image-based subtitles with Tesseract. */
    public function testASearchForOcrFindsTheImageBasedSubtitleTasks(): void
    {
        $found = [];
        foreach ($this->definitions() as $definition) {
            if (in_array('ocr', array_map(mb_strtolower(...), $definition->searchTerms()), true)) {
                $found[] = $definition->getLabel();
            }
        }
        sort($found);

        self::assertSame([
            'Add SRT Files from Image-Based Subtitles',
            'Add SRT Tracks from Image-Based Subtitles',
            'Convert Image-Based Subtitles to SRT Files',
            'Convert Image-Based Subtitles to SRT Tracks',
        ], $found);
    }

    /** @return list<TaskDefinition> */
    private function definitions(): array
    {
        $scanner = new TaskClassScanner();
        $definitions = [];
        foreach ($scanner->scan(self::USER_TASK_DIR, 'App\\Tasks\\User') as $class) {
            $attribute = $scanner->getAttribute($class);
            if ($attribute !== null) {
                $definitions[] = TaskRegistry::fromAttribute($class, $attribute);
            }
        }
        self::assertNotEmpty($definitions, 'the task scan must find the user tasks');

        return $definitions;
    }
}
