<?php

namespace Tests\Integration;

use CampusDrive\Infrastructure\Database\DatabaseConnection;
use CampusDrive\Infrastructure\Database\UniversityRepository;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;

final class UniversityRepositoryTest extends TestCase
{
    private PDO $pdo;
    private UniversityRepository $universities;
    /** @var list<string> */
    private array $ids = [];
    private string $suffix;

    protected function setUp(): void
    {
        $host = getenv('DB_HOST') ?: '127.0.0.1';
        $port = (int) (getenv('DB_PORT') ?: 3306);
        $socket = @fsockopen($host, $port, $errno, $errstr, 1);
        if ($socket === false) {
            $this->markTestSkipped("Database not reachable at {$host}:{$port} ({$errstr})");
        }
        fclose($socket);

        $this->pdo = DatabaseConnection::getConnection();
        $this->universities = new UniversityRepository($this->pdo);
        $this->suffix = bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        $stmt = $this->pdo->prepare('DELETE FROM universities WHERE id = ?');
        foreach ($this->ids as $id) {
            $stmt->execute([$id]);
        }
    }

    private function domain(string $prefix): string
    {
        return "{$prefix}.u{$this->suffix}.fr";
    }

    private function create(string $name, array $domains): string
    {
        $id = $this->universities->createUniversity("{$name} {$this->suffix}", $domains);
        $this->ids[] = $id;
        return $id;
    }

    public function testAUserBelongsToTheUniversityOfTheirEmailDomain(): void
    {
        $id = $this->create('Université A', [$this->domain('etu'), strtoupper($this->domain('staff'))]);

        $this->assertSame([$this->domain('etu'), $this->domain('staff')], $this->universities->getUniversity($id)['domains']);
        $this->assertSame($id, $this->universities->findByEmail('jane@' . strtoupper($this->domain('etu')))['id']);
        $this->assertSame($id, $this->universities->findByDomain($this->domain('staff'))['id']);
        // FIND_IN_SET matches whole domains only.
        $this->assertNull($this->universities->findByDomain('u' . $this->suffix . '.fr'));
        $this->assertNull($this->universities->findByEmail('jane@unknown-' . $this->suffix . '.fr'));
        $this->assertNull($this->universities->findByEmail('not-an-email'));
        $this->assertSame($id, $this->universities->findByName("Université A {$this->suffix}")['id']);
    }

    public function testADomainBelongsToOneUniversityAtMost(): void
    {
        $first = $this->create('First', [$this->domain('shared')]);
        $second = $this->create('Second', []);

        try {
            $this->universities->setDomains($second, [$this->domain('shared')]);
            $this->fail('A domain of another university was accepted.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('university_domain_taken', $e->getMessage());
        }
        try {
            $this->create('Third', [$this->domain('shared')]);
            $this->fail('A domain of another university was accepted.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('university_domain_taken', $e->getMessage());
        }

        $this->universities->setDomains($second, [$this->domain('shared'), $this->domain('other')], move: true);
        $this->assertSame([], $this->universities->getUniversity($first)['domains']);
        $this->assertSame($second, $this->universities->findByDomain($this->domain('shared'))['id']);
    }

    public function testAddDomainsKeepsTheExistingOnesAndRenameChangesTheName(): void
    {
        $id = $this->create('Before', [$this->domain('b')]);

        $this->universities->addDomains($id, $this->domain('a') . ', ' . $this->domain('b'));
        $this->assertSame([$this->domain('a'), $this->domain('b')], $this->universities->getUniversity($id)['domains']);

        $this->universities->renameUniversity($id, "After {$this->suffix}");
        $this->assertSame("After {$this->suffix}", $this->universities->getUniversity($id)['name']);
        $this->assertContains($id, array_column($this->universities->listUniversities(), 'id'));
    }

    public function testUpdateSavesNothingWhenADomainIsRefused(): void
    {
        $this->create('Owner', [$this->domain('owned')]);
        $id = $this->create('Edited', [$this->domain('mine')]);

        try {
            $this->universities->updateUniversity($id, "Renamed {$this->suffix}", [$this->domain('owned')]);
            $this->fail('A domain of another university was accepted.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('university_domain_taken', $e->getMessage());
        }
        $this->assertSame("Edited {$this->suffix}", $this->universities->getUniversity($id)['name']);
        $this->assertSame([$this->domain('mine')], $this->universities->getUniversity($id)['domains']);

        $this->universities->updateUniversity($id, "Renamed {$this->suffix}", [$this->domain('owned'), $this->domain('mine')], move: true);
        $this->assertSame("Renamed {$this->suffix}", $this->universities->getUniversity($id)['name']);
        $this->assertSame($id, $this->universities->findByDomain($this->domain('owned'))['id']);
    }

    public function testNamesAreUnique(): void
    {
        $first = $this->create('Unique', []);
        $second = $this->create('Other', []);

        foreach ([
            fn() => $this->universities->createUniversity("UNIQUE {$this->suffix}"),
            fn() => $this->universities->renameUniversity($second, "Unique {$this->suffix}"),
        ] as $action) {
            try {
                $action();
                $this->fail('A duplicate name was accepted.');
            } catch (InvalidArgumentException $e) {
                $this->assertSame('university_name_taken', $e->getMessage());
            }
        }
        // Keeping its own name is not a conflict.
        $this->universities->renameUniversity($first, "Unique {$this->suffix}");
        $this->assertSame("Unique {$this->suffix}", $this->universities->getUniversity($first)['name']);
    }

    public function testOnlyAUniversityWithoutPromotionsCanBeDeleted(): void
    {
        $id = $this->create('With promotion', []);
        $promotionId = (string) $this->pdo->query('SELECT UUID()')->fetchColumn();
        $this->pdo->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, 'University delete test', 'active', ?)")
            ->execute([$promotionId, $id]);

        try {
            $this->universities->deleteUniversity($id);
            $this->fail('A university with promotions was deleted.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('university_has_promotions', $e->getMessage());
        }
        $listed = array_column($this->universities->listUniversities(), null, 'id');
        $this->assertSame(1, $listed[$id]['promotion_count']);
        // The database refuses it too: the foreign key is RESTRICT, never CASCADE.
        try {
            $this->pdo->prepare('DELETE FROM universities WHERE id = ?')->execute([$id]);
            $this->fail('The database deleted a university with promotions.');
        } catch (\PDOException $e) {
            $this->assertSame('23000', $e->getCode());
        }
        $this->assertNotNull($this->universities->getUniversity($id));

        $this->pdo->prepare('DELETE FROM promotions WHERE id = ?')->execute([$promotionId]);
        $this->universities->deleteUniversity($id);
        $this->assertNull($this->universities->getUniversity($id));

        $this->expectExceptionMessage('admin_record_missing');
        $this->universities->deleteUniversity($id);
    }

    public function testInvalidNamesAndUnknownIdsAreRefused(): void
    {
        foreach (['   ', str_repeat('a', 256)] as $name) {
            try {
                $this->universities->createUniversity($name);
                $this->fail('Invalid name accepted.');
            } catch (InvalidArgumentException $e) {
                $this->assertSame('invalid_university_name', $e->getMessage());
            }
        }
        $this->expectExceptionMessage('admin_record_missing');
        $this->universities->setDomains('00000000-0000-0000-0000-000000000000', []);
    }
}
