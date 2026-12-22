<?php

namespace CampusDrive\Infrastructure\Database;

use InvalidArgumentException;
use RuntimeException;

/**
 * Universities and the email domains that belong to them.
 *
 * universities.domains holds the domains as a comma-separated list, lowercase and without spaces,
 * so that FIND_IN_SET can match one. A domain belongs to one university at most: a user's university
 * is the one listing the domain of their email address, and an unlisted domain gives none.
 */
final class UniversityRepository extends DatabaseRepository
{
    private const DOMAIN_PATTERN = '/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/';

    /**
     * Lowercases a domain and strips spaces and a leading "@". Returns null if it is not a valid domain name.
     */
    public static function normalizeDomain(string $domain): ?string
    {
        $domain = ltrim(strtolower(trim($domain)), '@');
        return preg_match(self::DOMAIN_PATTERN, $domain) === 1 ? $domain : null;
    }

    /**
     * @param string|list<string> $domains a list, or a string separated by commas, spaces or new lines
     * @return list<string> unique, sorted domains
     * @throws InvalidArgumentException 'invalid_university_domain' if one of them is not a valid domain name
     */
    public static function normalizeDomains(string|array $domains): array
    {
        if (is_string($domains)) {
            $domains = preg_split('/[\s,]+/', $domains, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        $normalized = [];
        foreach ($domains as $domain) {
            $value = self::normalizeDomain((string) $domain);
            if ($value === null) {
                throw new InvalidArgumentException('invalid_university_domain');
            }
            $normalized[$value] = true;
        }
        $normalized = array_keys($normalized);
        sort($normalized);
        return $normalized;
    }

    /**
     * Domain part of an email address, normalized, or null.
     */
    public static function emailDomain(string $email): ?string
    {
        $at = strrpos($email, '@');
        return $at === false ? null : self::normalizeDomain(substr($email, $at + 1));
    }

    /**
     * @return list<array{id: string, name: string, domains: list<string>, promotion_count: int}>
     */
    public function listUniversities(): array
    {
        $rows = $this->connection()->query(
            'SELECT u.id, u.name, u.domains, COUNT(p.id) AS promotion_count
             FROM universities u
             LEFT JOIN promotions p ON p.university_id = u.id
             GROUP BY u.id, u.name, u.domains
             ORDER BY u.name'
        )->fetchAll();
        return array_map(
            static fn(array $row): array => self::hydrate($row) + ['promotion_count' => (int) $row['promotion_count']],
            $rows
        );
    }

    /**
     * @return array{id: string, name: string, domains: list<string>}|null
     */
    public function getUniversity(string $id): ?array
    {
        $stmt = $this->connection()->prepare('SELECT id, name, domains FROM universities WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ? self::hydrate($row) : null;
    }

    /**
     * @return array{id: string, name: string, domains: list<string>}|null
     */
    public function findByName(string $name): ?array
    {
        $stmt = $this->connection()->prepare('SELECT id, name, domains FROM universities WHERE name = ? LIMIT 1');
        $stmt->execute([trim($name)]);
        $row = $stmt->fetch();
        return $row ? self::hydrate($row) : null;
    }

    /**
     * @return array{id: string, name: string, domains: list<string>}|null
     */
    public function findByDomain(string $domain): ?array
    {
        $domain = self::normalizeDomain($domain);
        if ($domain === null) {
            return null;
        }
        $stmt = $this->connection()->prepare('SELECT id, name, domains FROM universities WHERE FIND_IN_SET(?, domains) > 0 LIMIT 1');
        $stmt->execute([$domain]);
        $row = $stmt->fetch();
        return $row ? self::hydrate($row) : null;
    }

    /**
     * University of an email address, from its domain.
     *
     * @return array{id: string, name: string, domains: list<string>}|null
     */
    public function findByEmail(string $email): ?array
    {
        $domain = self::emailDomain($email);
        return $domain === null ? null : $this->findByDomain($domain);
    }

    /**
     * University of a user, from the domain of their email address.
     *
     * @return array{id: string, name: string, domains: list<string>}|null
     */
    public function findForUser(string $userId): ?array
    {
        $stmt = $this->connection()->prepare('SELECT email FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $email = $stmt->fetchColumn();
        return is_string($email) ? $this->findByEmail($email) : null;
    }

    /**
     * @param string|list<string> $domains
     * @throws InvalidArgumentException 'invalid_university_name', 'university_name_taken', 'invalid_university_domain'
     *                                   or 'university_domain_taken'
     */
    public function createUniversity(string $name, string|array $domains = []): string
    {
        $name = self::validName($name);
        $domains = self::normalizeDomains($domains);

        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $this->assertNameFree($name, null);
            $this->assertDomainsFree($domains, null);
            $id = $connection->query('SELECT UUID()')->fetchColumn();
            if (!is_string($id)) {
                throw new RuntimeException('Could not generate a university UUID.');
            }
            $stmt = $connection->prepare('INSERT INTO universities (id, name, domains) VALUES (?, ?, ?)');
            $stmt->execute([$id, $name, implode(',', $domains)]);
            $connection->commit();
            return $id;
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /**
     * @throws InvalidArgumentException 'invalid_university_name', 'university_name_taken' or 'admin_record_missing'
     */
    public function renameUniversity(string $id, string $name): void
    {
        $name = self::validName($name);
        if ($this->getUniversity($id) === null) {
            throw new InvalidArgumentException('admin_record_missing');
        }
        $this->assertNameFree($name, $id);
        $stmt = $this->connection()->prepare('UPDATE universities SET name = ? WHERE id = ?');
        $stmt->execute([$name, $id]);
    }

    /**
     * Replaces the domains of a university.
     *
     * A domain listed by another university is refused, unless $move is true: it is then removed from
     * that university first.
     *
     * @param string|list<string> $domains
     * @throws InvalidArgumentException 'invalid_university_domain', 'university_domain_taken' or 'admin_record_missing'
     */
    public function setDomains(string $id, string|array $domains, bool $move = false): void
    {
        $domains = self::normalizeDomains($domains);

        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $stmt = $connection->prepare('SELECT id FROM universities WHERE id = ? FOR UPDATE');
            $stmt->execute([$id]);
            if ($stmt->fetchColumn() === false) {
                throw new InvalidArgumentException('admin_record_missing');
            }
            if ($move) {
                $this->removeDomainsFromOthers($domains, $id);
            } else {
                $this->assertDomainsFree($domains, $id);
            }
            $stmt = $connection->prepare('UPDATE universities SET domains = ? WHERE id = ?');
            $stmt->execute([implode(',', $domains), $id]);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /**
     * Changes the name and the domains of a university at once: if one is refused, nothing is saved.
     *
     * @param string|list<string> $domains
     * @throws InvalidArgumentException 'invalid_university_name', 'university_name_taken', 'invalid_university_domain',
     *                                   'university_domain_taken' or 'admin_record_missing'
     */
    public function updateUniversity(string $id, string $name, string|array $domains, bool $move = false): void
    {
        $name = self::validName($name);
        $domains = self::normalizeDomains($domains);

        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $stmt = $connection->prepare('SELECT id FROM universities WHERE id = ? FOR UPDATE');
            $stmt->execute([$id]);
            if ($stmt->fetchColumn() === false) {
                throw new InvalidArgumentException('admin_record_missing');
            }
            $this->assertNameFree($name, $id);
            if ($move) {
                $this->removeDomainsFromOthers($domains, $id);
            } else {
                $this->assertDomainsFree($domains, $id);
            }
            $stmt = $connection->prepare('UPDATE universities SET name = ?, domains = ? WHERE id = ?');
            $stmt->execute([$name, implode(',', $domains), $id]);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    /**
     * Adds domains to a university, keeping the ones it already has.
     *
     * @param string|list<string> $domains
     */
    public function addDomains(string $id, string|array $domains, bool $move = false): void
    {
        $university = $this->getUniversity($id);
        if ($university === null) {
            throw new InvalidArgumentException('admin_record_missing');
        }
        $this->setDomains($id, array_merge($university['domains'], self::normalizeDomains($domains)), $move);
    }

    /**
     * Deletes a university that has no promotion. A university with promotions is refused: deleting it would
     * delete its promotions and their files (ON DELETE CASCADE).
     *
     * @throws InvalidArgumentException 'university_has_promotions' or 'admin_record_missing'
     */
    public function deleteUniversity(string $id): void
    {
        $stmt = $this->connection()->prepare(
            'DELETE FROM universities WHERE id = ? AND NOT EXISTS (SELECT 1 FROM promotions WHERE university_id = ?)'
        );
        $stmt->execute([$id, $id]);
        if ($stmt->rowCount() === 0) {
            throw new InvalidArgumentException(
                $this->getUniversity($id) === null ? 'admin_record_missing' : 'university_has_promotions'
            );
        }
    }

    private function assertNameFree(string $name, ?string $exceptId): void
    {
        $owner = $this->findByName($name);
        if ($owner !== null && $owner['id'] !== $exceptId) {
            throw new InvalidArgumentException('university_name_taken');
        }
    }

    /**
     * @param list<string> $domains normalized
     */
    private function assertDomainsFree(array $domains, ?string $exceptId): void
    {
        foreach ($domains as $domain) {
            $owner = $this->findByDomain($domain);
            if ($owner !== null && $owner['id'] !== $exceptId) {
                throw new InvalidArgumentException('university_domain_taken');
            }
        }
    }

    /**
     * @param list<string> $domains normalized
     */
    private function removeDomainsFromOthers(array $domains, string $exceptId): void
    {
        $update = $this->connection()->prepare('UPDATE universities SET domains = ? WHERE id = ?');
        foreach ($domains as $domain) {
            $owner = $this->findByDomain($domain);
            if ($owner !== null && $owner['id'] !== $exceptId) {
                $remaining = array_values(array_diff($owner['domains'], [$domain]));
                $update->execute([implode(',', $remaining), $owner['id']]);
            }
        }
    }

    private static function validName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name, 'UTF-8') > 255) {
            throw new InvalidArgumentException('invalid_university_name');
        }
        return $name;
    }

    /**
     * @param array{id: string, name: string, domains: ?string, ...} $row
     * @return array{id: string, name: string, domains: list<string>}
     */
    private static function hydrate(array $row): array
    {
        $domains = $row['domains'] === null || $row['domains'] === ''
            ? []
            : array_values(array_filter(explode(',', $row['domains']), static fn(string $d): bool => $d !== ''));
        return ['id' => (string) $row['id'], 'name' => (string) $row['name'], 'domains' => $domains];
    }
}
