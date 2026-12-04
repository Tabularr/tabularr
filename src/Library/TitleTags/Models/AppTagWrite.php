<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Models;

use App\Library\TitleTags\Remote\RemoteTagOperation;

/**
 * One tag that Edit Title Tags added to or removed from one app on one title, and what the app
 * kept.
 *
 * `ruleNames` names the app's auto tagging rules that explain a revert. `message` is the reason
 * a failed write gives. `created` marks a name the person typed, which Save creates in the app
 * unless the app already holds it.
 */
final readonly class AppTagWrite
{
    /** @param list<string> $ruleNames */
    public function __construct(
        public int $connectionId,
        public string $connectionName,
        public string $tagKey,
        public string $tagLabel,
        public RemoteTagOperation $operation,
        public AppTagWriteStatus $status,
        public string $message = '',
        public array $ruleNames = [],
        public bool $created = false,
    ) {}

    /** Whether the app answered the write, whatever it kept. */
    public function reachedApp(): bool
    {
        return $this->status !== AppTagWriteStatus::Failed;
    }

    public function withStatus(AppTagWriteStatus $status): self
    {
        return new self($this->connectionId, $this->connectionName, $this->tagKey, $this->tagLabel, $this->operation, $status, $this->message, $this->ruleNames, $this->created);
    }

    /** The same write after the app resolved the tag to its key and stored name. */
    public function withTag(string $tagKey, string $tagLabel): self
    {
        return new self($this->connectionId, $this->connectionName, $tagKey, $tagLabel, $this->operation, $this->status, $this->message, $this->ruleNames, $this->created);
    }

    public function failed(string $message): self
    {
        return new self($this->connectionId, $this->connectionName, $this->tagKey, $this->tagLabel, $this->operation, AppTagWriteStatus::Failed, $message, [], $this->created);
    }

    /** @param list<string> $ruleNames */
    public function reverted(array $ruleNames): self
    {
        return new self($this->connectionId, $this->connectionName, $this->tagKey, $this->tagLabel, $this->operation, AppTagWriteStatus::Reverted, '', $ruleNames, $this->created);
    }

    /**
     * @return array{connection_id: int, connection_name: string, tag_key: string, tag_label: string,
     *     operation: string, status: string, message: string, rule_names: list<string>, created: bool}
     */
    public function toArray(): array
    {
        return [
            'connection_id' => $this->connectionId,
            'connection_name' => $this->connectionName,
            'tag_key' => $this->tagKey,
            'tag_label' => $this->tagLabel,
            'operation' => $this->operation->value,
            'status' => $this->status->value,
            'message' => $this->message,
            'rule_names' => $this->ruleNames,
            'created' => $this->created,
        ];
    }
}
