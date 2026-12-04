<?php

declare(strict_types=1);

namespace FeedbackSite\Dev;

use FeedbackSite\Form\Refusal;
use FeedbackSite\Form\Submission;
use FeedbackSite\Store\MessageStore;

/**
 * Writes each message to a folder as a JSON file named by its form. Only this machine's preview uses it,
 * in place of MariaDB, and no built tree carries it.
 */
final readonly class FolderMessageStore implements MessageStore
{
    public function __construct(
        private string $folder,
    ) {}

    public function keep(Submission $sent, string $form, int $now): ?Refusal
    {
        if ((!is_dir($this->folder) && !mkdir($this->folder, 0o777, true)) || preg_match('/^[0-9a-f]{24}$/D', $form) !== 1) {
            return Refusal::NotKept;
        }
        if (glob($this->folder . '/*-' . $form . '.json') !== []) {
            return Refusal::SentBefore;
        }
        if (count(glob($this->folder . '/*.json') ?: []) >= self::MOST) {
            return Refusal::Full;
        }
        $text = json_encode(
            ['kind' => $sent->kind->value, 'message' => $sent->message, 'reply' => $sent->reply, 'app' => $sent->app, 'received_at' => gmdate('Y-m-d H:i:s', $now)],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );

        return file_put_contents($this->folder . '/' . gmdate('Ymd-His', $now) . '-' . $form . '.json', $text . "\n") === false ? Refusal::NotKept : null;
    }
}
