<?php

namespace Tests\Integration;

use CampusDrive\Infrastructure\Database\InvitationRepository;
use CampusDrive\Infrastructure\Database\UserRepository;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SqlScript;

/**
 * Upgrades a version 2 database (tests/Fixtures/schema-v2.sql) with utils/migrate.sql and checks the result:
 * the copy of the memberships and ambassador roles to promotion_members, the placeholder university, and
 * a schema identical to init.sql.
 *
 * Every test drops all the tables of its database, so it needs a database of its own, named in
 * MIGRATION_TEST_DB_NAME (its name must contain "migration"). Host, user and password default to DB_*.
 * Skipped when MIGRATION_TEST_DB_NAME is not set.
 */
final class MigrationTest extends TestCase
{
    private const MIGRATION = __DIR__ . '/../../utils/migrate.sql';
    private const SCHEMA_V2 = __DIR__ . '/../Fixtures/schema-v2.sql';

    private PDO $db;
    private string $databaseName;

    protected function setUp(): void
    {
        $name = getenv('MIGRATION_TEST_DB_NAME');
        if (!$name) {
            $this->markTestSkipped('MIGRATION_TEST_DB_NAME is not set.');
        }
        if ($name === DB_NAME || !str_contains($name, 'migration')) {
            $this->fail('MIGRATION_TEST_DB_NAME must name a dedicated database whose name contains "migration": its tables are dropped.');
        }
        $host = getenv('MIGRATION_TEST_DB_HOST') ?: DB_HOST;
        $this->databaseName = $name;
        $this->db = new PDO(
            sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $host, $name),
            getenv('MIGRATION_TEST_DB_USER') ?: DB_USER,
            getenv('MIGRATION_TEST_DB_PASSWORD') ?: DB_PASSWORD,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
        $this->dropAllTables();
        SqlScript::run($this->db, self::SCHEMA_V2);
    }

    private function dropAllTables(): void
    {
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($this->db->query('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"')->fetchAll(PDO::FETCH_NUM) as [$table]) {
            $this->db->exec('DROP TABLE `' . str_replace('`', '``', $table) . '`');
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    private function migrate(): void
    {
        SqlScript::run($this->db, self::MIGRATION);
    }

    private function uuid(): string
    {
        return (string) $this->db->query('SELECT UUID()')->fetchColumn();
    }

    private function addUser(string $email, string $role, ?string $promotionId = null): string
    {
        $id = $this->uuid();
        $this->db->prepare('INSERT INTO users (id, email, password, role, promotion_id) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $email, 'hash', $role, $promotionId]);
        return $id;
    }

    private function addPromotion(string $name, ?string $createdBy, string $status = 'active'): string
    {
        $id = $this->uuid();
        $this->db->prepare('INSERT INTO promotions (id, name, status, created_by) VALUES (?, ?, ?, ?)')
            ->execute([$id, $name, $status, $createdBy]);
        return $id;
    }

    private function setPromotion(string $userId, ?string $promotionId): void
    {
        $this->db->prepare('UPDATE users SET promotion_id = ? WHERE id = ?')->execute([$promotionId, $userId]);
    }

    /**
     * @return array<string, string> "promotion_id/user_id" => role
     */
    private function memberships(): array
    {
        $rows = $this->db->query('SELECT promotion_id, user_id, role FROM promotion_members')->fetchAll();
        $memberships = [];
        foreach ($rows as $row) {
            $memberships[$row['promotion_id'] . '/' . $row['user_id']] = $row['role'];
        }
        ksort($memberships);
        return $memberships;
    }

    /**
     * Seeds a version 2 database with the cases the migration must handle.
     *
     * @return array<string, string> ids by name
     */
    private function seed(): array
    {
        $ids = [];
        // A: created by its ambassador, with a student.
        $ids['ambassador'] = $this->addUser('ambassador@example.com', 'ambassador');
        $ids['A'] = $this->addPromotion('A', $ids['ambassador']);
        $this->setPromotion($ids['ambassador'], $ids['A']);
        $ids['student'] = $this->addUser('student@example.com', 'student', $ids['A']);
        // B: requested from the settings page by a student, who kept the student role after approval.
        $ids['requester'] = $this->addUser('requester@example.com', 'student');
        $ids['B'] = $this->addPromotion('B', $ids['requester']);
        $this->setPromotion($ids['requester'], $ids['B']);
        // C: its creator was deleted, nobody left.
        $ids['C'] = $this->addPromotion('C', null);
        // D: pending, its creator (an ambassador account) is waiting for the approval.
        $ids['pendingOwner'] = $this->addUser('pending@example.com', 'ambassador');
        $ids['D'] = $this->addPromotion('D', $ids['pendingOwner'], 'pending');
        $this->setPromotion($ids['pendingOwner'], $ids['D']);
        // E: its creator moved to A as a student; E has another ambassador.
        $ids['mover'] = $this->addUser('mover@example.com', 'student', $ids['A']);
        $ids['E'] = $this->addPromotion('E', $ids['mover']);
        $ids['ambassadorE'] = $this->addUser('ambassador-e@example.com', 'ambassador', $ids['E']);
        // F: its creator moved to A; F has members but no ambassador.
        $ids['leaver'] = $this->addUser('leaver@example.com', 'student', $ids['A']);
        $ids['F'] = $this->addPromotion('F', $ids['leaver']);
        $ids['memberF'] = $this->addUser('member-f@example.com', 'student', $ids['F']);
        // No promotion at all.
        $ids['loner'] = $this->addUser('loner@example.com', 'student');
        $ids['admin'] = (string) $this->db->query("SELECT id FROM users WHERE role = 'admin'")->fetchColumn();

        $this->db->prepare('INSERT INTO invitations (email, promotion_id, token) VALUES (?, ?, ?)')
            ->execute(['invited@example.com', $ids['A'], bin2hex(random_bytes(16))]);
        return $ids;
    }

    public function testMigrationCopiesMembershipsAndAmbassadors(): void
    {
        $ids = $this->seed();

        $this->migrate();

        $this->assertSame('3', $this->db->query("SELECT value FROM settings WHERE setting_key = 'db_version'")->fetchColumn());
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM users WHERE last_login_at IS NULL OR last_login_at < NOW() - INTERVAL 1 MINUTE')->fetchColumn(),
            'the existing accounts count their inactivity from the migration');
        $expected = [
            $ids['A'] . '/' . $ids['ambassador'] => 'ambassador',
            $ids['A'] . '/' . $ids['student'] => 'member',
            $ids['A'] . '/' . $ids['mover'] => 'member',
            $ids['A'] . '/' . $ids['leaver'] => 'member',
            $ids['B'] . '/' . $ids['requester'] => 'ambassador',
            $ids['D'] . '/' . $ids['pendingOwner'] => 'ambassador',
            $ids['E'] . '/' . $ids['ambassadorE'] => 'ambassador',
            $ids['F'] . '/' . $ids['memberF'] => 'member',
            $ids['F'] . '/' . $ids['leaver'] => 'ambassador',
        ];
        ksort($expected);
        $this->assertSame($expected, $this->memberships());

        $roles = $this->db->query('SELECT id, role FROM users')->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame('admin', $roles[$ids['admin']]);
        unset($roles[$ids['admin']]);
        $this->assertSame(['student'], array_values(array_unique($roles)));

        // The memberships were copied: the old column and its foreign key are gone.
        $column = $this->db->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'promotion_id'"
        )->fetchColumn();
        $this->assertSame(0, (int) $column);
        $foreignKeys = $this->db->query(
            "SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND REFERENCED_TABLE_NAME = 'promotions'"
        )->fetchColumn();
        $this->assertSame(0, (int) $foreignKeys);
    }

    public function testExistingPromotionsStayHiddenInTheDefaultUniversity(): void
    {
        $ids = $this->seed();

        $this->migrate();

        $universities = $this->db->query('SELECT id, name, domains FROM universities')->fetchAll();
        $this->assertCount(1, $universities);
        $this->assertSame('Default university', $universities[0]['name']);
        $this->assertSame('', $universities[0]['domains']);

        $promotions = $this->db->query('SELECT id, university_id, visibility, join_policy, description FROM promotions')->fetchAll();
        $this->assertCount(6, $promotions);
        foreach ($promotions as $promotion) {
            $this->assertSame($universities[0]['id'], $promotion['university_id']);
            $this->assertSame('hidden', $promotion['visibility']);
            $this->assertSame('invite', $promotion['join_policy']);
            $this->assertNull($promotion['description']);
        }

        // The invitation sent before the migration expired with it.
        $invitation = $this->db->query('SELECT expires_at <= NOW() AS expired, is_used FROM invitations')->fetch();
        $this->assertSame(1, (int) $invitation['expired']);
        $this->assertSame(0, (int) $invitation['is_used']);
        $this->assertSame(
            $ids['ambassador'],
            $this->db->query("SELECT created_by FROM promotions WHERE name = 'A'")->fetchColumn()
        );
    }

    public function testMigrationOfAnEmptyDatabaseCreatesNoUniversity(): void
    {
        $this->migrate();

        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM universities')->fetchColumn());
        $this->assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM promotion_members')->fetchColumn());
    }

    public function testMigrationCanRunAgain(): void
    {
        $this->seed();
        $this->migrate();
        $memberships = $this->memberships();

        // Up to date: nothing happens.
        $this->migrate();
        $this->assertSame($memberships, $this->memberships());

        // Interrupted after its last change but before the version was written: the version 3 block runs again.
        $this->db->exec("UPDATE settings SET value = '2' WHERE setting_key = 'db_version'");
        $this->migrate();
        $this->assertSame($memberships, $this->memberships());
        $this->assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM universities')->fetchColumn());
        $this->assertSame('3', $this->db->query("SELECT value FROM settings WHERE setting_key = 'db_version'")->fetchColumn());
    }

    public function testTheTokensAreHashedOnceAndTheActivationLinksKeepWorking(): void
    {
        $ids = $this->seed();
        $activation = bin2hex(random_bytes(16));
        $invitation = bin2hex(random_bytes(32));
        $this->db->prepare('UPDATE users SET activation_token = ?, password = ? WHERE id = ?')
            ->execute([$activation, password_hash('Secret123!', PASSWORD_DEFAULT), $ids['student']]);
        $this->db->prepare('UPDATE invitations SET token = ?')->execute([$invitation]);

        $this->migrate();
        $this->migrate();

        $this->assertSame([hash('sha256', $activation)], $this->db->query('SELECT activation_token FROM users WHERE activation_token IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame([hash('sha256', $invitation)], $this->db->query('SELECT token FROM invitations')->fetchAll(PDO::FETCH_COLUMN));
        // The invitations expire at the migration: only the activation links are still usable.
        $this->assertNull((new InvitationRepository($this->db))->getInvitationByToken($invitation));
        $this->assertTrue((new UserRepository($this->db))->activateUser($activation, 'Secret123!'));
    }

    public function testACascadeUniversityKeyFromAnEarlierRunBecomesRestrict(): void
    {
        $this->seed();
        $this->migrate();
        $this->db->exec('ALTER TABLE promotions DROP FOREIGN KEY promotions_university_fk');
        $this->db->exec('ALTER TABLE promotions ADD CONSTRAINT promotions_university_fk FOREIGN KEY (university_id) REFERENCES universities(id) ON DELETE CASCADE');
        $this->db->exec("UPDATE settings SET value = '2' WHERE setting_key = 'db_version'");

        $this->migrate();
        $rules = $this->db->query(
            "SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'promotions' AND REFERENCED_TABLE_NAME = 'universities'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['RESTRICT'], $rules);
    }

    public function testRejectsADatabaseNewerThanTheScript(): void
    {
        $this->db->exec("UPDATE settings SET value = '99' WHERE setting_key = 'db_version'");

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('newer than this migration script');
        $this->migrate();
    }

    public function testMigratedSchemaMatchesInitSql(): void
    {
        $this->migrate();
        $migrated = $this->describe($this->databaseName);

        // init.sql is loaded into a fresh database: reuse this one.
        $this->dropAllTables();
        SqlScript::run($this->db, __DIR__ . '/../../../init.sql');
        $fresh = $this->describe($this->databaseName);

        $this->assertSame($fresh['columns'], $migrated['columns']);
        $this->assertSame($fresh['foreign_keys'], $migrated['foreign_keys']);
        $this->assertSame($fresh['indexes'], $migrated['indexes']);
    }

    /**
     * Columns, foreign keys and indexes, without the names MariaDB generates.
     *
     * @return array{columns: list<string>, foreign_keys: list<string>, indexes: list<string>}
     */
    private function describe(string $schema): array
    {
        $columns = $this->db->prepare(
            'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
             FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, COLUMN_NAME'
        );
        $columns->execute([$schema]);
        $foreignKeys = $this->db->prepare(
            'SELECT k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE
             FROM information_schema.KEY_COLUMN_USAGE k
             JOIN information_schema.REFERENTIAL_CONSTRAINTS r
               ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME
             WHERE k.TABLE_SCHEMA = ? AND k.REFERENCED_TABLE_NAME IS NOT NULL
             ORDER BY k.TABLE_NAME, k.COLUMN_NAME'
        );
        $foreignKeys->execute([$schema]);
        $indexes = $this->db->prepare(
            "SELECT TABLE_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS columns, NON_UNIQUE, INDEX_NAME = 'PRIMARY' AS is_primary
             FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ?
             GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE ORDER BY TABLE_NAME, columns, NON_UNIQUE"
        );
        $indexes->execute([$schema]);

        $join = static fn(array $row): string => implode(' | ', array_map(static fn($v) => $v ?? 'NULL', $row));
        return [
            'columns' => array_map($join, $columns->fetchAll(PDO::FETCH_NUM)),
            'foreign_keys' => array_map($join, $foreignKeys->fetchAll(PDO::FETCH_NUM)),
            'indexes' => array_values(array_unique(array_map($join, $indexes->fetchAll(PDO::FETCH_NUM)))),
        ];
    }
}
