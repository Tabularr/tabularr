<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\TitleTagPolicyService;
use App\Library\TitleTags\TitleTagRuleRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\TitleTagPolicyFixture;

/**
 * Rules and policies share tag_definitions / tag_definition_tags / tag_definition_titles
 * since v47, discriminated by `kind`. Every mutation path must therefore prove the kind
 * of the id it was handed BEFORE touching the shared tables. A policy save or delete
 * aimed at a rule's id (stale UI row, double submit, crafted request) must not be able
 * to rewrite or strip that rule's output tags, and vice versa.
 *
 * These are regression tests for the v47 review findings: the policy INSERT path read
 * its new id from the affected-row count (always 1. Rule 1's id), and the policy
 * delete / rule delete paths swept the shared junction before verifying the kind.
 */
final class TitleTagCrossKindIsolationTest extends TestCase
{
    private SqliteConnection $db;
    private TitleTagRuleRepository $rules;
    private TitleTagPolicyService $policies;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = ON'));
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema(
            $mainDatabase,
            new SchemaDdlOperations($mainDatabase, $logger),
        ))->create();

        $this->rules = new TitleTagRuleRepository($mainDatabase, $logger, $factory, resultHandler: new \App\Core\Utils\ResultHandler($logger), );
        $this->policies = new TitleTagPolicyService(
            $mainDatabase,
            $logger,
            $factory,
            new MediaWriteTransaction(
                $mainDatabase,
                $logger,
                $factory,
            ),
            TitleTagPolicyFixture::noTitlePaths(),
        );

        foreach ([[1, 'alpha'], [2, 'beta']] as [$id, $label]) {
            self::assertTrue($this->db->exec(sprintf(
                "INSERT INTO tags (id, tag_key, label, label_normalized, description, created_at, updated_at)
                 VALUES (%d, '%s', '%s', '%s', '', '2026-01-01 00:00:00', '2026-01-01 00:00:00')",
                $id,
                $label,
                $label,
                $label,
            )));
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testCreatingAPolicyBindsItsTagsToItsOwnDefinitionRow(): void
    {
        $ruleId = $this->createRule('Rule one', [1]);
        self::assertSame(1, $ruleId);

        $saved = $this->policies->save(null, 'Policy one', 'block_mutation', true, [2]);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        $policyId = $saved->getValue();

        self::assertNotSame($ruleId, $policyId, 'The policy must get its own definition id.');
        self::assertSame([1], $this->junctionTags($ruleId), "The rule's output tags must survive a policy save.");
        self::assertSame([2], $this->junctionTags($policyId), 'The policy tags must bind to the policy id.');
    }

    public function testUpdatingAPolicyWithARuleIdFailsAndLeavesTheRuleAlone(): void
    {
        $ruleId = $this->createRule('Rule one', [1]);

        $saved = $this->policies->save($ruleId, 'Hijack', 'block_mutation', true, [2]);

        self::assertTrue($saved->isFailure(), 'A policy update aimed at a rule id must fail.');
        self::assertSame([1], $this->junctionTags($ruleId));
        self::assertSame('rule', $this->definitionKind($ruleId));
        self::assertSame('Rule one', $this->definitionName($ruleId));
    }

    public function testDeletingAPolicyWithARuleIdLeavesTheRuleAlone(): void
    {
        $ruleId = $this->createRule('Rule one', [1]);

        $deleted = $this->policies->delete($ruleId);

        self::assertTrue($deleted->isSuccess(), $deleted->getMessage());
        self::assertSame(0, $deleted->getValue(), 'Nothing may be reported deleted.');
        self::assertSame([1], $this->junctionTags($ruleId), "The rule's output tags must survive a policy delete.");
        self::assertSame('rule', $this->definitionKind($ruleId));
    }

    public function testDeletingARuleWithAPolicyIdLeavesThePolicyAlone(): void
    {
        $saved = $this->policies->save(null, 'Policy one', 'block_mutation', true, [2]);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        $policyId = $saved->getValue();

        $deleted = $this->rules->deleteRule($policyId);

        self::assertTrue($deleted->isSuccess(), $deleted->getMessage());
        self::assertSame([2], $this->junctionTags($policyId), "The policy's tag scope must survive a rule delete.");
        self::assertSame('policy', $this->definitionKind($policyId));
    }

    /** @param list<int> $tagIds */
    private function createRule(string $name, array $tagIds): int
    {
        $saved = $this->rules->saveRow(null, $name, mb_strtolower($name), true, 'add_only', 'any_file', '', []);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        $ruleId = $saved->getValue();
        $outputs = $this->rules->replaceOutputTags($ruleId, $tagIds);
        self::assertTrue($outputs->isSuccess(), $outputs->getMessage());

        return $ruleId;
    }

    /** @return list<int> */
    private function junctionTags(int $definitionId): array
    {
        $tags = [];
        $result = $this->db->query(
            'SELECT tag_id FROM tag_definition_tags WHERE definition_id = ' . $definitionId . ' ORDER BY tag_id',
        );
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $tags[] = Cast::toInt($row['tag_id'] ?? 0);
        }

        return $tags;
    }

    private function definitionKind(int $definitionId): string
    {
        return Cast::toString($this->db->querySingle(
            'SELECT kind FROM tag_definitions WHERE id = ' . $definitionId,
        ));
    }

    private function definitionName(int $definitionId): string
    {
        return Cast::toString($this->db->querySingle(
            'SELECT name FROM tag_definitions WHERE id = ' . $definitionId,
        ));
    }
}
