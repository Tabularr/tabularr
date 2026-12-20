<?php

declare(strict_types=1);

namespace App\Backup\SettingsBundle;

use App\Auth\ApiToken;
use App\Auth\ApiTokenRepository;
use App\Auth\ApiTokenService;
use App\Auth\User;
use App\Auth\UserRepository;
use App\Backup\ConnectionServingSave;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Services\LibrariesAndConnectionsSave;
use App\Notifications\NotificationTarget;
use App\Notifications\NotificationTargetRepository;
use App\Tasks\Triggers\Trigger;
use App\Tasks\Triggers\TriggerRepository;

/**
 * The sealed `secrets` group: what a shareable bundle leaves out so that a new installation
 * works without anything typed again.
 *
 * It carries each connection's API key and switch, an empty key for a service that needs
 * none, each notification target's stored secrets, the
 * sign-in account as its stored password hash, every API token a person made, and the token
 * each trigger uses. It travels only inside a file {@see SettingsBundleCipher} sealed.
 *
 * It applies after the shareable groups, because each secret is matched to a connection,
 * target or trigger that the bundle's other groups or this installation already hold. A
 * secret with nothing to attach to is named in `$skipped` and dropped.
 *
 * Internal and revoked tokens stay behind, because a new installation mints its own. A
 * Script target keeps its switch off, because the file it runs is approved on the machine
 * that runs it.
 *
 * @phpstan-type SecretsSummary array{connections:int, notifications:int, account:int, api_tokens:int, triggers:int, keyed:list<string>}
 */
class SecretsBundleSection
{
    public function __construct(
        private readonly ConnectionRegistry $connectionRegistry,
        private readonly LibrariesAndConnectionsSave $librariesAndConnectionsSave,
        private readonly NotificationTargetRepository $targets,
        private readonly UserRepository $users,
        private readonly ApiTokenRepository $tokens,
        private readonly ApiTokenService $tokenService,
        private readonly TriggerRepository $triggers,
        private readonly ResultHandler $resultHandler,
        private readonly ConnectionServingSave $connectionServing,
    ) {}

    /** @return Result<array<string, mixed>> */
    public function export(): Result
    {
        // A connection whose service needs no key travels with an empty one, so its switch
        // arrives as it was rather than off and waiting for a key it never had.
        $connections = [];
        foreach ($this->connectionRegistry->getConnections() as $connection) {
            if ($connection->hasUsableApiKey() || !$connection->requiresApiKey()) {
                $apiKey = $connection->hasUsableApiKey() ? $connection->apiKey : '';
                $connections[] = ['id' => $connection->id, 'name' => $connection->name, 'api_key' => $apiKey, 'enabled' => $connection->enabled];
            }
        }

        $targets = $this->targets->all()->log($this->resultHandler, __METHOD__);
        $account = $this->users->findFirst()->log($this->resultHandler, __METHOD__);
        $tokens = $this->tokens->listAll()->log($this->resultHandler, __METHOD__);
        $triggers = $this->triggers->listAll()->log($this->resultHandler, __METHOD__);
        if ($targets->isFailure() || $account->isFailure() || $tokens->isFailure() || $triggers->isFailure()) {
            return Result::databaseFailure('The secrets could not be read.')->withFailureReason(MessageAudience::Reader)->withCategory(LogCategory::forClass(self::class));
        }

        $notifications = [];
        foreach ($targets->getValue() as $target) {
            $notifications[] = ['name' => $target->name, 'kind' => $target->kind, 'secrets' => (object) $target->secrets, 'enabled' => $target->isEnabled];
        }

        $tokenRows = [];
        $tokenById = [];
        /** @var ApiToken $token */
        foreach ($tokens->getValue() as $token) {
            if ($token->isInternal() || $token->isRevoked()) {
                continue;
            }
            $tokenById[$token->id] = $token->token;
            $tokenRows[] = [
                'label'         => $token->label,
                'token'         => $token->token,
                'scopes'        => $token->scopes,
                'path_mappings' => $token->pathMappings,
                'expires_at'    => $token->expiresAt,
            ];
        }

        $triggerRows = [];
        /** @var Trigger $trigger */
        foreach ($triggers->getValue() as $trigger) {
            if ($trigger->tokenId !== null && isset($tokenById[$trigger->tokenId])) {
                $triggerRows[] = ['name' => $trigger->name, 'token' => $tokenById[$trigger->tokenId], 'enabled' => $trigger->isEnabled];
            }
        }

        $user = $account->getValue();

        /** @var Result<array<string, mixed>> $result */
        $result = Result::successWithArray([
            'connections'   => $connections,
            'notifications' => $notifications,
            'account'       => $user instanceof User ? ['username' => $user->username, 'password_hash' => $user->passwordHash] : null,
            'api_tokens'    => $tokenRows,
            'triggers'      => $triggerRows,
        ], 'Secrets exported.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Applies each secret to what it belongs to here, and names in `$skipped` each one it
     * could not place. `keyed` lists the connections that now hold a key.
     *
     * @param array<string, mixed> $section
     * @param list<string> $skipped
     * @return Result<SecretsSummary>
     */
    public function import(array $section, array &$skipped): Result
    {
        $summary = ['connections' => 0, 'notifications' => 0, 'account' => 0, 'api_tokens' => 0, 'triggers' => 0, 'keyed' => []];

        $connections = $this->importConnections(self::rows($section['connections'] ?? null), $skipped);
        if ($connections->isFailure()) {
            return $connections;
        }
        $summary['keyed'] = $connections->getValue();
        $summary['connections'] = count($summary['keyed']);

        $notifications = $this->importNotifications(self::rows($section['notifications'] ?? null), $skipped);
        if ($notifications->isFailure()) {
            return $notifications;
        }
        $summary['notifications'] = $notifications->getValue();

        $account = $this->importAccount(is_array($section['account'] ?? null) ? $section['account'] : [], $skipped);
        if ($account->isFailure()) {
            return $account;
        }
        $summary['account'] = $account->getValue();

        // Tokens before triggers, because a trigger names its token by value.
        $tokens = $this->importTokens(self::rows($section['api_tokens'] ?? null), $skipped);
        if ($tokens->isFailure()) {
            return $tokens;
        }
        $summary['api_tokens'] = $tokens->getValue();

        $triggers = $this->importTriggerTokens(self::rows($section['triggers'] ?? null), $skipped);
        if ($triggers->isFailure()) {
            return $triggers;
        }
        $summary['triggers'] = $triggers->getValue();

        /** @var Result<SecretsSummary> $result */
        $result = Result::successWithArray($summary, 'Secrets imported.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Gives each named connection its key and the switch it had at the source. A row with no
     * key applies only to a connection whose service needs none.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string> $skipped
     * @return Result<list<string>> the names of the connections now keyed and switched as at the source
     */
    private function importConnections(array $rows, array &$skipped): Result
    {
        $existing = [];
        foreach ($this->connectionRegistry->getConnections() as $connection) {
            $existing[$connection->id] = $connection;
        }
        $payload = array_map(static fn(Connection $connection): array => $connection->toArray(), $existing);

        $keyed = [];
        foreach ($rows as $row) {
            $id = trim(Cast::toString($row['id'] ?? ''));
            $apiKey = trim(Cast::toString($row['api_key'] ?? ''));
            if ($id === '') {
                continue;
            }
            $name = trim(Cast::toString($row['name'] ?? '')) !== '' ? Cast::toString($row['name']) : $id;
            if (!isset($payload[$id])) {
                $skipped[] = 'The API key for connection "' . $name . '" was left out, because this installation has no such connection. Import Libraries & Connections with it.';
                continue;
            }
            if ($apiKey === '' && $existing[$id]->requiresApiKey()) {
                continue;
            }
            $payload[$id]['api_key'] = $apiKey;
            $payload[$id]['enabled'] = (bool) ($row['enabled'] ?? false);
            $keyed[] = $existing[$id]->name;
        }

        if ($keyed !== []) {
            // A key turns a connection back on, so the save is bracketed as a settings page
            // brackets its own, and the connection starts each library it serves unfilled.
            $servingBefore = $this->connectionServing->beforeSave();
            $saved = $this->librariesAndConnectionsSave->saveConnections($payload)->log($this->resultHandler, __METHOD__);
            $this->connectionServing->afterSave($servingBefore);
            if ($saved->isFailure()) {
                return Result::invalidArgumentFailure('Connection keys could not be saved: ' . ReaderMessage::of($saved), LogLevel::Warning)->withCause($saved)
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        /** @var Result<list<string>> $result */
        $result = Result::successWithArray($keyed, 'Connection keys imported.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * Gives each named target its stored secrets and the switch it had at the source. A
     * Script target stays off until it is switched on here.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string> $skipped
     * @return Result<int>
     */
    private function importNotifications(array $rows, array &$skipped): Result
    {
        $imported = 0;
        foreach ($rows as $row) {
            $name = trim(Cast::toString($row['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $found = $this->targets->findIdByName($name)->log($this->resultHandler, __METHOD__);
            if ($found->isFailure()) {
                return $found;
            }
            $target = $found->getValue() > 0 ? $this->targets->find($found->getValue())->log($this->resultHandler, __METHOD__) : null;
            if ($target !== null && $target->isFailure()) {
                return $target;
            }
            $stored = $target?->getValue();
            if (!$stored instanceof NotificationTarget || $stored->kind !== Cast::toString($row['kind'] ?? '')) {
                $skipped[] = 'The secrets of notification target "' . $name . '" were left out, because this installation has no such target. Import Notifications with them.';
                continue;
            }
            /** @var array<string, mixed> $secrets */
            $secrets = is_array($row['secrets'] ?? null) ? $row['secrets'] : [];
            $written = $this->targets->replaceSecrets($stored->id, $secrets)->log($this->resultHandler, __METHOD__);
            if ($written->isSuccess() && $stored->kind !== NotificationTarget::SCRIPT_KIND) {
                $written = $this->targets->setEnabled($stored->id, (bool) ($row['enabled'] ?? false))->log($this->resultHandler, __METHOD__);
            } elseif ($written->isSuccess() && ($row['enabled'] ?? false) === true) {
                $skipped[] = 'Notification target "' . $name . '" stays off until it is switched on here, because its script is approved on the machine that runs it.';
            }
            if ($written->isFailure()) {
                return $written;
            }
            $imported++;
        }

        return Result::successWithInt($imported, 'Notification secrets imported.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Makes the bundle's account this installation's account, with the password hash it had
     * at the source. Every session open here ends, as any password change ends them.
     *
     * @param array<mixed> $row
     * @param list<string> $skipped
     * @return Result<int>
     */
    private function importAccount(array $row, array &$skipped): Result
    {
        $username = trim(Cast::toString($row['username'] ?? ''));
        $passwordHash = Cast::toString($row['password_hash'] ?? '');
        if ($username === '' || $passwordHash === '') {
            return Result::successWithInt(0, 'No account in the bundle.', LogLevel::Debug);
        }
        if (password_get_info($passwordHash)['algo'] === null) {
            $skipped[] = 'The sign-in account was left out, because this installation cannot read its password hash.';
            return Result::successWithInt(0, 'Unreadable password hash.', LogLevel::Warning);
        }

        $current = $this->users->findFirst()->log($this->resultHandler, __METHOD__);
        if ($current->isFailure()) {
            return $current;
        }
        $user = $current->getValue();
        if ($user instanceof User && $user->username !== $username) {
            $renamed = $this->users->renameAccount($user->id, $username)->log($this->resultHandler, __METHOD__);
            if ($renamed->isFailure()) {
                return $renamed;
            }
        }
        $saved = $this->users->upsertCredential($username, $passwordHash)->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return $saved;
        }
        $skipped[] = 'The sign-in account is now "' . $username . '", with the password it had on the installation that exported this file.';

        return Result::successWithInt(1, 'Account imported.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Stores each token this installation does not hold yet. A scope this version does not
     * grant is dropped, and a token left with none is named in `$skipped`.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string> $skipped
     * @return Result<int>
     */
    private function importTokens(array $rows, array &$skipped): Result
    {
        $imported = 0;
        foreach ($rows as $row) {
            $label = trim(Cast::toString($row['label'] ?? ''));
            $token = trim(Cast::toString($row['token'] ?? ''));
            if ($label === '' || $token === '') {
                continue;
            }
            if (!ApiTokenService::hasCurrentPrefix($token)) {
                $skipped[] = 'API token "' . $label . '" was left out, because a token made before tbr_ no longer works. Make a new one under ' . NameMark::of(SettingsPath::Security->value) . '.';
                continue;
            }
            $existing = $this->tokens->findByToken($token)->log($this->resultHandler, __METHOD__);
            if ($existing->isFailure()) {
                return $existing;
            }
            if ($existing->getValue() !== null) {
                continue;
            }
            $scopes = $this->tokenService->normalizeScopes(Cast::toStringList($row['scopes'] ?? null));
            if ($scopes === []) {
                $skipped[] = 'API token "' . $label . '" was left out, because this version grants none of its scopes.';
                continue;
            }
            $expiresAt = trim(Cast::toString($row['expires_at'] ?? ''));
            $created = $this->tokens->create($label, $token, $scopes, self::pathMappings($row['path_mappings'] ?? null), $expiresAt === '' ? null : $expiresAt)
                ->log($this->resultHandler, __METHOD__);
            if ($created->isFailure()) {
                return $created;
            }
            $imported++;
        }

        return Result::successWithInt($imported, 'API tokens imported.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Gives each named trigger the token it used at the source and that trigger's switch.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string> $skipped
     * @return Result<int>
     */
    private function importTriggerTokens(array $rows, array &$skipped): Result
    {
        $imported = 0;
        foreach ($rows as $row) {
            $name = trim(Cast::toString($row['name'] ?? ''));
            $token = trim(Cast::toString($row['token'] ?? ''));
            if ($name === '' || $token === '') {
                continue;
            }
            if (!ApiTokenService::hasCurrentPrefix($token)) {
                $skipped[] = 'The token of trigger "' . $name . '" was left out, because a token made before tbr_ no longer works. Choose a new token for the trigger.';
                continue;
            }
            $id = $this->triggers->findIdByName($name)->log($this->resultHandler, __METHOD__);
            $local = $this->tokens->findByToken($token)->log($this->resultHandler, __METHOD__);
            if ($id->isFailure() || $local->isFailure()) {
                return Result::databaseFailure('The token of trigger "' . LogText::name($name) . '" could not be applied.')->withFailureReason(MessageAudience::Reader)->withCategory(LogCategory::forClass(self::class));
            }
            $tokenModel = $local->getValue();
            if ($id->getValue() < 1) {
                $skipped[] = 'The token of trigger "' . $name . '" was left out, because this installation has no such trigger. Import Triggers with it.';
                continue;
            }
            if (!$tokenModel instanceof ApiToken) {
                $skipped[] = 'The token of trigger "' . $name . '" was left out, because the token itself was not imported. Choose another token for the trigger.';
                continue;
            }
            $trigger = $this->triggers->getById($id->getValue())->log($this->resultHandler, __METHOD__);
            if ($trigger->isFailure()) {
                return $trigger;
            }
            $stored = $trigger->getValue();
            $updated = $this->triggers->update($stored->id, $stored->name, $stored->source, $stored->taskKey, $stored->presetIds, $tokenModel->id)
                ->log($this->resultHandler, __METHOD__);
            if ($updated->isSuccess()) {
                $updated = $this->triggers->setEnabled($stored->id, (bool) ($row['enabled'] ?? false))->log($this->resultHandler, __METHOD__);
            }
            // A trigger whose task a trigger can no longer start keeps its token and stays off.
            if ($updated->isInvalidArgumentFailure()) {
                $skipped[] = 'Trigger "' . $name . '" stays off. ' . ReaderMessage::of($updated);
                $imported++;
                continue;
            }
            if ($updated->isFailure()) {
                return $updated;
            }
            $imported++;
        }

        return Result::successWithInt($imported, 'Trigger tokens imported.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $raw): array
    {
        $rows = [];
        foreach (is_array($raw) ? $raw : [] as $row) {
            if (is_array($row)) {
                $rows[] = Cast::toStringKeyedArray($row);
            }
        }

        return $rows;
    }

    /** @return list<array{remote: string, local: string}> */
    private static function pathMappings(mixed $raw): array
    {
        $rules = [];
        foreach (is_array($raw) ? $raw : [] as $entry) {
            $remote = is_array($entry) ? trim(Cast::toString($entry['remote'] ?? '')) : '';
            $local = is_array($entry) ? trim(Cast::toString($entry['local'] ?? '')) : '';
            if ($remote !== '' && $local !== '') {
                $rules[] = ['remote' => $remote, 'local' => $local];
            }
        }

        return $rules;
    }
}
