<?php

declare(strict_types=1);

namespace App\Notifications;

/**
 * A `multipart/form-data` body of text fields and one file, and the Content-Type header that
 * names its boundary.
 *
 * Field names and the file name are written as given, so callers pass only ASCII names
 * without quotes. A text field's value is written as UTF-8 bytes.
 */
final readonly class MultipartBody
{
    private function __construct(
        public string $contentType,
        public string $body,
    ) {}

    /**
     * @param array<string, string> $fields Each field's name and value, in order.
     * @param array<string, string> $fieldTypes The media type of a field that declares one.
     */
    public static function of(array $fields, string $fileField, ChatPoster $file, array $fieldTypes = []): self
    {
        $boundary = '----' . bin2hex(random_bytes(16));
        $parts = [];
        foreach ($fields as $name => $value) {
            $type = isset($fieldTypes[$name]) ? "\r\nContent-Type: " . $fieldTypes[$name] : '';
            $parts[] = '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"" . $name . '"' . $type . "\r\n\r\n" . $value . "\r\n";
        }
        $parts[] = '--' . $boundary . "\r\nContent-Disposition: form-data; name=\"" . $fileField . '"; filename="' . $file->fileName . "\"\r\nContent-Type: " . $file->contentType . "\r\n\r\n" . $file->bytes . "\r\n";
        $parts[] = '--' . $boundary . "--\r\n";

        return new self('Content-Type: multipart/form-data; boundary=' . $boundary, implode('', $parts));
    }
}
