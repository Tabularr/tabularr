<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Database\DatabaseCompaction;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/**
 * Mints and verifies external-API bearer tokens.
 *
 * Tokens are opaque high-entropy strings prefixed with {@see TOKEN_PREFIX} so a leaked
 * one is recognizable. They are persisted in plaintext and stay re-displayable, which is
 * the model Sonarr and Radarr use and an owner decision here.
 *
 * {@see verify()} looks the presented token up on the unique token index and confirms
 * the match with hash_equals. The index lookup is a variable-time B-tree compare on the
 * secret, and only the confirmation is constant-time. That is a consequence of holding
 * the plaintext at rest, and against a 64-hex-character random secret over HTTP the
 * residual timing signal is not practically exploitable.
 */
class ApiTokenService
{
    /**
     * Human-recognizable prefix so a leaked token is obviously "one of ours". A token without
     * it was made under the app's earlier name, and nothing accepts or stores one.
     */
    private const string TOKEN_PREFIX = 'tbr_';

    /** Bytes of randomness in the secret portion, which is 64 hex characters. */
    private const int TOKEN_RANDOM_BYTES = 32;

    /**
     * Characters of the token shown as the non-secret display prefix. It is public
     * because {@see ApiToken::displayPrefix()} derives the fragment from the token itself
     * rather than reading a stored copy that could disagree with it.
     */
    public const int DISPLAY_PREFIX_LENGTH = 12;

    /**
     * The complete set of capability scopes a token may hold. The UI grants all of them
     * by default, and a caller can mint a narrower token through the CLI or the API.
     *
     * It is a literal list rather than one derived from {@see SCOPE_DEFINITIONS}, so it
     * stays a compile-time constant usable in {@see \App\Web\Api\ApiAuthGuard}, {@see ApiToken} and
     * the controller's default for a missing `scopes` param. The persisted scope strings
     * are the authority and cannot change without a migration.
     *
     * This is the user-grantable set. {@see INTERNAL_SCOPES} is not part of it, so
     * neither the settings UI's grant-everything default nor a hand-rolled POST can mint
     * a token holding one.
     *
     * @var list<string>
     */
    public const array SCOPES = [
        'system:read',
        'library:read',
        'library:write',
        'tags:write',
        'files:download',
        'tasks:read',
        'tasks:run',
        'tasks:manage',
        self::SCOPE_TRIGGERS_FIRE,
    ];

    /**
     * Lets the holder fire the triggers bound to this token, and nothing else.
     *
     * A trigger's URL carries its token, so a token holding only this scope limits a leaked
     * URL to the triggers that already name it.
     */
    public const string SCOPE_TRIGGERS_FIRE = 'triggers:fire';

    /**
     * Lets the holder ask a web worker to hand its cached memory back to the OS.
     *
     * Not a user capability. The idle auto-release in
     * {@see \App\Scheduling\IdleMemoryReleaser} runs in the scheduler process and
     * reaches the web tier over HTTP, the only way anything reaches it, so it needs a
     * token. This is that token's scope, and it grants nothing else.
     */
    public const string SCOPE_SYSTEM_MEMORY = 'system:memory';

    /**
     * Scopes the app provisions for itself and the user never sees.
     *
     * They are held apart from {@see SCOPES} in both directions. {@see normalizeScopes()},
     * the user-facing mint path, rejects these, {@see mintInternal()} rejects everything
     * else, and {@see ApiToken::isInternal()} keeps the resulting token out of the token
     * list in Settings, where it would read as a credential the user created and could
     * revoke rather than as plumbing that reappears on its own.
     *
     * @var list<string>
     */
    public const array INTERNAL_SCOPES = [
        self::SCOPE_SYSTEM_MEMORY,
    ];

    /**
     * Scope groups, the top-level permission categories. A new category is added here
     * and nowhere else: each group renders as a labeled block in the UI, and
     * {@see scopeGroupsForView()} nests its scopes under it.
     *
     * @var list<array{id: string, label: string, icon: string, description: string}>
     */
    public const array SCOPE_GROUPS = [
        // The description names what the group covers rather than repeating the label. The
        // reader of this dialog is someone about to point a script at the API.
        ['id' => 'system', 'label' => 'System', 'icon' => 'fa-server', 'description' => 'Status, health, events, and connections.'],
        ['id' => 'library', 'label' => 'Library', 'icon' => 'fa-photo-film', 'description' => 'Libraries, titles, files, and tags.'],
        ['id' => 'tasks', 'label' => 'Tasks', 'icon' => 'fa-bolt', 'description' => 'Tasks, runs, task presets, and triggers.'],
        ['id' => 'triggers', 'label' => 'Triggers', 'icon' => 'fa-tower-broadcast', 'description' => 'The trigger URLs that apps such as Sonarr call.'],
    ];

    /**
     * Per-scope metadata: the label and one-line description shown in the UI, plus the
     * `group` it belongs to, which matches a group `id` in {@see SCOPE_GROUPS}. Every
     * `id` here also appears in {@see SCOPES}.
     *
     * @var list<array{id: string, label: string, description: string, group: string}>
     */
    /**
     * A description says what the scope adds, taking its subject from the group it is
     * displayed under. Naming the subject again restates the heading and spends the
     * tile's one line, which wraps one tile in four onto a second line and leaves the
     * grid ragged.
     *
     * Keep each to a short fragment with no closing full stop. They are captions, and
     * four of them side by side read as a list rather than as four sentences.
     */
    public const array SCOPE_DEFINITIONS = [
        ['id' => 'system:read', 'label' => 'Read', 'description' => 'See status, health, events, and connections', 'group' => 'system'],
        ['id' => 'library:read', 'label' => 'Read', 'description' => 'See libraries, titles, files, and tags', 'group' => 'library'],
        ['id' => 'library:write', 'label' => 'Change', 'description' => 'Scan, rescan, trash, and restore', 'group' => 'library'],
        ['id' => 'tags:write', 'label' => 'Edit Tags', 'description' => 'Create, edit, and assign tags', 'group' => 'library'],
        ['id' => 'files:download', 'label' => 'Download', 'description' => 'Read the contents of files', 'group' => 'library'],
        ['id' => 'tasks:read', 'label' => 'Read', 'description' => 'See tasks, runs, presets, and triggers', 'group' => 'tasks'],
        ['id' => 'tasks:run', 'label' => 'Run', 'description' => 'Start, cancel, and retry runs', 'group' => 'tasks'],
        ['id' => 'tasks:manage', 'label' => 'Manage', 'description' => 'Create and edit presets and triggers', 'group' => 'tasks'],
        ['id' => self::SCOPE_TRIGGERS_FIRE, 'label' => 'Fire', 'description' => 'Start the triggers that use this token', 'group' => 'triggers'],
    ];

    public function __construct(
        private readonly ApiTokenRepository $apiTokenRepository,
        private readonly ResultHandler      $resultHandler,
        private readonly LoggerInterface    $logger,
    ) {}

    /**
     * Builds the grouped scope data the settings UI renders. Groups come back in
     * {@see SCOPE_GROUPS} order, each carrying the scopes that match it by `group` in
     * {@see SCOPE_DEFINITIONS} order. A definition naming no known group is dropped, so a
     * stray entry cannot break the layout.
     *
     * @return list<array{id: string, label: string, icon: string, description: string, scopes: list<array{id: string, label: string, description: string}>}>
     */
    public function scopeGroupsForView(): array
    {
        $byGroup = $this->scopesByGroup();

        $groups = [];
        foreach (self::SCOPE_GROUPS as $group) {
            $scopes = $byGroup[$group['id']] ?? [];
            if ($scopes === []) {
                continue;
            }
            $groups[] = [
                'id'          => $group['id'],
                'label'       => $group['label'],
                'icon'        => $group['icon'],
                'description' => $group['description'],
                'scopes'      => $scopes,
            ];
        }
        return $groups;
    }

    /**
     * Groups the scope definitions by their `group` id, preserving
     * {@see SCOPE_DEFINITIONS} order within each group.
     *
     * A group id appears in the result only when a definition references it, so a caller
     * treats any group as possibly absent. That is what keeps {@see SCOPE_GROUPS}
     * extensible: a new group with no scopes defined for it maps to nothing, and the
     * `?? []` and empty-skip guards in {@see scopeGroupsForView()} drop it. The declared
     * non-literal key type is what keeps those guards live rather than narrowed away
     * against the current constants.
     *
     * @return array<string, list<array{id: string, label: string, description: string}>>
     */
    private function scopesByGroup(): array
    {
        $byGroup = [];
        foreach (self::SCOPE_DEFINITIONS as $scope) {
            $byGroup[$scope['group']][] = [
                'id'          => $scope['id'],
                'label'       => $scope['label'],
                'description' => $scope['description'],
            ];
        }

        return $byGroup;
    }

    /**
     * Creates a new token, returning the plaintext shown once alongside the stored
     * model. An unknown scope is rejected, and so is an empty scope list, because a token
     * that can do nothing is a mistake.
     *
     * @param list<string> $scopes
     * @param list<array{remote: string, local: string}> $pathMappings The caller's own
     *        path dialect, applied to paths it sends before the install-wide table.
     * @param ApiTokenExpiry $expiry How long the token is good for. The default is
     *        {@see ApiTokenExpiry::Never}, which is what every token minted before this
     *        existed holds, so nothing that works today stops working.
     * @return Result<array{token: string, model: ApiToken}>
     */
    public function mint(
        string $label,
        array $scopes,
        array $pathMappings = [],
        ApiTokenExpiry $expiry = ApiTokenExpiry::DEFAULT,
    ): Result {
        $label = trim($label);
        if ($label === '') {
            return Result::invalidArgumentFailure('A token label is required.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $normalizedScopes = $this->normalizeScopes($scopes);
        if ($normalizedScopes === []) {
            return Result::invalidArgumentFailure('At least one valid scope is required.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return $this->store($label, $normalizedScopes, $pathMappings, $expiry->expiresAt());
    }

    /**
     * Mint a token for the app's own use, holding {@see INTERNAL_SCOPES} only.
     *
     * It is a separate entry point rather than a flag on {@see mint()}, because this one
     * accepts scopes the user may not grant and rejects every scope the user may. Neither
     * path can be talked into the other's vocabulary.
     *
     * @param list<string> $scopes
     * @return Result<array{token: string, model: ApiToken}>
     */
    public function mintInternal(string $label, array $scopes): Result
    {
        $label = trim($label);
        if ($label === '') {
            return Result::invalidArgumentFailure('A token label is required.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $internal = [];
        foreach ($scopes as $scope) {
            $scope = trim($scope);
            if ($scope !== '' && in_array($scope, self::INTERNAL_SCOPES, true) && !in_array($scope, $internal, true)) {
                $internal[] = $scope;
            }
        }

        if ($internal === []) {
            return Result::invalidArgumentFailure('At least one internal scope is required.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        // Internal tokens are the app talking to itself over loopback, so there is no
        // foreign path dialect to reconcile - never a mapping. They do not expire either:
        // the app mints one when it finds none, so an expiry would only be a clock that
        // makes it re-mint, and nothing would be safer for it.
        return $this->store($label, $internal, [], null);
    }

    /**
     * Generates the secret, persists it, and hands back the plaintext once. Scope
     * validation belongs to the caller, so the list has already been through whichever
     * of the two vocabularies applies.
     *
     * @param non-empty-list<string> $scopes
     * @param list<array{remote: string, local: string}> $pathMappings
     * @param string|null $expiresAt The moment the token stops being accepted, null for never.
     * @return Result<array{token: string, model: ApiToken}>
     */
    private function store(string $label, array $scopes, array $pathMappings, ?string $expiresAt): Result
    {
        $plaintext = self::TOKEN_PREFIX . bin2hex(random_bytes(self::TOKEN_RANDOM_BYTES));

        $createResult = $this->apiTokenRepository
            ->create($label, $plaintext, $scopes, $pathMappings, $expiresAt)
            ->log($this->resultHandler, __METHOD__);
        if ($createResult->isFailure()) {
            return $createResult;
        }

        $model = new ApiToken(
            id        : $createResult->getValue(),
            label     : $label,
            token     : $plaintext,
            scopes    : $scopes,
            revokedAt : null,
            lastUsedAt: null,
            createdAt : '',
            updatedAt : '',
            pathMappings: $pathMappings,
            expiresAt : $expiresAt,
        );

        $this->logger->info(sprintf(
            'Minted API token "%s" (prefix %s…), %s.',
            LogText::name($label),
            $model->displayPrefix(),
            $expiresAt === null ? 'no expiry' : 'expiring ' . $expiresAt,
        ), LogCategory::forClass(self::class));

        return Result::successWithArray(
            ['token' => $plaintext, 'model' => $model],
            'Token minted.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Whether a token carries the prefix every token minted now carries. A settings file
     * from before the prefix changed can carry one without it, which the import leaves out.
     */
    public static function hasCurrentPrefix(#[\SensitiveParameter] string $token): bool
    {
        return str_starts_with($token, self::TOKEN_PREFIX);
    }

    /**
     * Verifies a presented bearer token. On success it returns the matching token, which
     * is neither revoked nor past its expiry date, and stamps its last_used_at as a best
     * effort.
     *
     * The three refusals are separate Results so a log says which it was, and the caller
     * flattens them into one 401, because telling an unauthenticated caller whether a
     * token exists at all is a question it has no business asking.
     *
     * @return Result<ApiToken>
     */
    public function verify(#[\SensitiveParameter] string $presentedToken): Result
    {
        $presentedToken = trim($presentedToken);
        if ($presentedToken === '') {
            return Result::invalidArgumentFailure('No token presented.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if (!self::hasCurrentPrefix($presentedToken)) {
            return Result::invalidArgumentFailure('Unknown API token.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $lookupResult = $this->apiTokenRepository->findByToken($presentedToken)->log($this->resultHandler, __METHOD__);
        if ($lookupResult->isFailure()) {
            return $lookupResult;
        }

        $token = $lookupResult->getValue();
        if ($token === null || !hash_equals($token->token, $presentedToken)) {
            return Result::invalidArgumentFailure('Unknown API token.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if ($token->isRevoked()) {
            return Result::invalidArgumentFailure('API token has been revoked.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if ($token->isExpired()) {
            return Result::invalidArgumentFailure('API token has expired.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // A best-effort audit stamp. A failure here must not block a valid caller, and nor must the
        // wait for the database while Optimize Databases compacts it, so a call then leaves no stamp.
        if (!(new DatabaseCompaction())->isUnderWay()) {
            $this->apiTokenRepository->touchLastUsed($token->id)->log($this->resultHandler, __METHOD__);
        }

        return Result::successWithObject($token, 'Token verified.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Filter a caller-supplied scope list down to the known, unique scopes.
     *
     * @param list<string> $scopes
     * @return list<string>
     */
    public function normalizeScopes(array $scopes): array
    {
        $clean = [];
        foreach ($scopes as $scope) {
            $scope = trim($scope);
            if ($scope !== '' && in_array($scope, self::SCOPES, true) && !in_array($scope, $clean, true)) {
                $clean[] = $scope;
            }
        }

        return $clean;
    }
}
