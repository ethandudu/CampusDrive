<?php

namespace Tests\Integration;

use CampusDrive\Infrastructure\Database\DatabaseConnection;
use CampusDrive\Infrastructure\Database\InvitationRepository;
use CampusDrive\Infrastructure\Database\UserRepository;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestUniversity;

/**
 * Accounts are created with the global student role, and an invitation can only be used once (register.php).
 */
final class AccountCreationTest extends TestCase
{
    private PDO $pdo;
    private UserRepository $users;
    private InvitationRepository $invitations;
    private ?string $promotionId = null;
    /** @var list<string> */
    private array $emails = [];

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
        $this->users = new UserRepository($this->pdo);
        $this->invitations = new InvitationRepository($this->pdo);
    }

    protected function tearDown(): void
    {
        if (!isset($this->pdo)) {
            return;
        }
        if ($this->promotionId !== null) {
            $this->pdo->prepare('DELETE FROM promotions WHERE id = ?')->execute([$this->promotionId]);
        }
        $stmt = $this->pdo->prepare('DELETE FROM users WHERE email = ?');
        foreach ($this->emails as $email) {
            $stmt->execute([$email]);
        }
    }

    private function email(): string
    {
        return $this->emails[] = 'account_' . bin2hex(random_bytes(6)) . '@example.com';
    }

    private function invitation(?string $expiresAt = null): string
    {
        $expiresAt ??= date('Y-m-d H:i:s', time() + 86400);
        if ($this->promotionId === null) {
            $this->promotionId = (string) $this->pdo->query('SELECT UUID()')->fetchColumn();
            $this->pdo->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, 'Account test', 'active', ?)")
                ->execute([$this->promotionId, TestUniversity::forDomain($this->pdo)]);
        }
        $token = bin2hex(random_bytes(32));
        $this->pdo->prepare('INSERT INTO invitations (email, promotion_id, token, expires_at) VALUES (?, ?, ?, ?)')
            ->execute([$this->email(), $this->promotionId, hash('sha256', $token), $expiresAt]);
        return $token;
    }

    public function testAnUnverifiedAccountMustBeActivated(): void
    {
        $email = $this->email();
        $created = $this->users->createUser($email, password_hash('Secret123!', PASSWORD_DEFAULT));

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $created['activation_token']);
        $this->assertSame('account_not_activated', $this->users->loginUser($email, 'Secret123!')['error'] ?? null);
        $this->assertTrue($this->users->activateUser($created['activation_token'], 'Secret123!'));
        $user = $this->users->loginUser($email, 'Secret123!')[0];
        $this->assertSame($created['id'], $user['id']);
        $this->assertSame('student', $user['role']);
    }

    public function testAnActivationLinkIsUselessWithoutThePassword(): void
    {
        $email = $this->email();
        $token = (string) $this->users->createUser($email, password_hash('Secret123!', PASSWORD_DEFAULT))['activation_token'];

        $this->assertTrue($this->users->isActivationPending($token));
        $stored = $this->pdo->prepare('SELECT activation_token FROM users WHERE email = ?');
        $stored->execute([$email]);
        $this->assertFalse($this->users->isActivationPending((string) $stored->fetchColumn()), 'What the database holds must not open the link.');
        $this->assertFalse($this->users->activateUser($token, 'Another123!'));
        $this->assertFalse($this->users->activateUser(str_repeat('0', 32), 'Secret123!'));
        $this->assertSame('account_not_activated', $this->users->loginUser($email, 'Secret123!')['error'] ?? null);

        $this->assertTrue($this->users->activateUser($token, 'Secret123!'));
        $this->assertFalse($this->users->isActivationPending($token));
        $this->assertFalse($this->users->activateUser($token, 'Secret123!'));
    }

    public function testAPasswordResetActivatesTheAccountForTheOwnerOfTheAddress(): void
    {
        $email = $this->email();
        $token = (string) $this->users->createUser($email, password_hash('Squatter123!', PASSWORD_DEFAULT))['activation_token'];
        $this->users->createPasswordResetToken($email, hash('sha256', $token), time() + 3600);

        $this->assertTrue($this->users->resetPasswordWithToken(hash('sha256', $token), 'Secret123!'));
        $this->assertFalse($this->users->isActivationPending($token));
        $this->assertNull($this->users->loginUser($email, 'Squatter123!'));
        $this->assertSame('student', $this->users->loginUser($email, 'Secret123!')[0]['role']);
    }

    public function testAnAdministratorIsCreatedReadyToSignIn(): void
    {
        $email = $this->email();
        $id = $this->users->createAdmin($email, password_hash('Secret123!', PASSWORD_DEFAULT));

        $user = $this->users->loginUser($email, 'Secret123!')[0];
        $this->assertSame($id, $user['id']);
        $this->assertSame('admin', $user['role']);

        $this->expectException(\InvalidArgumentException::class);
        $this->users->createAdmin($email, password_hash('Secret123!', PASSWORD_DEFAULT));
    }

    public function testAVerifiedAccountCanSignInAtOnce(): void
    {
        $email = $this->email();
        $created = $this->users->createUser($email, password_hash('Secret123!', PASSWORD_DEFAULT), emailVerified: true);

        $this->assertNull($created['activation_token']);
        $this->assertSame('student', $this->users->loginUser($email, 'Secret123!')[0]['role']);
    }

    public function testAnAccountKeepsTheLanguageOfItsRegistration(): void
    {
        $email = $this->email();
        $id = $this->users->createUser($email, password_hash('Secret123!', PASSWORD_DEFAULT), language: 'en')['id'];
        $this->assertSame('en', $this->users->getUserDetails($id)['language']);
    }

    public function testAnAccountKeepsTheDyslexicModeOfItsRegistration(): void
    {
        $password = password_hash('Secret123!', PASSWORD_DEFAULT);
        $id = $this->users->createUser($this->email(), $password, dyslexicMode: true)['id'];
        $this->assertSame(1, (int) $this->users->getUserDetails($id)['dyslexic_mode']);
        $id = $this->users->createUser($this->email(), $password)['id'];
        $this->assertSame(0, (int) $this->users->getUserDetails($id)['dyslexic_mode']);
    }

    public function testAnInvitationCanOnlyBeUsedOnce(): void
    {
        $token = $this->invitation();

        $this->assertNotNull($this->invitations->getInvitationByToken($token));
        $this->assertSame($this->promotionId, $this->invitations->consumeInvitation($token)['promotion_id']);
        $this->assertNull($this->invitations->consumeInvitation($token));
        $this->assertNull($this->invitations->getInvitationByToken($token));
    }

    public function testAnExpiredInvitationIsRefused(): void
    {
        $expired = $this->invitation('2000-01-01 00:00:00');
        $valid = $this->invitation(date('Y-m-d H:i:s', time() + 86400));

        $this->assertNull($this->invitations->getInvitationByToken($expired));
        $this->assertNull($this->invitations->consumeInvitation($expired));
        $this->assertNotNull($this->invitations->consumeInvitation($valid));
        $this->assertNull($this->invitations->consumeInvitation('unknown-token'));
    }
}
