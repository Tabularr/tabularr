<?php

declare(strict_types=1);

use App\Tasks\Execution\Models\TaskDefinition;

/**
 * The task key lock, `tools/task-keys.json`, which lists every task key ever issued.
 *
 * `tools/new-task-key.php` adds to it and TaskKeysLockTest reads it. The file has no
 * file-scope side effects, so the test can `require_once` it, and phpstan.neon lists it
 * under `scanFiles` for that reason.
 */
final readonly class TaskKeysLock
{
    public const string PATH = __DIR__ . '/task-keys.json';

    /**
     * @param array<string, string> $issued Every issued key, mapped to the task name it was issued for.
     * @param list<string> $retired The issued keys of removed tasks, which are never issued again.
     */
    private function __construct(
        public array $issued,
        public array $retired,
    ) {}

    public static function read(string $path = self::PATH): self
    {
        $json = file_get_contents($path);
        if ($json === false) {
            throw new RuntimeException('Cannot read ' . $path . '.');
        }
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($data) || !is_array($data['issued'] ?? null) || !is_array($data['retired'] ?? null)) {
            throw new RuntimeException($path . ' needs an "issued" object and a "retired" list.');
        }

        $issued = [];
        foreach ($data['issued'] as $key => $name) {
            if (!is_string($key) || !is_string($name)) {
                throw new RuntimeException($path . ' issues ' . var_export($key, true) . ' with no task name.');
            }
            $issued[$key] = $name;
        }
        $retired = [];
        foreach ($data['retired'] as $key) {
            if (!is_string($key)) {
                throw new RuntimeException($path . ' retires ' . var_export($key, true) . ', which is not a key.');
            }
            $retired[] = $key;
        }

        return new self($issued, $retired);
    }

    /** A random key in the shape TaskDefinition::KEY_PATTERN states that this lock never issued. */
    public function mint(): string
    {
        do {
            $key = bin2hex(random_bytes(4));
        } while (preg_match(TaskDefinition::KEY_PATTERN, $key) !== 1 || isset($this->issued[$key]));

        return $key;
    }

    /** This lock with one more key, issued for the named task. */
    public function issue(string $key, string $name): self
    {
        if (isset($this->issued[$key])) {
            throw new RuntimeException('The key ' . $key . ' was issued before, for ' . $this->issued[$key] . '.');
        }

        return new self([...$this->issued, $key => $name], $this->retired);
    }

    public function write(string $path = self::PATH): void
    {
        $json = json_encode(
            ['issued' => $this->issued, 'retired' => $this->retired],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
        if (file_put_contents($path, $json . "\n") === false) {
            throw new RuntimeException('Cannot write ' . $path . '.');
        }
    }
}
