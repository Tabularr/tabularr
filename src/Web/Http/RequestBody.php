<?php

declare(strict_types=1);

namespace App\Web\Http;

use App\Config\SettingsRegistry;
use App\Core\Http\InputNulByteRefusals;
use App\Core\Http\RequestBodyMembers;
use App\Core\Http\RequestBodyMemory;
use App\Core\Utils\Json;
use App\Core\Utils\NulByteSweep;

/**
 * The fields of a request body, decoded the first time somebody asks for them.
 *
 * A body starts at the signed-out limit, {@see SettingsRegistry::REQUEST_BODY_SIGNED_OUT_MAX_BYTES}.
 * Past it the body reads as empty and is not decoded, whoever asks, until {@see accept()} says
 * the caller is signed in or presented a valid token. docs/SECURITY.md "Request bodies" holds
 * the rule.
 */
final class RequestBody
{
    private bool $accepted = false;

    private ?RequestBodyRefusal $decodeRefusal = null;

    private bool $unreadableJson = false;

    private bool $cutShort = false;

    /**
     * @param array<string, mixed> $fields
     * @param string|null $raw The undecoded bytes, or null when the fields are already known.
     * @param int $bytes What the body weighs against the limits.
     * @param string $whose What a refusal of a decoded text with a NUL byte names, as
     *                      {@see NulByteSweep::of()} takes it.
     */
    private function __construct(
        private array $fields,
        private ?string $raw,
        private readonly int $bytes,
        private readonly string $contentType,
        private readonly string $whose = 'A field of a request',
    ) {}

    /**
     * A body that was read and not decoded. `$whose` names the request for the refusal of a text
     * with a NUL byte, which the decode leaves out.
     */
    public static function undecoded(string $raw, string $contentType, string $whose = 'A field of a request'): self
    {
        return new self([], $raw, strlen($raw), $contentType, $whose);
    }

    /**
     * Fields that are already known, such as a form PHP parsed into `$_POST`.
     *
     * @param array<string, mixed> $fields
     */
    public static function ofFields(array $fields, int $bytes = 0): self
    {
        return new self($fields, null, $bytes, '');
    }

    /** A body past {@see SettingsRegistry::REQUEST_BODY_MAX_BYTES}, whose bytes were not kept. */
    public static function oversized(): self
    {
        return new self([], null, SettingsRegistry::REQUEST_BODY_MAX_BYTES + 1, '');
    }

    /** A form PHP parsed that holds as many values as `max_input_vars` allows, so it may have lost some. */
    public static function cutShort(): self
    {
        $body = new self([], null, 0, '');
        $body->cutShort = true;

        return $body;
    }

    /** Lets the body be decoded up to the full limit, for a caller that proved who it is. */
    public function accept(): void
    {
        $this->accepted = true;
    }

    /** What the body weighs against the limits. Nothing is decoded to answer. */
    public function bytes(): int
    {
        return $this->bytes;
    }

    /** Whether the body is past the limit that holds for every caller. Nothing is decoded to answer. */
    public function isOversized(): bool
    {
        return $this->bytes > SettingsRegistry::REQUEST_BODY_MAX_BYTES;
    }

    /** Why the body's fields cannot be read, or null when {@see fields()} answers them. */
    public function refusal(): ?RequestBodyRefusal
    {
        if ($this->isOversized()) {
            return RequestBodyRefusal::TooLarge;
        }
        if ($this->cutShort) {
            return RequestBodyRefusal::TooManyFields;
        }
        if (!$this->accepted && $this->bytes > SettingsRegistry::REQUEST_BODY_SIGNED_OUT_MAX_BYTES) {
            return RequestBodyRefusal::TooLargeSignedOut;
        }
        $this->decode();

        return $this->decodeRefusal;
    }

    /** @return array<string, mixed> Empty when {@see refusal()} names a reason. */
    public function fields(): array
    {
        return $this->refusal() === null ? $this->fields : [];
    }

    /** Whether the body was declared JSON and did not decode to an array. */
    public function hasUnreadableJson(): bool
    {
        return $this->refusal() === null && $this->unreadableJson;
    }

    /** Decodes the bytes once and drops them. */
    private function decode(): void
    {
        $raw = $this->raw;
        $this->raw = null;
        if ($raw === null || trim($raw) === '') {
            return;
        }
        if (!RequestBodyMemory::fits(RequestBodyMemory::forJson($raw))) {
            $this->decodeRefusal = RequestBodyRefusal::TooHeavy;

            return;
        }
        if (RequestBodyMembers::jsonExceeds($raw, SettingsRegistry::REQUEST_BODY_MAX_OBJECT_MEMBERS)) {
            $this->decodeRefusal = RequestBodyRefusal::TooManyMembers;

            return;
        }
        $decoded = Json::decodeValue($raw, $jsonError);
        if (is_array($decoded)) {
            /** @var array<string, mixed> $decoded */
            $this->fields = str_contains($raw, '\u0000') ? $this->swept($decoded) : $decoded;

            return;
        }
        if (!RequestBodyMemory::fits(RequestBodyMemory::forForm($raw))) {
            $this->decodeRefusal = RequestBodyRefusal::TooHeavy;

            return;
        }
        if (RequestBodyMembers::formExceeds($raw, SettingsRegistry::REQUEST_BODY_MAX_OBJECT_MEMBERS)) {
            $this->decodeRefusal = RequestBodyRefusal::TooManyMembers;

            return;
        }
        $this->unreadableJson = Request::isJsonBody($this->contentType);
        $fields = self::formFields($raw);
        $this->fields = str_contains($raw, '%00') || str_contains($raw, "\0") ? $this->swept($fields) : $fields;
    }

    /**
     * The decoded fields with every text that holds a NUL byte left out, and the refusals held for
     * the kernel to log. JSON writes the byte as `\u0000`, and a form as `%00`, so a body without
     * either is not walked, because a posted selection can carry the IDs of a whole library.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function swept(array $fields): array
    {
        $sweep = NulByteSweep::of($fields, $this->whose);
        InputNulByteRefusals::hold($sweep);

        /** @var array<string, mixed> */
        return is_array($sweep->value) ? $sweep->value : [];
    }

    /**
     * The fields of a form-urlencoded body, parsed by hand to preserve dots in keys.
     * parse_str() converts '.' to '_', which breaks keys like "ui.show_poster_in_detail".
     *
     * @return array<string, mixed>
     */
    private static function formFields(string $raw): array
    {
        $fields = [];
        foreach (explode('&', $raw) as $pair) {
            $parts = explode('=', $pair, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $fields[urldecode($parts[0])] = urldecode($parts[1]);
        }

        return $fields;
    }
}
