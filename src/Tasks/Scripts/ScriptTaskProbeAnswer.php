<?php

declare(strict_types=1);

namespace App\Tasks\Scripts;

use App\Core\Utils\Json;

/**
 * What one probe of a script task file answered: the declaration, or the error that refused it.
 *
 * `$sha256` is the fingerprint of the bytes the probe checked, and null when the file could not
 * be read. {@see toJson()} is the line `bin/script-task-probe.php` prints and
 * {@see fromJson()} reads it back.
 */
final readonly class ScriptTaskProbeAnswer
{
    /** Keeps `30.0` a float, so a fractional default reads back with its type. */
    public const int JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(
        public string $fileName,
        public ?string $sha256,
        public ?ScriptTaskDeclaration $declaration,
        public ?string $error,
    ) {}

    public static function accepted(ScriptTaskInspection $inspection): self
    {
        return new self($inspection->fileName, $inspection->sha256, $inspection->declaration, null);
    }

    public static function refused(string $fileName, ?string $sha256, string $error): self
    {
        return new self($fileName, $sha256, null, $error);
    }

    public function isAccepted(): bool
    {
        return $this->declaration !== null;
    }

    /** The answer as one line of JSON. */
    public function toJson(): string
    {
        $answer = ['file' => $this->fileName, 'sha256' => $this->sha256];
        $answer += $this->declaration !== null
            ? ['declaration' => $this->declaration->toArray()]
            : ['error' => $this->error ?? ''];

        return Json::encodeValue($answer, self::JSON_FLAGS) ?? '{}';
    }

    /** The answer a line of probe output holds, or null when the line is no answer. */
    public static function fromJson(string $json): ?self
    {
        $error = null;
        $answer = Json::decodeValue($json, $error);
        if (!is_array($answer) || !is_string($answer['file'] ?? null)) {
            return null;
        }
        $sha256 = is_string($answer['sha256'] ?? null) ? $answer['sha256'] : null;

        if (is_array($answer['declaration'] ?? null)) {
            $declaration = ScriptTaskDeclaration::fromArray($answer['declaration']);
            return $declaration->isSuccess()
                ? new self($answer['file'], $sha256, $declaration->getValue(), null)
                : self::refused($answer['file'], $sha256, $declaration->getMessage());
        }

        return is_string($answer['error'] ?? null) ? self::refused($answer['file'], $sha256, $answer['error']) : null;
    }
}
