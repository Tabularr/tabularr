<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Config\AppSettingsRepository;
use App\Config\SettingsRegistry;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * A registered setting's default is declared once, in {@see SettingsRegistry}. This rule
 * flags restated defaults and web reads that bypass hydrated Config.
 *
 * Shape 1 is the legacy getters. `$config->get{String,Bool,Int,Database}Setting('<key>', …)`
 * where `<key>` is a registered setting must go through the registry-backed wrappers
 * `Config::settingString()` / `settingInt()` / `settingBool()` (or, for a fresher-than-
 * hydration read, a direct repo read with `SettingsRegistry::default*()` as the fallback).
 * Restating a default inline is the drift this design exists to make unrepresentable.
 *
 * Shape 2 is `$document['<key>'] ?? <literal>`. {@see \App\Config\Config} hydrates most
 * of its fields straight out of the decoded config.json array, with no getter call for
 * shape 1 to see. `$globalConfig['tdarr_cache_ttl'] ?? 60` restated a default the
 * registry had moved to 3600, and the app used a one-minute Tdarr cache TTL where the
 * catalog, the settings export and every doc said an hour. Config is on this rule's
 * allowlist, which would have silenced that finding a second time, so the allowlist
 * covers shape 1 only.
 *
 * A coalesce whose left side reads a registered literal key out of an array and whose
 * right side is a non-empty scalar literal is therefore flagged too.
 *
 * `?? ''` is not flagged. Empty is the app's "absent" sentinel. It is what
 * {@see \App\Core\Logging\LogPaths::mainLogFilename()} and every directory key are handed
 * to mean "nothing configured", and there it is not a claim about the default.
 *
 * The getter and coalesce checks cover literal registered keys.
 * Web repository reads also cover keys whose types resolve to constant strings.
 * Registered scalar reads use hydrated Config, except the named boot and detail readers.
 * JSON reads remain repository-backed. {@see \Tests\Unit\Config\SettingsKeyOwnershipTest} covers the inventory.
 *
 * @implements Rule<Expr>
 */
final class SettingReadMustUseRegistryDefaultRule implements Rule
{
    /** Direct scalar reads remain for two excluded controllers and persisted worker boot state. */
    private const array WEB_REPOSITORY_READ_ALLOWLIST = [
        'App\\Web\\Controllers\\MediaDetailController',
        'App\\Web\\Controllers\\LibraryStatsController',
        // Worker boot compares persisted version state before its compare-and-set write.
        'App\\Web\\Services\\WebRuntimeBootstrapper',
        // Worker boot claims the recorded move time the same way.
        'App\\Web\\Security\\ListenScopeMoveEvent',
        // The first boot of a new install reads the starter presets marker before its compare-and-set.
        'App\\Web\\Services\\StarterPresetSeeder',
        // The first boot after a template change reads how far the copies were upgraded before its compare-and-set.
        'App\\Web\\Services\\TrackEditor\\TrackTemplateCopyUpgrade',
        // The first boot after a starter rule change reads how far its copies were upgraded the same way.
        'App\\Web\\Services\\StarterRuleCopyUpgrade',
    ];

    /**
     * The legacy getter family this rule polices. The registry-backed setting*() wrappers
     * are absent. Those are the sanctioned replacement.
     *
     * @var array<string, string> getter method => the wrapper to use instead
     */
    private const array GETTER_TO_WRAPPER = [
        'getStringSetting'   => 'settingString',
        'getBoolSetting'     => 'settingBool',
        'getIntSetting'      => 'settingInt',
        'getDatabaseSetting' => 'settingString/settingInt/settingBool',
    ];

    /**
     * @param string[] $allowlistedClasses Fully-qualified class names permitted to read a
     *                                     registered key through the legacy getter.
     */
    public function __construct(
        private readonly array $allowlistedClasses = [],
    ) {}

    public function getNodeType(): string
    {
        return Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ($node instanceof Coalesce) {
            return $this->processCoalesce($node);
        }

        return $node instanceof MethodCall ? $this->processGetterCall($node, $scope) : [];
    }

    /**
     * Shape 2: `$array['<registered key>'] ?? <non-empty scalar literal>`. A default
     * restated at a hydration site, where no getter call exists for shape 1 to see.
     *
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    private function processCoalesce(Coalesce $node): array
    {
        $left = $node->left;
        if (!$left instanceof ArrayDimFetch || !$left->dim instanceof String_) {
            return [];
        }

        $key = $left->dim->value;
        if (!isset(SettingsRegistry::SETTING_DEFAULTS[$key])) {
            return [];
        }
        if (!$this->isRestatedDefault($node->right)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(\sprintf(
                'The fallback for \'%s\' restates the default for a registered setting. Read it '
                . 'through SettingsRegistry::defaultFor(\'%s\') — or default{Int,Bool}() — so the '
                . 'two cannot drift.',
                $key,
                $key,
            ))
                ->identifier('settings.readMustUseRegistryDefault')
                ->line($node->getStartLine())
                ->build(),
        ];
    }

    /**
     * Whether this fallback expression claims to BE the default.
     *
     * A non-empty scalar literal does; `''` does not (it is the "absent" sentinel. See the
     * class docblock), and neither does anything computed, which includes the
     * `SettingsRegistry::default*()` call this rule is asking for.
     */
    private function isRestatedDefault(Expr $fallback): bool
    {
        if ($fallback instanceof String_) {
            return $fallback->value !== '';
        }
        if ($fallback instanceof Int_ || $fallback instanceof Float_) {
            return true;
        }
        if ($fallback instanceof ConstFetch) {
            return \in_array(\strtolower($fallback->name->toString()), ['true', 'false'], true);
        }

        return false;
    }

    /**
     * Shape 1: `$config->get{String,Bool,Int,Database}Setting('<registered key>', <default>)`.
     *
     * @return list<\PHPStan\Rules\IdentifierRuleError>
     */
    private function processGetterCall(MethodCall $node, Scope $scope): array
    {
        if (!$node->name instanceof Identifier) {
            return [];
        }
        $method = $node->name->toString();
        if ($method === 'getByKey') {
            return $this->processWebRepositoryRead($node, $scope);
        }
        if (!isset(self::GETTER_TO_WRAPPER[$method])) {
            return [];
        }

        // Only reads on a Config instance. Other classes may name a getter the same way.
        if (!(new ObjectType(\App\Config\Config::class))->isSuperTypeOf($scope->getType($node->var))->yes()) {
            return [];
        }

        // Only a literal first argument can be checked against the registry; a variable
        // key is out of this rule's scope (the ownership test covers the inventory).
        $args = $node->getArgs();
        if ($args === []) {
            return [];
        }
        $keyNode = $args[0]->value;
        if (!$keyNode instanceof String_) {
            return [];
        }
        $key = $keyNode->value;
        if (!isset(SettingsRegistry::SETTING_DEFAULTS[$key])) {
            return [];
        }

        // The read is legitimate for a small allowlisted set (LogClock's timezone sentinel,
        // and Config's own wrapper delegation).
        $classReflection = $scope->getClassReflection();
        if ($classReflection !== null && \in_array($classReflection->getName(), $this->allowlistedClasses, true)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(\sprintf(
                'Config::%s(\'%s\', …) restates the default for a registered setting. Read it '
                . 'through Config::%s() (no inline default), or — for a fresher-than-hydration '
                . 'read — a direct repo read with SettingsRegistry::default*(\'%s\') as the fallback.',
                $method,
                $key,
                self::GETTER_TO_WRAPPER[$method],
                $key,
            ))
                ->identifier('settings.readMustUseRegistryDefault')
                ->line($node->getStartLine())
                ->build(),
        ];
    }

    /** @return list<\PHPStan\Rules\IdentifierRuleError> */
    private function processWebRepositoryRead(MethodCall $node, Scope $scope): array
    {
        $namespace = $scope->getNamespace() ?? '';
        if ($namespace !== 'App\\Web' && !str_starts_with($namespace, 'App\\Web\\')) {
            return [];
        }
        $class = $scope->getClassReflection()?->getName();
        if (in_array($class, self::WEB_REPOSITORY_READ_ALLOWLIST, true)) {
            return [];
        }
        if (!(new ObjectType(AppSettingsRepository::class))->isSuperTypeOf($scope->getType($node->var))->yes()) {
            return [];
        }
        $args = $node->getArgs();
        if ($args === []) {
            return [];
        }
        $errors = [];
        foreach ($scope->getType($args[0]->value)->getConstantStrings() as $keyType) {
            $key = $keyType->getValue();
            if (!isset(SettingsRegistry::SETTING_DEFAULTS[$key])) {
                continue;
            }
            if (SettingsRegistry::typeFor($key) === 'json') {
                continue;
            }
            $errors[] = RuleErrorBuilder::message(sprintf(
                "Web reads of registered setting '%s' must use hydrated Config through WebSettingsReader instead of AppSettingsRepository::getByKey().",
                $key,
            ))->identifier('settings.webReadMustUseConfig')->line($node->getStartLine())->build();
        }
        return $errors;
    }
}
