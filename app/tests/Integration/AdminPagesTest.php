<?php

namespace Tests\Integration;

use CampusDrive\Infrastructure\Database\LoginCodeRepository;
use CampusDrive\Infrastructure\Database\MfaRepository;
use CampusDrive\Infrastructure\Database\RateLimitRepository;
use CampusDrive\Infrastructure\Database\SettingsRepository;
use CampusDrive\Infrastructure\Security\Passkeys;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SoftwarePasskey;
use Tests\Support\TestUniversity;

final class AdminPagesTest extends TestCase
{
    private PDO $db;
    private string $baseUrl;
    private array $userIds = [];
    private ?string $promotionId = null;
    private ?string $otherPromotionId = null;
    private string $cookie = '';

    protected function setUp(): void
    {
        $this->baseUrl = getenv('ADMIN_TEST_BASE_URL') ?: '';
        if ($this->baseUrl === '') {
            $this->markTestSkipped('ADMIN_TEST_BASE_URL is not configured for HTTP integration tests.');
        }
        $this->db = new PDO(
            sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', getenv('ADMIN_TEST_DB_HOST'), getenv('ADMIN_TEST_DB_NAME')),
            getenv('ADMIN_TEST_DB_USER'),
            getenv('ADMIN_TEST_DB_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return;
        }
        if ($this->promotionId !== null) {
            $stmt = $this->db->prepare('DELETE FROM promotions WHERE id = ?');
            $stmt->execute([$this->promotionId]);
        }
        if ($this->otherPromotionId !== null) {
            $stmt = $this->db->prepare('DELETE FROM promotions WHERE id = ?');
            $stmt->execute([$this->otherPromotionId]);
        }
        foreach ($this->userIds as $id) {
            $stmt = $this->db->prepare('DELETE FROM users WHERE id = ?');
            $stmt->execute([$id]);
        }
    }

    /** The membership log entries about a promotion, oldest first: [action, actor id, details]. */
    private function membershipLogs(string $promotionId): array
    {
        $stmt = $this->db->prepare("SELECT action, user_id, details FROM logs WHERE action LIKE 'membership\\_%' AND details LIKE ? ORDER BY id");
        $stmt->execute(['%(' . $promotionId . ')%']);
        return array_map(static fn(array $row): array => [$row['action'], $row['user_id'], $row['details']], $stmt->fetchAll());
    }

    /** Gives the account a code of known value. As it is still valid, signing in sends no email. */
    private function giveLoginCode(string $email, string $code = '123456', int $lifetime = 600): void
    {
        $this->db->prepare('INSERT INTO login_codes (user_id, code_hash, expires_at) SELECT id, ?, ? FROM users WHERE email = ?
            ON DUPLICATE KEY UPDATE code_hash = VALUES(code_hash), expires_at = VALUES(expires_at), attempts = 0')
            ->execute([password_hash($code, PASSWORD_BCRYPT, ['cost' => 4]), time() + $lifetime, $email]);
    }

    /** Sends a form of the code page, and returns [headers, body]. */
    private function postLoginCode(array $fields): array
    {
        [, $page] = $this->send('login_code.php');
        $this->assertSame(1, preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match), 'No code page');
        return $this->send('login_code.php', ['csrf_token' => $match[1]] + $fields);
    }

    /**
     * Like a browser, and answers the code asked by a sign-in: a right password returns the end of the sign-in. The
     * accounts that must have an app or a passkey get one, which no sign-in takes into account.
     */
    private function request(string $path, ?array $post = null): array
    {
        $signIn = str_starts_with($path, 'login.php') && ($post['action'] ?? '') === 'login';
        if ($signIn) {
            $this->giveLoginCode($post['email']);
            $this->db->prepare("DELETE k FROM passkeys k JOIN users u ON u.id = k.user_id WHERE u.email = ? AND k.credential = '{}'")->execute([$post['email']]);
        }
        $device = preg_match('/campusdrive_remember=[0-9a-f]{64}/', $this->cookie, $match) ? '; ' . $match[0] : '';
        $response = $this->send($path, $post);
        if (in_array('Location: security.php', $response[0], true)) {
            $insert = $this->db->prepare("INSERT IGNORE INTO passkeys (user_id, credential_hash, credential, name) VALUES (?, ?, '{}', 'Test')");
            foreach ($this->userIds as $id) {
                $insert->execute([$id, hash('sha256', $id)]);
            }
            $response = $this->send($path, $post);
        }
        if (!$signIn || !in_array('Location: login_code.php', $response[0], true)) {
            return $response;
        }
        $this->cookie .= $device; // send() only keeps the last cookie received
        return $this->postLoginCode(['code' => '123456']);
    }

    private function send(string $path, ?array $post = null): array
    {
        $headers = ['Cookie: ' . $this->cookie];
        if ($post !== null) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        $context = stream_context_create(['http' => [
            'method' => $post === null ? 'GET' : 'POST',
            'header' => implode("\r\n", $headers),
            'content' => $post === null ? '' : http_build_query($post),
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 10,
        ]]);
        $body = file_get_contents($this->baseUrl . '/' . $path, false, $context);
        $this->assertNotFalse($body);
        $responseHeaders = http_get_last_response_headers();
        $this->assertNotNull($responseHeaders);
        foreach ($responseHeaders as $header) {
            if (preg_match('/^Set-Cookie:\s*([^;]+)/i', $header, $match)) {
                $this->cookie = $match[1];
            }
        }
        return [$responseHeaders, $body];
    }

    private function createUser(string $role): array
    {
        $id = $this->db->query('SELECT UUID()')->fetchColumn();
        $email = 'http_' . bin2hex(random_bytes(6)) . '@example.com';
        $stmt = $this->db->prepare('INSERT INTO users (id, email, password, role) VALUES (?, ?, ?, ?)');
        $stmt->execute([$id, $email, password_hash('Password123!', PASSWORD_DEFAULT), $role]);
        $this->userIds[] = $id;
        return [$id, $email];
    }

    private function login(string $email): void
    {
        [, $login] = $this->request('login.php');
        $this->assertMatchesRegularExpression('/name="csrf_token" value="([^"]+)"/', $login);
        preg_match('/name="csrf_token" value="([^"]+)"/', $login, $match);
        [$headers] = $this->request('login.php', [
            'csrf_token' => $match[1], 'email' => $email, 'password' => 'Password123!', 'action' => 'login',
        ]);
        $this->assertStringContainsString('302', $headers[0]);
    }

    public function testRegistrationIsRefusedWithAWrongCaptcha(): void
    {
        TestUniversity::forDomain($this->db);
        $email = 'http_' . bin2hex(random_bytes(6)) . '@example.com';
        [, $page] = $this->request('register.php');
        $this->assertSame(1, preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match));
        [, $image] = $this->request('register.php?ShowCaptcha');
        $this->assertStringStartsWith("\xFF\xD8", $image);

        // The code has letters only: this answer is always wrong.
        [$headers, $page] = $this->request('register.php', [
            'csrf_token' => $match[1], 'action' => 'register', 'email' => $email,
            'password' => 'Password123!', 'confirm_password' => 'Password123!', 'captcha' => '000000',
        ]);
        $this->assertStringContainsString('200', $headers[0]);
        $this->assertStringContainsString('Le code de vérification est incorrect.', $page);
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $this->assertSame(0, (int) $stmt->fetchColumn());
    }

    public function testAContactMessageIsRefusedWithAWrongCaptcha(): void
    {
        [, $page] = $this->request('contact.php');
        $this->assertSame(1, preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match));
        [, $image] = $this->request('contact.php?ShowCaptcha');
        $this->assertStringStartsWith("\xFF\xD8", $image);

        // The code has letters only: this answer is always wrong.
        [$headers, $page] = $this->request('contact.php', [
            'csrf_token' => $match[1], 'name' => 'Test', 'email' => 'contact@example.com', 'subject' => 'Test',
            'message' => 'A message to keep', 'privacy_consent' => 'on', 'captcha' => '000000',
        ]);
        $this->assertStringContainsString('200', $headers[0]);
        $this->assertStringContainsString('Le code de vérification est incorrect.', $page);
        $this->assertStringContainsString('A message to keep</textarea>', $page);
    }

    /** Posts a sign-in and returns the headers and the page. */
    private function attemptLogin(string $email, string $password): array
    {
        [, $page] = $this->request('login.php');
        preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match);
        return $this->request('login.php', ['csrf_token' => $match[1], 'action' => 'login', 'email' => $email, 'password' => $password]);
    }

    public function testTooManyWrongPasswordsOnlyAffectTheAccountTargeted(): void
    {
        [$targetId, $target] = $this->createUser('student');
        [, $neighbour] = $this->createUser('student');
        $limits = new RateLimitRepository($this->db);
        for ($i = 1; $i < RateLimitRepository::LOGIN_ACCOUNT_CAPTCHA; $i++) {
            $limits->hit('login_account', $targetId, RateLimitRepository::LOGIN_WINDOW);
        }

        // The last attempt without a captcha; the answer shows the captcha asked from now on.
        [, $page] = $this->attemptLogin(strtoupper($target), 'Wrong123!');
        $this->assertStringContainsString('name="captcha"', $page);
        [$headers, $page] = $this->attemptLogin($target, 'Password123!');
        $this->assertStringContainsString('200', $headers[0]);
        $this->assertStringContainsString('recopiez aussi le code', $page);
        $this->assertSame(RateLimitRepository::LOGIN_ACCOUNT_CAPTCHA, $limits->count('login_account', $targetId));

        // Another student behind the same IP address signs in as usual.
        $this->cookie = '';
        [, $page] = $this->request('login.php');
        $this->assertStringNotContainsString('name="captcha"', $page);
        $this->login($neighbour);

        while ($limits->hit('login_account', $targetId, RateLimitRepository::LOGIN_WINDOW) < RateLimitRepository::LOGIN_ACCOUNT_MAX);
        $this->cookie = '';
        [, $page] = $this->attemptLogin($target, 'Password123!');
        $this->assertStringContainsString('Trop d’essais sur ce compte', $page);

        // The owner gets back in at once by resetting the password.
        $token = bin2hex(random_bytes(32));
        $this->db->prepare('INSERT INTO password_reset_tokens (token_hash, user_id, expires_at) VALUES (?, ?, ?)')
            ->execute([hash('sha256', $token), $targetId, time() + 60]);
        [, $page] = $this->request('reset_password.php?token=' . $token);
        preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match);
        $this->request('reset_password.php', ['csrf_token' => $match[1], 'token' => $token, 'password' => 'Password123!', 'confirm_password' => 'Password123!']);
        $this->login($target);
    }

    public function testPasswordResetEmailsAreLimitedPerAccount(): void
    {
        [$userId, $email] = $this->createUser('student');
        $unknown = 'nobody_' . bin2hex(random_bytes(6)) . '@example.com';
        $jobs = $this->db->prepare("SELECT COUNT(*) FROM jobs WHERE type = 'password_reset' AND LOWER(JSON_VALUE(payload, '$.email')) = ?");
        $ask = function (string $address): void {
            [, $page] = $this->request('forgot_password.php');
            preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match);
            [$headers] = $this->request('forgot_password.php', ['csrf_token' => $match[1], 'email' => $address]);
            $this->assertContains('Location: forgot_password.php?sent=1', $headers);
        };
        // The page does the same for an address without an account: only the worker looks for it.
        foreach ([$email, $unknown] as $address) {
            $ask($address);
            $jobs->execute([$address]);
            $this->assertSame(1, (int) $jobs->fetchColumn());
        }
        $links = $this->db->prepare('SELECT COUNT(*) FROM password_reset_tokens WHERE user_id = ?');
        $links->execute([$userId]);
        $this->assertSame(0, (int) $links->fetchColumn());

        // Past the limit: same answer, but nothing more to send, however the address is written.
        $limits = new RateLimitRepository($this->db);
        foreach ([$email, $unknown] as $address) {
            for ($i = 1; $i < RateLimitRepository::EMAIL_ADDRESS_MAX; $i++) {
                $limits->hit('reset_address', $address, RateLimitRepository::EMAIL_WINDOW);
            }
            $ask(strtoupper($address));
            $jobs->execute([$address]);
            $this->assertSame(1, (int) $jobs->fetchColumn());
        }
        $this->db->exec("DELETE FROM jobs WHERE type = 'password_reset'");
    }

    public function testAuthorizationCsrfAndManagementActions(): void
    {
        [$adminId, $adminEmail] = $this->createUser('admin');
        [$studentId, $studentEmail] = $this->createUser('student');
        [$otherId, $otherEmail] = $this->createUser('student');
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $stmt = $this->db->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, 'HTTP test', 'active', ?)");
        $stmt->execute([$this->promotionId, TestUniversity::forDomain($this->db)]);
        $member = $this->db->prepare("INSERT INTO promotion_members (promotion_id, user_id, role) VALUES (?, ?, 'member')");
        $member->execute([$this->promotionId, $studentId]);
        $this->otherPromotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $stmt = $this->db->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, 'HTTP test extended', 'active', ?)");
        $stmt->execute([$this->otherPromotionId, TestUniversity::forDomain($this->db)]);
        $member->execute([$this->otherPromotionId, $otherId]);

        foreach (['admin_users.php', 'admin_promotions.php'] as $page) {
            [$headers] = $this->request($page);
            $this->assertContains('Location: login.php', $headers);
        }
        $this->login($studentEmail);
        foreach (['admin_users.php', 'admin_promotions.php'] as $page) {
            [$headers] = $this->request($page, ['action' => 'delete', 'user_id' => $adminId, 'promotion_id' => $this->promotionId]);
            $this->assertContains('Location: login.php', $headers);
        }
        $this->cookie = '';
        $this->login($adminEmail);
        foreach (['admin_users.php', 'admin_promotion.php?id=' . $this->promotionId] as $page) {
            [$headers] = $this->request($page, ['action' => 'delete', 'user_id' => $studentId, 'promotion_id' => $this->promotionId]);
            $this->assertStringContainsString('400', $headers[0]);
        }
        [, $page] = $this->request('admin_users.php');
        $this->assertStringContainsString($studentEmail, $page);
        $this->assertStringContainsString('<table', $page);
        $this->assertStringContainsString('name="q"', $page);
        $this->assertStringContainsString('bootstrap.bundle.min.js', $page);
        foreach (['email', 'promotion', 'mail', 'reset', 'delete'] as $action) {
            $this->assertStringContainsString('data-bs-target="#' . $action . '-modal-' . $studentId . '"', $page);
            $this->assertStringContainsString('id="' . $action . '-modal-' . $studentId . '"', $page);
        }
        $this->assertStringNotContainsString('id="delete-modal-' . $adminId . '"', $page);
        $this->assertStringContainsString('href="mailto:' . rawurlencode($studentEmail) . '"', $page);
        [, $filtered] = $this->request('admin_users.php?q=' . urlencode(strtoupper($studentEmail)));
        $this->assertStringContainsString($studentEmail, $filtered);
        $this->assertStringNotContainsString($adminEmail, $filtered);
        $this->assertStringContainsString('action="admin_users.php?q=' . urlencode(strtoupper($studentEmail)) . '"', $filtered);
        [, $filtered] = $this->request('admin_users.php?q=' . urlencode('http TEST'));
        $this->assertStringContainsString($studentEmail, $filtered);
        $this->assertStringNotContainsString($adminEmail, $filtered);
        [, $filtered] = $this->request('admin_users.php?q=' . urlencode('ÉTUDIANT'));
        $this->assertStringContainsString($studentEmail, $filtered);
        $this->assertStringNotContainsString($adminEmail, $filtered);
        [, $filtered] = $this->request('admin_users.php?q=' . urlencode('<no such user>'));
        $this->assertStringContainsString('Aucun résultat', $filtered);
        $this->assertStringContainsString('&lt;no such user&gt;', $filtered);
        $this->assertStringNotContainsString($studentEmail, $filtered);
        [, $promotionPage] = $this->request('admin_promotions.php?q=HTTP+test');
        $this->assertStringContainsString('<table', $promotionPage);
        $this->assertStringContainsString('name="q"', $promotionPage);
        $this->assertStringContainsString('href="admin_users.php?promotion=' . $this->promotionId . '"', $promotionPage);
        $this->assertStringContainsString('href="admin_promotion.php?id=' . $this->promotionId . '"', $promotionPage);
        $this->assertStringContainsString('Test university example.com', $promotionPage);
        $this->assertStringNotContainsString('modal', $promotionPage);
        // Active promotions without an ambassador are flagged; the filters narrow the list.
        $this->assertSame(2, substr_count($promotionPage, 'data-warning="no-ambassador"'));
        [, $filteredPromotions] = $this->request('admin_promotions.php?q=HTTP+test&status=pending');
        $this->assertStringNotContainsString('href="admin_promotion.php?id=' . $this->promotionId . '"', $filteredPromotions);
        [, $filteredPromotions] = $this->request('admin_promotions.php?q=HTTP+test&university=' . TestUniversity::forDomain($this->db));
        $this->assertSame(2, substr_count($filteredPromotions, 'href="admin_promotion.php?id='));
        [, $filteredPromotions] = $this->request('admin_promotions.php?q=Test+university+example.com&university=00000000-0000-0000-0000-000000000000');
        $this->assertStringContainsString('Aucun résultat', $filteredPromotions);
        [, $members] = $this->request('admin_users.php?promotion=' . $this->promotionId);
        $this->assertStringContainsString($studentEmail, $members);
        $this->assertStringNotContainsString($otherEmail, $members);
        $this->assertStringContainsString('name="promotion" value="' . $this->promotionId . '"', $members);
        [, $members] = $this->request('admin_users.php?promotion=' . $this->promotionId . '&q=' . urlencode(strtoupper($studentEmail)));
        $this->assertStringContainsString($studentEmail, $members);
        $this->assertStringNotContainsString($otherEmail, $members);
        [, $members] = $this->request('admin_users.php?promotion=not-found');
        $this->assertStringContainsString('Utilisateur ou promotion introuvable.', $members);
        $this->assertStringNotContainsString($studentEmail, $members);
        preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match);
        $this->assertNotEmpty($match[1] ?? null);
        $csrf = $match[1];
        [$headers] = $this->request('admin_users.php?q=HTTP+test', ['csrf_token' => $csrf, 'action' => 'email', 'user_id' => $studentId, 'email' => 'changed_' . $studentEmail]);
        $this->assertContains('Location: admin_users.php?success=admin_updated&q=HTTP+test', $headers);
        // Promotions window: add the student to a second promotion, then remove them from it.
        [$headers] = $this->request('admin_users.php?promotion=' . $this->promotionId . '&q=HTTP+test', ['csrf_token' => $csrf, 'action' => 'add_membership', 'user_id' => $studentId, 'promotion_id' => $this->otherPromotionId, 'role' => 'member']);
        $this->assertContains('Location: admin_users.php?success=admin_member_added&q=HTTP+test&promotion=' . $this->promotionId, $headers);
        [, $usersPage] = $this->request('admin_users.php?q=HTTP+test');
        $this->assertStringContainsString('href="admin_promotion.php?id=' . $this->otherPromotionId . '"', $usersPage);
        [, $body] = $this->request('admin_users.php', ['csrf_token' => $csrf, 'action' => 'add_membership', 'user_id' => $studentId, 'promotion_id' => $this->otherPromotionId, 'role' => 'member']);
        $this->assertStringContainsString('déjà membre de la promotion', $body);
        [$headers] = $this->request('admin_users.php', ['csrf_token' => $csrf, 'action' => 'remove_membership', 'user_id' => $studentId, 'promotion_id' => $this->otherPromotionId]);
        $this->assertContains('Location: admin_users.php?success=admin_member_removed', $headers);
        // University filter: the accounts of example.com only.
        [, $usersPage] = $this->request('admin_users.php?university=' . TestUniversity::forDomain($this->db) . '&q=' . urlencode($studentEmail));
        $this->assertStringContainsString($studentEmail, $usersPage);
        [, $usersPage] = $this->request('admin_users.php?university=00000000-0000-0000-0000-000000000000&q=' . urlencode($studentEmail));
        $this->assertStringContainsString('Aucun résultat', $usersPage);
        [, $body] = $this->request('admin_users.php', ['csrf_token' => $csrf, 'action' => 'delete', 'user_id' => $adminId]);
        $this->assertStringContainsString('Vous ne pouvez pas supprimer votre propre compte ici.', $body);

        // The other student becomes the ambassador of their promotion, which then keeps them.
        [$headers] = $this->request('admin_promotion.php?id=' . $this->otherPromotionId, ['csrf_token' => $csrf, 'action' => 'set_role', 'promotion_id' => $this->otherPromotionId, 'user_id' => $otherId, 'role' => 'ambassador']);
        $this->assertContains('Location: admin_promotion.php?id=' . $this->otherPromotionId . '&success=admin_role_changed', $headers);
        $role = $this->db->prepare('SELECT role FROM promotion_members WHERE promotion_id = ? AND user_id = ?');
        $role->execute([$this->otherPromotionId, $otherId]);
        $this->assertSame('ambassador', $role->fetchColumn());
        [, $promotionPage] = $this->request('admin_promotions.php?q=extended');
        $this->assertStringContainsString($otherEmail, $promotionPage);
        [, $usersPage] = $this->request('admin_users.php?q=' . urlencode($otherEmail));
        $this->assertStringContainsString('HTTP test extended (Ambassadeur)', $usersPage);
        [, $body] = $this->request('admin_users.php', ['csrf_token' => $csrf, 'action' => 'delete', 'user_id' => $otherId]);
        $this->assertStringContainsString('dernier ambassadeur d’une promotion active', $body);
        [, $body] = $this->request('admin_users.php', ['csrf_token' => $csrf, 'action' => 'remove_membership', 'user_id' => $otherId, 'promotion_id' => $this->otherPromotionId]);
        $this->assertStringContainsString('dernier ambassadeur d’une promotion active', $body);
        // The deletion window says so, and its button is disabled.
        $this->assertMatchesRegularExpression('/id="delete-modal-' . $otherId . '".*?data-warning="last-ambassador".*?<button type="submit" class="btn btn-danger" disabled/s', $usersPage);
        $role->execute([$this->otherPromotionId, $otherId]);
        $this->assertSame('ambassador', $role->fetchColumn());
        [, $body] = $this->request('admin_users.php', ['csrf_token' => $csrf, 'action' => 'reset', 'user_id' => $studentId]);
        $this->assertStringContainsString('Impossible d’envoyer le message.', $body);
        // The list no longer changes anything: renaming and deleting are on the promotion's page.
        $this->request('admin_promotions.php', ['csrf_token' => $csrf, 'action' => 'delete', 'promotion_id' => $this->promotionId]);
        $stmt = $this->db->prepare('SELECT name FROM promotions WHERE id = ?');
        $stmt->execute([$this->promotionId]);
        $this->assertSame('HTTP test', $stmt->fetchColumn());
    }

    public function testGlobalAnnouncementSettingsAndStudentDisplay(): void
    {
        [, $adminEmail] = $this->createUser('admin');
        [$studentId, $studentEmail] = $this->createUser('student');
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $stmt = $this->db->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, 'Announcement test', 'active', ?)");
        $stmt->execute([$this->promotionId, TestUniversity::forDomain($this->db)]);
        $this->db->prepare("INSERT INTO promotion_members (promotion_id, user_id, role) VALUES (?, ?, 'member')")
            ->execute([$this->promotionId, $studentId]);
        $savedSettings = $this->db->query("SELECT setting_key, value FROM settings WHERE setting_key IN ('announcement_text', 'announcement_enabled')")->fetchAll(PDO::FETCH_KEY_PAIR);

        try {
            [$headers] = $this->request('admin_settings.php');
            $this->assertContains('Location: login.php', $headers);
            $this->login($studentEmail);
            [$headers] = $this->request('admin_settings.php', ['announcement_text' => 'unauthorized', 'announcement_enabled' => '1']);
            $this->assertContains('Location: login.php', $headers);
            $this->cookie = '';
            $this->login($adminEmail);
            [$headers] = $this->request('admin_settings.php', ['announcement_text' => 'invalid', 'announcement_enabled' => '1']);
            $this->assertStringContainsString('400', $headers[0]);
            [, $settingsPage] = $this->request('admin_settings.php');
            preg_match('/name="csrf_token" value="([^"]+)"/', $settingsPage, $match);
            $this->assertNotEmpty($match[1] ?? null);
            $csrf = $match[1];
            $announcement = '<script>alert("test")</script> & hello';
            [$headers] = $this->request('admin_settings.php', ['csrf_token' => $csrf, 'announcement_text' => $announcement, 'announcement_enabled' => '1']);
            $this->assertContains('Location: admin_settings.php?success=1', $headers);
            [, $settingsPage] = $this->request('admin_settings.php');
            $this->assertStringContainsString('&lt;script&gt;alert(&quot;test&quot;)&lt;/script&gt; &amp; hello', $settingsPage);
            $this->assertMatchesRegularExpression('/id="announcement-enabled"[^>]*checked/', $settingsPage);
            $this->cookie = '';
            $this->login($studentEmail);
            [, $studentPage] = $this->request('student.php?promotion=' . $this->promotionId);
            $this->assertStringContainsString('&lt;script&gt;alert(&quot;test&quot;)&lt;/script&gt; &amp; hello', $studentPage);
            $this->assertStringNotContainsString('<script>alert("test")</script>', $studentPage);
            $this->cookie = '';
            $this->login($adminEmail);
            [, $settingsPage] = $this->request('admin_settings.php');
            preg_match('/name="csrf_token" value="([^"]+)"/', $settingsPage, $match);
            [$headers] = $this->request('admin_settings.php', ['csrf_token' => $match[1], 'announcement_text' => $announcement, 'announcement_enabled' => '0']);
            $this->assertContains('Location: admin_settings.php?success=1', $headers);
            $this->cookie = '';
            $this->login($studentEmail);
            [, $studentPage] = $this->request('student.php?promotion=' . $this->promotionId);
            $this->assertStringNotContainsString('id="announcement"', $studentPage);
        } finally {
            $this->db->exec("DELETE FROM settings WHERE setting_key IN ('announcement_text', 'announcement_enabled')");
            $stmt = $this->db->prepare('INSERT INTO settings (setting_key, value) VALUES (?, ?)');
            foreach ($savedSettings as $key => $value) {
                $stmt->execute([$key, $value]);
            }
        }
    }

    public function testUniversityManagement(): void
    {
        [, $adminEmail] = $this->createUser('admin');
        [, $studentEmail] = $this->createUser('student');
        $suffix = bin2hex(random_bytes(4));
        $name = "<b>HTTP university {$suffix}</b>";
        $domain = "etu.http-{$suffix}.fr";
        $select = $this->db->prepare('SELECT id, name, domains FROM universities WHERE name LIKE ?');
        $find = function () use ($select, $suffix): array|false {
            $select->execute(["%HTTP university {$suffix}%"]);
            return $select->fetch();
        };

        try {
            [$headers] = $this->request('admin_universities.php');
            $this->assertContains('Location: login.php', $headers);
            $this->login($studentEmail);
            [$headers] = $this->request('admin_universities.php', ['action' => 'create', 'name' => $name, 'domains' => $domain]);
            $this->assertContains('Location: login.php', $headers);
            $this->assertFalse($find());

            $this->cookie = '';
            $this->login($adminEmail);
            [$headers] = $this->request('admin_universities.php', ['action' => 'create', 'name' => $name, 'domains' => $domain]);
            $this->assertStringContainsString('400', $headers[0]);
            $this->assertFalse($find());

            [, $page] = $this->request('admin_universities.php');
            preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match);
            $this->assertNotEmpty($match[1] ?? null);
            $csrf = $match[1];

            [, $body] = $this->request('admin_universities.php', ['csrf_token' => $csrf, 'action' => 'create', 'name' => $name, 'domains' => 'not a domain']);
            $this->assertStringContainsString('n’est pas un nom de domaine valide', $body);
            $this->assertFalse($find());

            [$headers] = $this->request('admin_universities.php', ['csrf_token' => $csrf, 'action' => 'create', 'name' => $name, 'domains' => strtoupper($domain)]);
            $this->assertContains('Location: admin_universities.php?success=admin_university_created', $headers);
            $university = $find();
            $this->assertSame($domain, $university['domains']);
            $id = $university['id'];

            [, $page] = $this->request('admin_universities.php');
            $this->assertStringContainsString(htmlspecialchars($name, ENT_QUOTES, 'UTF-8'), $page);
            $this->assertStringNotContainsString($name, $page);
            $this->assertStringContainsString('id="edit-modal-' . $id . '"', $page);
            $this->assertStringContainsString('id="delete-modal-' . $id . '"', $page);

            [$headers] = $this->request('admin_universities.php', [
                'csrf_token' => $csrf, 'action' => 'update', 'university_id' => $id,
                'name' => "HTTP university {$suffix}", 'domains' => "{$domain}\nstaff.http-{$suffix}.fr",
            ]);
            $this->assertContains('Location: admin_universities.php?success=admin_updated', $headers);
            $this->assertSame("{$domain},staff.http-{$suffix}.fr", $find()['domains']);

            $promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
            $this->db->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, 'University page test', 'active', ?)")
                ->execute([$promotionId, $id]);
            $this->promotionId = $promotionId;
            [, $page] = $this->request('admin_universities.php');
            $this->assertStringNotContainsString('id="delete-modal-' . $id . '"', $page);
            [, $body] = $this->request('admin_universities.php', ['csrf_token' => $csrf, 'action' => 'delete', 'university_id' => $id]);
            $this->assertStringContainsString('elle ne peut pas être supprimée', $body);
            $this->assertNotFalse($find());

            $this->db->prepare('DELETE FROM promotions WHERE id = ?')->execute([$promotionId]);
            $this->promotionId = null;
            [$headers] = $this->request('admin_universities.php', ['csrf_token' => $csrf, 'action' => 'delete', 'university_id' => $id]);
            $this->assertContains('Location: admin_universities.php?success=admin_university_deleted', $headers);
            $this->assertFalse($find());
        } finally {
            if ($this->promotionId !== null) {
                $this->db->prepare('DELETE FROM promotions WHERE id = ?')->execute([$this->promotionId]);
                $this->promotionId = null;
            }
            $this->db->prepare('DELETE FROM universities WHERE name LIKE ?')->execute(["%HTTP university {$suffix}%"]);
        }
    }

    public function testLoginSendsEachUserToTheirHomePage(): void
    {
        [, $adminEmail] = $this->createUser('admin');
        [$memberId, $memberEmail] = $this->createUser('student');
        [$pendingId, $pendingEmail] = $this->createUser('student');
        [, $loneEmail] = $this->createUser('student');
        $university = TestUniversity::forDomain($this->db);
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $this->db->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, 'Home active', 'active', ?)")
            ->execute([$this->promotionId, $university]);
        $this->otherPromotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $this->db->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, 'Home pending', 'pending', ?)")
            ->execute([$this->otherPromotionId, $university]);
        $member = $this->db->prepare('INSERT INTO promotion_members (promotion_id, user_id, role) VALUES (?, ?, ?)');
        $member->execute([$this->promotionId, $memberId, 'member']);
        $member->execute([$this->otherPromotionId, $pendingId, 'ambassador']);
        $this->db->prepare('UPDATE users SET last_login_at = NOW() - INTERVAL 200 DAY WHERE id = ?')->execute([$memberId]);
        $this->db->prepare("UPDATE users SET last_login_at = NULL WHERE email = ?")->execute([$loneEmail]);

        foreach ([
            $adminEmail => 'Location: admin.php',
            $memberEmail => 'Location: student.php?promotion=' . urlencode($this->promotionId),
            $pendingEmail => 'Location: discover.php',
            $loneEmail => 'Location: discover.php',
        ] as $email => $location) {
            $this->cookie = '';
            [, $login] = $this->request('login.php');
            preg_match('/name="csrf_token" value="([^"]+)"/', $login, $match);
            [$headers] = $this->request('login.php', [
                'csrf_token' => $match[1], 'email' => $email, 'password' => 'Password123!', 'action' => 'login',
            ]);
            $this->assertContains($location, $headers, $email);
        }
        // Each successful sign-in is recorded: the inactivity counts from it.
        $lastLogin = $this->db->prepare('SELECT last_login_at >= NOW() - INTERVAL 1 MINUTE FROM users WHERE email = ?');
        foreach ([$memberEmail, $loneEmail] as $email) {
            $lastLogin->execute([$email]);
            $this->assertSame(1, (int) $lastLogin->fetchColumn(), $email);
        }
    }

    public function testHubListsPromotionsAndTakesOnePromotionRequest(): void
    {
        [$userId, $email] = $this->createUser('student');
        $name = '<i>Hub request ' . bin2hex(random_bytes(4)) . '</i>';
        try {
            [$headers] = $this->request('discover.php');
            $this->assertContains('Location: login.php', $headers);

            $this->login($email);
            [, $page] = $this->request('discover.php');
            $this->assertStringContainsString('id="my-promotions"', $page);
            $this->assertStringContainsString('name="promo_name"', $page);
            preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match);
            $csrf = $match[1];

            [$headers] = $this->request('discover.php', ['action' => 'request_promotion', 'promo_name' => $name]);
            $this->assertStringContainsString('400', $headers[0]);

            [$headers] = $this->request('discover.php', ['csrf_token' => $csrf, 'action' => 'request_promotion', 'promo_name' => '   ']);
            $this->assertStringContainsString('200', $headers[0]);
            $count = $this->db->prepare('SELECT COUNT(*) FROM promotions WHERE created_by = ?');
            $count->execute([$userId]);
            $this->assertSame(0, (int) $count->fetchColumn());

            [$headers] = $this->request('discover.php', ['csrf_token' => $csrf, 'action' => 'request_promotion', 'promo_name' => $name]);
            $this->assertContains('Location: discover.php?success=promo_created', $headers);
            $stmt = $this->db->prepare(
                "SELECT p.status, m.role FROM promotions p JOIN promotion_members m ON m.promotion_id = p.id AND m.user_id = p.created_by WHERE p.created_by = ?"
            );
            $stmt->execute([$userId]);
            $this->assertSame(['status' => 'pending', 'role' => 'ambassador'], $stmt->fetch());

            [, $page] = $this->request('discover.php');
            $this->assertStringContainsString('attend la validation', $page);
            $this->assertStringNotContainsString('name="promo_name"', $page);
            $this->assertStringContainsString('&lt;i&gt;Hub request', $page);
            $this->assertStringNotContainsString($name, $page);

            [, $body] = $this->request('discover.php', ['csrf_token' => $csrf, 'action' => 'request_promotion', 'promo_name' => 'Second request']);
            $this->assertStringContainsString('déjà une demande de promotion en attente', $body);
            $count->execute([$userId]);
            $this->assertSame(1, (int) $count->fetchColumn());

            [, $page] = $this->request('discover.php?error=<script>');
            $this->assertStringNotContainsString('<script>', $page);
            [, $page] = $this->request('discover.php?error=promotion_inactive');
            $this->assertStringContainsString('pas encore validé', $page);
        } finally {
            $this->db->prepare('DELETE FROM promotions WHERE created_by = ?')->execute([$userId]);
        }
    }

    public function testSettingsShowTheRoleInEachPromotionAndNoLongerCreatePromotions(): void
    {
        [$userId, $email] = $this->createUser('student');
        $university = TestUniversity::forDomain($this->db);
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $this->db->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, 'Settings member', 'active', ?)")
            ->execute([$this->promotionId, $university]);
        $this->otherPromotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $this->db->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, 'Settings ambassador', 'pending', ?)")
            ->execute([$this->otherPromotionId, $university]);
        $member = $this->db->prepare('INSERT INTO promotion_members (promotion_id, user_id, role) VALUES (?, ?, ?)');
        $member->execute([$this->promotionId, $userId, 'member']);
        $member->execute([$this->otherPromotionId, $userId, 'ambassador']);

        $this->login($email);
        [, $page] = $this->request('settings.php');
        $this->assertMatchesRegularExpression('/Settings member\s*<span class="badge bg-secondary ms-2">Membre</', $page);
        $this->assertMatchesRegularExpression('/Settings ambassador\s*<span class="badge bg-secondary ms-2">Ambassadeur</', $page);
        $this->assertStringContainsString('href="student.php?promotion=' . $this->promotionId . '"', $page);
        $this->assertStringNotContainsString('href="student.php?promotion=' . $this->otherPromotionId . '"', $page);
        $this->assertStringNotContainsString('name="promo_name"', $page);
        $this->assertStringNotContainsString('Rôle actuel', $page);

        preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match);
        $this->request('settings.php', ['csrf_token' => $match[1], 'action' => 'request_promo', 'promo_name' => 'Old form']);
        $count = $this->db->prepare('SELECT COUNT(*) FROM promotions WHERE created_by = ?');
        $count->execute([$userId]);
        $this->assertSame(0, (int) $count->fetchColumn());
    }

    public function testViewChecksTheFilesOwnPromotion(): void
    {
        [$memberId, $memberEmail] = $this->createUser('student');
        $university = TestUniversity::forDomain($this->db);
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $this->otherPromotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $promotion = $this->db->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, 'View page', 'active', ?)");
        $promotion->execute([$this->promotionId, $university]);
        $promotion->execute([$this->otherPromotionId, $university]);
        $this->db->prepare("INSERT INTO promotion_members (promotion_id, user_id, role) VALUES (?, ?, 'member')")
            ->execute([$this->promotionId, $memberId]);
        $file = $this->db->prepare(
            "INSERT INTO files (id, user_id, promotion_id, original_name, file_path, file_type, status, storage_backend)
             VALUES (?, NULL, ?, 'notes.pdf', ?, 'application/pdf', ?, 's3')"
        );
        $otherFile = $this->db->query('SELECT UUID()')->fetchColumn();
        $file->execute([$otherFile, $this->otherPromotionId, 'file_' . bin2hex(random_bytes(16)) . '.pdf', 'approved']);
        $pendingFile = $this->db->query('SELECT UUID()')->fetchColumn();
        $file->execute([$pendingFile, $this->promotionId, 'file_' . bin2hex(random_bytes(16)) . '.pdf', 'pending']);

        $this->login($memberEmail);
        [, $body] = $this->request('view.php?id=' . $otherFile);
        $this->assertSame('Fichier introuvable.', trim($body));
        [, $body] = $this->request('view.php?id=' . $pendingFile);
        $this->assertStringContainsString('attente', $body);
    }

    public function testStudentAreaActsOnThePromotionOfTheRequest(): void
    {
        [$userId, $email] = $this->createUser('student');
        $university = TestUniversity::forDomain($this->db);
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $this->otherPromotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $foreignId = $this->db->query('SELECT UUID()')->fetchColumn();
        $pendingId = $this->db->query('SELECT UUID()')->fetchColumn();
        $promotion = $this->db->prepare('INSERT INTO promotions (id, name, status, university_id) VALUES (?, ?, ?, ?)');
        $promotion->execute([$this->promotionId, 'Student A', 'active', $university]);
        $promotion->execute([$this->otherPromotionId, 'Student B', 'active', $university]);
        $promotion->execute([$foreignId, 'Student foreign', 'active', $university]);
        $promotion->execute([$pendingId, 'Student pending', 'pending', $university]);
        $member = $this->db->prepare('INSERT INTO promotion_members (promotion_id, user_id, role) VALUES (?, ?, ?)');
        $member->execute([$this->promotionId, $userId, 'member']);
        $member->execute([$this->otherPromotionId, $userId, 'ambassador']);
        $member->execute([$pendingId, $userId, 'ambassador']);
        $folder = $this->db->prepare("INSERT INTO folders (id, promotion_id, name) VALUES (UUID(), ?, ?)");
        $folder->execute([$this->promotionId, 'Folder of A']);
        $folder->execute([$foreignId, 'Folder of foreign']);

        try {
            $this->login($email);
            [$headers] = $this->request('student.php');
            $this->assertContains('Location: student.php?promotion=' . urlencode($this->promotionId), $headers);

            [, $page] = $this->request('student.php?promotion=' . $this->promotionId);
            $this->assertStringContainsString('Student A', $page);
            $this->assertStringContainsString('name="promotion_id" value="' . $this->promotionId . '"', $page);
            $this->assertStringContainsString('id="promotion-switcher"', $page);
            $this->assertStringContainsString('href="student.php?promotion=' . $this->otherPromotionId . '"', $page);
            $this->assertStringNotContainsString('href="student.php?promotion=' . $pendingId . '"', $page);
            $this->assertStringNotContainsString('href="ambassador.php', $page);

            [, $page] = $this->request('student.php?promotion=' . $this->otherPromotionId);
            $this->assertStringContainsString('href="ambassador.php?promotion=' . $this->otherPromotionId . '"', $page);

            [, $json] = $this->request('student.php?promotion=' . $this->promotionId . '&folderId=null');
            $this->assertStringContainsString('Folder of A', $json);
            [$headers, $json] = $this->request('student.php?promotion=' . $foreignId . '&folderId=null');
            $this->assertContains('Location: discover.php?error=promotion_missing', $headers);
            $this->assertStringNotContainsString('Folder of foreign', $json);
            [$headers, $json] = $this->request('student.php?promotion=' . $foreignId . '&search=Folder');
            $this->assertContains('Location: discover.php?error=promotion_missing', $headers);
            $this->assertStringNotContainsString('Folder of foreign', $json);

            [$headers] = $this->request('student.php?promotion=' . $pendingId);
            $this->assertContains('Location: discover.php?error=promotion_inactive', $headers);

            [$headers] = $this->request('student.php?promotion=00000000-0000-0000-0000-000000000000');
            $this->assertContains('Location: discover.php?error=promotion_missing', $headers);
            [, $hub] = $this->request('discover.php?error=promotion_missing');
            $this->assertStringContainsString('n’existe pas ou vous n’en êtes pas membre', $hub);
            $this->assertStringContainsString('href="student.php?promotion=' . $this->promotionId . '"', $hub);

            preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match);
            [$headers] = $this->request('student.php', ['csrf_token' => $match[1], 'promotion_id' => $foreignId]);
            $this->assertContains('Location: discover.php?error=promotion_missing', $headers);
        } finally {
            $this->db->prepare('DELETE FROM promotions WHERE id IN (?, ?)')->execute([$foreignId, $pendingId]);
        }
    }

    public function testAmbassadorAreaActsOnThePromotionOfTheRequest(): void
    {
        [$userId, $email] = $this->createUser('student');
        $university = TestUniversity::forDomain($this->db);
        $suffix = bin2hex(random_bytes(4));
        $otherUniversity = $this->db->query('SELECT UUID()')->fetchColumn();
        $this->db->prepare('INSERT INTO universities (id, name, domains) VALUES (?, ?, ?)')
            ->execute([$otherUniversity, "Ambassador other {$suffix}", "etu.other-{$suffix}.fr"]);
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $this->otherPromotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $promotion = $this->db->prepare('INSERT INTO promotions (id, name, status, university_id) VALUES (?, ?, ?, ?)');
        $promotion->execute([$this->promotionId, 'Ambassador A', 'active', $university]);
        $promotion->execute([$this->otherPromotionId, 'Member B', 'active', $university]);
        $member = $this->db->prepare('INSERT INTO promotion_members (promotion_id, user_id, role) VALUES (?, ?, ?)');
        $member->execute([$this->promotionId, $userId, 'ambassador']);
        $member->execute([$this->otherPromotionId, $userId, 'member']);
        $folders = $this->db->prepare('SELECT name FROM folders WHERE promotion_id = ?');

        try {
            $this->login($email);
            [$headers] = $this->request('ambassador.php');
            $this->assertContains('Location: student.php?promotion=' . urlencode($this->promotionId), $headers);

            [, $page] = $this->request('ambassador.php?promotion=' . $this->promotionId);
            $this->assertStringContainsString('Ambassador A', $page);
            // Every form of the page carries the promotion (the per-file and per-invitation forms are absent: none yet).
            $this->assertSame(6, substr_count($page, 'name="promotion_id" value="' . $this->promotionId . '"'));
            $this->assertSame(7, preg_match_all('/<form\\b[^>]*method="post"/i', $page), 'the 6 forms and the logout form');
            preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match);
            $csrf = $match[1];

            // Member, not ambassador, of B: sent to B's student area, nothing created.
            [$headers] = $this->request('ambassador.php?promotion=' . $this->otherPromotionId);
            $this->assertContains('Location: student.php?promotion=' . urlencode($this->otherPromotionId), $headers);
            [$headers] = $this->request('ambassador.php?promotion=' . $this->promotionId, [
                'csrf_token' => $csrf, 'promotion_id' => $this->otherPromotionId, 'action' => 'create_folder', 'folder_name' => 'Intruder',
            ]);
            $this->assertContains('Location: student.php?promotion=' . urlencode($this->otherPromotionId), $headers);
            $folders->execute([$this->otherPromotionId]);
            $this->assertSame([], $folders->fetchAll(PDO::FETCH_COLUMN));

            [$headers] = $this->request('ambassador.php', [
                'csrf_token' => $csrf, 'promotion_id' => $this->promotionId, 'action' => 'create_folder', 'folder_name' => 'Course notes',
            ]);
            $this->assertContains('Location: ambassador.php?promotion=' . urlencode($this->promotionId) . '&success=folder_created', $headers);
            $folders->execute([$this->promotionId]);
            $this->assertSame(['Course notes'], $folders->fetchAll(PDO::FETCH_COLUMN));

            // Invitations: only students of the promotion's university.
            [$headers] = $this->request('ambassador.php', [
                'csrf_token' => $csrf, 'promotion_id' => $this->promotionId, 'invite_email' => "jane@etu.other-{$suffix}.fr",
            ]);
            $this->assertContains('Location: ambassador.php?promotion=' . urlencode($this->promotionId) . '&error=invite_other_university', $headers);
            [$headers] = $this->request('ambassador.php', [
                'csrf_token' => $csrf, 'promotion_id' => $this->promotionId, 'invite_email' => "jane@unknown-{$suffix}.fr",
            ]);
            $this->assertContains('Location: ambassador.php?promotion=' . urlencode($this->promotionId) . '&error=invalid_email_domain', $headers);
            $count = $this->db->prepare('SELECT COUNT(*) FROM invitations WHERE promotion_id = ?');
            $count->execute([$this->promotionId]);
            $this->assertSame(0, (int) $count->fetchColumn());
            [, $page] = $this->request('ambassador.php?promotion=' . $this->promotionId . '&error=invite_other_university');
            $this->assertStringContainsString('Seuls les étudiants de l’université de la promotion', $page);
        } finally {
            $this->db->prepare('DELETE FROM universities WHERE id = ?')->execute([$otherUniversity]);
        }
    }

    public function testInvitationPageLetsOnlyTheInvitedAccountJoinWithAButton(): void
    {
        [$invitedId, $invitedEmail] = $this->createUser('student');
        [, $otherEmail] = $this->createUser('student');
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $this->db->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, 'Invited promotion', 'active', ?)")
            ->execute([$this->promotionId, TestUniversity::forDomain($this->db)]);
        $token = bin2hex(random_bytes(32));
        $secondToken = bin2hex(random_bytes(32));
        $invite = $this->db->prepare("INSERT INTO invitations (email, promotion_id, token, expires_at) VALUES (?, ?, ?, NOW() + INTERVAL 1 DAY)");
        $invite->execute([strtoupper($invitedEmail), $this->promotionId, hash('sha256', $token)]);
        $invite->execute([$invitedEmail, $this->promotionId, hash('sha256', $secondToken)]);
        $isMember = $this->db->prepare('SELECT COUNT(*) FROM promotion_members WHERE promotion_id = ? AND user_id = ?');
        $used = $this->db->prepare('SELECT is_used FROM invitations WHERE token = ?');
        $page = 'invitation.php?token=' . $token;

        [, $body] = $this->request('invitation.php?token=' . str_repeat('0', 64));
        $this->assertStringContainsString('data-state="invalid"', $body);

        // Signed out: sign in (and come back) or create the account.
        [, $body] = $this->request($page);
        $this->assertStringContainsString('data-state="signed_out"', $body);
        $this->assertStringContainsString('Invited promotion', $body);
        $this->assertStringContainsString('href="login.php?next=' . urlencode($page) . '"', $body);
        $this->assertStringContainsString('href="register.php?token=' . $token . '"', $body);

        // Another account: refused, even by a direct POST.
        $this->login($otherEmail);
        [, $body] = $this->request($page);
        $this->assertStringContainsString('data-state="other_account"', $body);
        preg_match('/name="csrf_token" value="([^"]+)"/', $body, $match);
        $this->request('invitation.php', ['csrf_token' => $match[1], 'token' => $token]);
        $isMember->execute([$this->promotionId, $invitedId]);
        $this->assertSame(0, (int) $isMember->fetchColumn());

        // The invited account: the login page brings it back, only to the invitation page.
        $this->cookie = '';
        [, $login] = $this->request('login.php?next=' . urlencode($page));
        $this->assertStringContainsString('action="login.php?next=' . htmlspecialchars(urlencode($page)) . '"', $login);
        preg_match('/name="csrf_token" value="([^"]+)"/', $login, $match);
        [$headers] = $this->request('login.php?next=' . urlencode($page), [
            'csrf_token' => $match[1], 'email' => $invitedEmail, 'password' => 'Password123!', 'action' => 'login',
        ]);
        $this->assertContains('Location: ' . $page, $headers);
        [, $body] = $this->request($page);
        $this->assertStringContainsString('data-state="can_join"', $body);
        $isMember->execute([$this->promotionId, $invitedId]);
        $this->assertSame(0, (int) $isMember->fetchColumn(), 'opening the link joins nothing');

        [$headers] = $this->request('invitation.php', ['csrf_token' => 'wrong', 'token' => $token]);
        $this->assertStringContainsString('400', $headers[0]);
        preg_match('/name="csrf_token" value="([^"]+)"/', $body, $match);
        [$headers] = $this->request('invitation.php', ['csrf_token' => $match[1], 'token' => $token]);
        $this->assertContains('Location: student.php?promotion=' . urlencode($this->promotionId), $headers);
        $isMember->execute([$this->promotionId, $invitedId]);
        $this->assertSame(1, (int) $isMember->fetchColumn());
        $used->execute([hash('sha256', $token)]);
        $this->assertSame(1, (int) $used->fetchColumn());
        [, $body] = $this->request('invitation.php', ['csrf_token' => $match[1], 'token' => $token]);
        $this->assertStringContainsString('data-state="invalid"', $body);

        // Already a member: the second invitation opens the promotion and is used up.
        [, $body] = $this->request('invitation.php?token=' . $secondToken);
        $this->assertStringContainsString('data-state="already_member"', $body);
        [$headers] = $this->request('invitation.php', ['csrf_token' => $match[1], 'token' => $secondToken]);
        $this->assertContains('Location: student.php?promotion=' . urlencode($this->promotionId), $headers);
        $used->execute([hash('sha256', $secondToken)]);
        $this->assertSame(1, (int) $used->fetchColumn());
        // One join, logged under the account itself; the second invitation added nothing.
        $logs = $this->membershipLogs($this->promotionId);
        $this->assertCount(1, $logs);
        $this->assertSame(['membership_added', $invitedId], array_slice($logs[0], 0, 2));
        $this->assertSame('promotion: Invited promotion (' . $this->promotionId . ') · account: ' . $invitedEmail . ' · role: member', $logs[0][2]);

        // The return path is a whitelist: no other page, no other site.
        foreach (['https://evil.example/', '//evil.example/', 'admin.php', 'invitation.php?token=' . $token . '&x=1'] as $next) {
            $this->cookie = '';
            [, $login] = $this->request('login.php?next=' . urlencode($next));
            $this->assertStringNotContainsString('next=', $login);
            preg_match('/name="csrf_token" value="([^"]+)"/', $login, $match);
            [$headers] = $this->request('login.php?next=' . urlencode($next), [
                'csrf_token' => $match[1], 'email' => $invitedEmail, 'password' => 'Password123!', 'action' => 'login',
            ]);
            $this->assertContains('Location: student.php?promotion=' . urlencode($this->promotionId), $headers);
        }
    }

    public function testAmbassadorRemovesMembersAndAppointsAmbassadorsButNotOtherAmbassadors(): void
    {
        [$ambassadorId, $ambassadorEmail] = $this->createUser('student');
        [$otherAmbassadorId] = $this->createUser('student');
        [$memberId, $memberEmail] = $this->createUser('student');
        [$inactiveId] = $this->createUser('student');
        [$outsiderId] = $this->createUser('student');
        $this->db->prepare("UPDATE users SET activation_token = 'pending-activation' WHERE id = ?")->execute([$inactiveId]);
        $university = TestUniversity::forDomain($this->db);
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $this->otherPromotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $promotion = $this->db->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, ?, 'active', ?)");
        $promotion->execute([$this->promotionId, 'Members A', $university]);
        $promotion->execute([$this->otherPromotionId, 'Members B', $university]);
        $member = $this->db->prepare('INSERT INTO promotion_members (promotion_id, user_id, role) VALUES (?, ?, ?)');
        $member->execute([$this->promotionId, $ambassadorId, 'ambassador']);
        $member->execute([$this->promotionId, $otherAmbassadorId, 'ambassador']);
        $member->execute([$this->promotionId, $memberId, 'member']);
        $member->execute([$this->promotionId, $inactiveId, 'member']);
        $member->execute([$this->otherPromotionId, $outsiderId, 'member']);
        $this->db->prepare("INSERT INTO files (id, user_id, promotion_id, original_name, file_path, file_type, status) VALUES (UUID(), ?, ?, 'kept.pdf', ?, 'application/pdf', 'pending')")
            ->execute([$inactiveId, $this->promotionId, 'kept-' . bin2hex(random_bytes(6)) . '.pdf']);
        $role = $this->db->prepare('SELECT role FROM promotion_members WHERE promotion_id = ? AND user_id = ?');
        $roleOf = function (string $userId) use ($role) {
            $role->execute([$this->promotionId, $userId]);
            return $role->fetchColumn();
        };

        $this->login($ambassadorEmail);
        $area = 'ambassador.php?promotion=' . $this->promotionId;
        [, $page] = $this->request($area);
        $this->assertStringContainsString('id="members"', $page);
        $this->assertStringContainsString($memberEmail, $page);
        // Same layout as the page of the administrators, whose rights the ambassadors do not have.
        $this->assertStringContainsString('id="promotion-details"', $page);
        foreach (['rename', 'delete', 'add_member', 'set_role'] as $reserved) {
            $this->assertStringNotContainsString('name="action" value="' . $reserved . '"', $page);
        }
        $this->assertSame(1, substr_count($page, 'value="appoint_ambassador"'), 'only the activated member can be appointed');
        $this->assertSame(2, substr_count($page, 'value="remove_member"'), 'only the two members can be removed');
        $this->assertStringNotContainsString('name="member_id" value="' . $otherAmbassadorId . '"', $page);
        preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match);
        $post = fn(string $action, string $target): array => $this->request('ambassador.php', [
            'csrf_token' => $match[1], 'promotion_id' => $this->promotionId, 'action' => $action, 'member_id' => $target,
        ]);
        $denied = 'Location: ambassador.php?promotion=' . urlencode($this->promotionId) . '&error=member_action_denied';

        foreach ([['remove_member', $otherAmbassadorId], ['appoint_ambassador', $inactiveId], ['remove_member', $ambassadorId],
                  ['remove_member', $outsiderId], ['appoint_ambassador', $outsiderId], ['remove_member', 'missing']] as [$action, $target]) {
            [$headers] = $post($action, $target);
            $this->assertContains($denied, $headers, "$action $target");
        }
        $this->assertSame('ambassador', $roleOf($otherAmbassadorId));
        $this->assertSame('member', $roleOf($inactiveId));
        $role->execute([$this->otherPromotionId, $outsiderId]);
        $this->assertSame('member', $role->fetchColumn());

        [$headers] = $post('appoint_ambassador', $memberId);
        $this->assertContains('Location: ambassador.php?promotion=' . urlencode($this->promotionId) . '&success=ambassador_appointed', $headers);
        $this->assertSame('ambassador', $roleOf($memberId));
        [$headers] = $post('remove_member', $inactiveId);
        $this->assertContains('Location: ambassador.php?promotion=' . urlencode($this->promotionId) . '&success=member_removed', $headers);
        $this->assertFalse($roleOf($inactiveId));
        $files = $this->db->prepare('SELECT COUNT(*) FROM files WHERE user_id = ? AND promotion_id = ?');
        $files->execute([$inactiveId, $this->promotionId]);
        $this->assertSame(1, (int) $files->fetchColumn(), 'the files of a removed member stay in the promotion');
        [, $page] = $this->request($area . '&success=member_removed');
        $this->assertStringContainsString('Le membre a été retiré de la promotion.', $page);
        // Only the two changes are logged, under the ambassador who made them; refusals are not.
        $logs = $this->membershipLogs($this->promotionId);
        $this->assertSame([['membership_role_changed', $ambassadorId], ['membership_removed', $ambassadorId]], array_map(static fn(array $l): array => array_slice($l, 0, 2), $logs));
        $this->assertStringContainsString('account: ' . $memberEmail . ' · role: ambassador', $logs[0][2]);
    }

    public function testUsersLeaveAPromotionOrStepDownButNotAsLastAmbassador(): void
    {
        [$userId, $email] = $this->createUser('student');
        [$otherAmbassadorId] = $this->createUser('student');
        $university = TestUniversity::forDomain($this->db);
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $this->otherPromotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $soloId = $this->db->query('SELECT UUID()')->fetchColumn();
        $promotion = $this->db->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, ?, 'active', ?)");
        $promotion->execute([$this->promotionId, 'Shared lead', $university]);
        $promotion->execute([$this->otherPromotionId, 'Plain member', $university]);
        $promotion->execute([$soloId, 'Solo lead', $university]);
        $member = $this->db->prepare('INSERT INTO promotion_members (promotion_id, user_id, role) VALUES (?, ?, ?)');
        $member->execute([$this->promotionId, $userId, 'ambassador']);
        $member->execute([$this->promotionId, $otherAmbassadorId, 'ambassador']);
        $member->execute([$this->otherPromotionId, $userId, 'member']);
        $member->execute([$soloId, $userId, 'ambassador']);
        $role = $this->db->prepare('SELECT role FROM promotion_members WHERE promotion_id = ? AND user_id = ?');
        $roleIn = function (string $promotionId) use ($role, $userId) {
            $role->execute([$promotionId, $userId]);
            return $role->fetchColumn();
        };

        try {
            $this->login($email);
            [, $page] = $this->request('settings.php');
            $this->assertSame(2, substr_count($page, 'value="step_down"'));
            $this->assertSame(3, substr_count($page, 'value="leave_promotion"'));
            $this->assertSame(2, preg_match_all('/value="(step_down|leave_promotion)"[^>]*disabled/', $page), 'both buttons are disabled for the solo lead');
            $this->assertStringContainsString('dernier ambassadeur de cette promotion', $page);
            preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match);
            $post = fn(string $action, string $promotionId): array => $this->request('settings.php', [
                'csrf_token' => $match[1], 'action' => $action, 'promotion_id' => $promotionId,
            ]);

            // The last ambassador can neither step down nor leave, whatever the page shows.
            foreach (['step_down', 'leave_promotion'] as $action) {
                [, $body] = $post($action, $soloId);
                $this->assertStringContainsString('nommez d’abord un autre ambassadeur', $body);
                $this->assertSame('ambassador', $roleIn($soloId));
            }
            [, $body] = $post('step_down', $this->otherPromotionId);
            $this->assertStringContainsString('Une erreur', $body);
            $this->assertSame('member', $roleIn($this->otherPromotionId));

            [$headers] = $post('step_down', $this->promotionId);
            $this->assertContains('Location: settings.php?success=ambassador_stepped_down', $headers);
            $this->assertSame('member', $roleIn($this->promotionId));
            [$headers] = $post('leave_promotion', $this->promotionId);
            $this->assertContains('Location: settings.php?success=promotion_left', $headers);
            $this->assertFalse($roleIn($this->promotionId));
            [$headers] = $post('leave_promotion', $this->otherPromotionId);
            $this->assertContains('Location: settings.php?success=promotion_left', $headers);
            $this->assertSame([['membership_role_changed', $userId], ['membership_removed', $userId]],
                array_map(static fn(array $l): array => array_slice($l, 0, 2), $this->membershipLogs($this->promotionId)));
            $this->assertSame([['membership_removed', $userId]],
                array_map(static fn(array $l): array => array_slice($l, 0, 2), $this->membershipLogs($this->otherPromotionId)));
            $this->assertSame([], $this->membershipLogs($soloId), 'refused changes are not logged');

            // Leaving the last promotion leads to the hub.
            $member->execute([$soloId, $otherAmbassadorId, 'ambassador']);
            [$headers] = $post('leave_promotion', $soloId);
            $this->assertContains('Location: discover.php?success=promotion_left', $headers);
            $this->assertFalse($roleIn($soloId));
            [, $hub] = $this->request('discover.php?success=promotion_left');
            $this->assertStringContainsString('Vous avez quitté la promotion.', $hub);
        } finally {
            $this->db->prepare('DELETE FROM promotions WHERE id = ?')->execute([$soloId]);
        }
    }

    public function testAdminManagesMembersAndRolesOnThePromotionPage(): void
    {
        [$adminId, $adminEmail] = $this->createUser('admin');
        [$leadId, $leadEmail] = $this->createUser('student');
        [$memberId, $memberEmail] = $this->createUser('student');
        [$inactiveId, $inactiveEmail] = $this->createUser('student');
        $this->db->prepare('UPDATE users SET activation_token = ? WHERE id = ?')->execute([bin2hex(random_bytes(8)), $inactiveId]);
        $outsiderId = $this->db->query('SELECT UUID()')->fetchColumn();
        $outsiderEmail = 'outsider_' . bin2hex(random_bytes(6)) . '@unknown-university.test';
        $this->db->prepare("INSERT INTO users (id, email, password, role) VALUES (?, ?, 'x', 'student')")->execute([$outsiderId, $outsiderEmail]);
        $this->userIds[] = $outsiderId;
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $this->db->prepare("INSERT INTO promotions (id, name, status, university_id, created_by) VALUES (?, 'Managed promotion', 'active', ?, ?)")
            ->execute([$this->promotionId, TestUniversity::forDomain($this->db), $leadId]);
        $this->db->prepare("INSERT INTO promotion_members (promotion_id, user_id, role) VALUES (?, ?, 'ambassador')")->execute([$this->promotionId, $leadId]);
        $role = $this->db->prepare('SELECT role FROM promotion_members WHERE promotion_id = ? AND user_id = ?');
        $roleOf = function (string $userId) use ($role) {
            $role->execute([$this->promotionId, $userId]);
            return $role->fetchColumn();
        };
        $page = 'admin_promotion.php?id=' . $this->promotionId;

        $this->login($leadEmail);
        [$headers] = $this->request($page);
        $this->assertContains('Location: login.php', $headers);

        $this->cookie = '';
        $this->login($adminEmail);
        [$headers] = $this->request('admin_promotion.php?id=00000000-0000-0000-0000-000000000000');
        $this->assertContains('Location: admin_promotions.php?error=admin_record_missing', $headers);
        [, $list] = $this->request('admin_promotions.php?q=Managed');
        $this->assertStringContainsString('href="admin_promotion.php?id=' . $this->promotionId . '"', $list);
        [, $body] = $this->request($page);
        $this->assertStringContainsString('Test university example.com', $body);
        $this->assertStringContainsString($leadEmail, $body);
        preg_match('/name="csrf_token" value="([^"]+)"/', $body, $match);
        $post = fn(array $fields): array => $this->request($page, ['csrf_token' => $match[1], 'promotion_id' => $this->promotionId] + $fields);

        [$headers] = $this->request($page, ['csrf_token' => 'wrong', 'promotion_id' => $this->promotionId, 'action' => 'delete']);
        $this->assertStringContainsString('400', $headers[0]);

        // Adding: existing accounts of the promotion's university only; an ambassador must be activated.
        foreach ([
            [['email' => 'nobody_' . bin2hex(random_bytes(4)) . '@example.com', 'role' => 'member'], 'Aucun compte n’existe pour cette adresse.'],
            [['email' => $outsiderEmail, 'role' => 'member'], 'n’appartient pas à l’université de la promotion'],
            [['email' => $inactiveEmail, 'role' => 'ambassador'], 'il ne peut pas être ambassadeur'],
            [['email' => $leadEmail, 'role' => 'member'], 'déjà membre de la promotion'],
        ] as [$fields, $message]) {
            [, $body] = $post(['action' => 'add_member'] + $fields);
            $this->assertStringContainsString($message, $body);
        }
        $this->assertFalse($roleOf($outsiderId));
        $this->assertFalse($roleOf($inactiveId));
        [$headers] = $post(['action' => 'add_member', 'email' => strtoupper($memberEmail), 'role' => 'member']);
        $this->assertContains('Location: ' . $page . '&success=admin_member_added', $headers);
        $this->assertSame('member', $roleOf($memberId));

        // Roles: the admin can take the role away, but the active promotion keeps an ambassador.
        [, $body] = $post(['action' => 'set_role', 'user_id' => $leadId, 'role' => 'member']);
        $this->assertStringContainsString('dernier ambassadeur d’une promotion active', $body);
        [, $body] = $post(['action' => 'remove_member', 'user_id' => $leadId]);
        $this->assertStringContainsString('dernier ambassadeur d’une promotion active', $body);
        [$headers] = $post(['action' => 'set_role', 'user_id' => $memberId, 'role' => 'ambassador']);
        $this->assertContains('Location: ' . $page . '&success=admin_role_changed', $headers);
        [$headers] = $post(['action' => 'set_role', 'user_id' => $leadId, 'role' => 'member']);
        $this->assertContains('Location: ' . $page . '&success=admin_role_changed', $headers);
        $this->assertSame('member', $roleOf($leadId));
        $this->assertSame('ambassador', $roleOf($memberId));
        [$headers] = $post(['action' => 'remove_member', 'user_id' => $leadId]);
        $this->assertContains('Location: ' . $page . '&success=admin_member_removed', $headers);
        $this->assertFalse($roleOf($leadId));

        // Each change is logged under the administrator, with the account concerned and the role given.
        $this->assertSame([
            ['membership_added', $adminId, 'promotion: Managed promotion (' . $this->promotionId . ') · account: ' . $memberEmail . ' · role: member'],
            ['membership_role_changed', $adminId, 'promotion: Managed promotion (' . $this->promotionId . ') · account: ' . $memberEmail . ' · role: ambassador'],
            ['membership_role_changed', $adminId, 'promotion: Managed promotion (' . $this->promotionId . ') · account: ' . $leadEmail . ' · role: member'],
            ['membership_removed', $adminId, 'promotion: Managed promotion (' . $this->promotionId . ') · account: ' . $leadEmail],
        ], $this->membershipLogs($this->promotionId));
        [, $logPage] = $this->request('admin_logs.php?q=' . urlencode($this->promotionId));
        $this->assertSame(4, substr_count($logPage, '<code>membership_'));
        $this->assertStringContainsString('· account: ' . $leadEmail . '</td>', $logPage);

        [$headers] = $post(['action' => 'rename', 'name' => 'Managed renamed']);
        $this->assertContains('Location: ' . $page . '&success=admin_updated', $headers);
        [, $body] = $this->request($page);
        $this->assertStringContainsString('Managed renamed', $body);
        [$headers] = $post(['action' => 'delete']);
        $this->assertContains('Location: admin_promotions.php?success=admin_promotion_deleted', $headers);
        $this->assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM promotions WHERE id = '{$this->promotionId}'")->fetchColumn());
    }

    /** Signs in with "remember me" and returns the cookie of the device, or '' if it is not remembered. */
    private function loginRemembered(string $email): string
    {
        $this->cookie = '';
        [, $login] = $this->request('login.php');
        preg_match('/name="csrf_token" value="([^"]+)"/', $login, $match);
        [$headers] = $this->request('login.php', ['csrf_token' => $match[1], 'email' => $email, 'password' => 'Password123!', 'action' => 'login', 'remember' => '1']);
        $this->assertStringContainsString('302', $headers[0]);
        $cookies = array_values(array_filter($headers, static fn(string $h): bool => str_starts_with($h, 'Set-Cookie: campusdrive_remember=')));
        if ($cookies === []) {
            return '';
        }
        $this->assertMatchesRegularExpression('/^Set-Cookie: campusdrive_remember=[0-9a-f]{64}; .*Max-Age=2592000; path=\/; HttpOnly; SameSite=Lax$/i', $cookies[0]);
        return explode(';', substr($cookies[0], strlen('Set-Cookie: ')))[0];
    }

    /** Whether a browser with only this cookie, so without any session, is signed in. The session is then in $this->cookie. */
    private function isRemembered(string $device): bool
    {
        $this->cookie = $device;
        [$headers] = $this->request('settings.php');
        return !in_array('Location: login.php', $headers, true);
    }

    public function testARememberedDeviceStaysSignedInUntilSignOutOrPasswordChange(): void
    {
        [$userId, $email] = $this->createUser('student');
        [, $adminEmail] = $this->createUser('admin');
        $csrf = function (): string {
            [, $page] = $this->request('settings.php');
            $this->assertSame(1, preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match));
            return $match[1];
        };

        $phone = $this->loginRemembered($email);
        $stored = $this->db->prepare('SELECT token_hash FROM remember_tokens WHERE user_id = ?');
        $stored->execute([$userId]);
        $this->assertFalse($this->isRemembered('campusdrive_remember=' . $stored->fetchColumn()), 'What the database holds must not sign in.');
        $laptop = $this->loginRemembered($email);
        $this->assertTrue($this->isRemembered($phone));
        $this->assertTrue($this->isRemembered($laptop));
        // The login page sends a remembered device to its home page.
        $this->cookie = $phone;
        [$headers] = $this->request('login.php');
        $this->assertStringContainsString('302', $headers[0]);

        // Signing out forgets this device only.
        $this->assertTrue($this->isRemembered($phone));
        $token = $csrf();
        $this->cookie .= '; ' . $phone;
        $this->request('logout.php', ['csrf_token' => $token]);
        $this->assertFalse($this->isRemembered($phone));
        $this->assertTrue($this->isRemembered($laptop));

        // A password change keeps the device it is made from, and forgets the others.
        $phone = $this->loginRemembered($email);
        $this->assertTrue($this->isRemembered($laptop));
        $token = $csrf();
        $this->cookie .= '; ' . $laptop;
        $this->request('settings.php', ['csrf_token' => $token, 'action' => 'change_password', 'current_password' => 'Password123!',
            'new_password' => 'Another-Pass-456!', 'confirm_password' => 'Another-Pass-456!']);
        $this->assertFalse($this->isRemembered($phone));
        $this->assertTrue($this->isRemembered($laptop));

        // Any other change of the password, such as a reset by email, forgets them all.
        $this->db->prepare('UPDATE users SET password = ? WHERE id = ?')->execute([password_hash('Password123!', PASSWORD_DEFAULT), $userId]);
        $this->assertFalse($this->isRemembered($laptop));

        // Become an administrator, or expired.
        $phone = $this->loginRemembered($email);
        $this->db->prepare("UPDATE users SET role = 'admin' WHERE id = ?")->execute([$userId]);
        $this->assertFalse($this->isRemembered($phone));
        $this->db->prepare("UPDATE users SET role = 'student' WHERE id = ?")->execute([$userId]);
        $phone = $this->loginRemembered($email);
        $this->db->prepare('UPDATE remember_tokens SET expires_at = ? WHERE user_id = ?')->execute([time() - 1, $userId]);
        $this->assertFalse($this->isRemembered($phone));
        $this->assertSame('', $this->loginRemembered($adminEmail), 'An administrator is never remembered.');

        // Someone else signing in on a remembered device replaces the account remembered there.
        $phone = $this->loginRemembered($email);
        [, $otherEmail] = $this->createUser('student');
        $this->assertTrue($this->isRemembered($phone));
        [, $login] = $this->request('login.php?activated=0'); // a message: the form is shown even when signed in
        $this->assertSame(1, preg_match('/name="csrf_token" value="([^"]+)"/', $login, $match));
        $this->cookie .= '; ' . $phone;
        $this->request('login.php', ['csrf_token' => $match[1], 'email' => $otherEmail, 'password' => 'Password123!', 'action' => 'login']);
        $this->assertFalse($this->isRemembered($phone));
    }

    public function testSigningInTakesTheCodeSentByEmail(): void
    {
        [$userId, $email] = $this->createUser('student');
        $password = function () use ($email): array {
            [, $login] = $this->send('login.php');
            preg_match('/name="csrf_token" value="([^"]+)"/', $login, $match);
            return $this->send('login.php', ['csrf_token' => $match[1], 'email' => $email, 'password' => 'Password123!', 'action' => 'login', 'remember' => '1'])[0];
        };
        $signedIn = fn(): bool => !in_array('Location: login.php', $this->send('settings.php')[0], true);
        $attempts = $this->db->prepare('SELECT attempts FROM login_codes WHERE user_id = ?');

        // Nobody gave a password: no code page.
        $this->cookie = '';
        $this->assertContains('Location: login.php', $this->send('login_code.php')[0]);

        // The password alone opens nothing, and remembers nothing.
        $this->giveLoginCode($email);
        $headers = $password();
        $this->assertContains('Location: login_code.php', $headers);
        $this->assertStringNotContainsString('campusdrive_remember', implode($headers));
        $this->assertFalse($signedIn());
        [, $page] = $this->send('login_code.php');
        $this->assertStringContainsString('h•••@example.com', $page);
        $this->assertStringNotContainsString($email, $page);
        $this->assertStringNotContainsString('value="resend"', $page);

        // Asking for another code before the end of the first one, or signing in again, keeps the first one.
        [$headers] = $this->postLoginCode(['action' => 'resend']);
        $this->assertContains('Location: login_code.php', $headers);
        [, $page] = $this->postLoginCode(['code' => '654321']);
        $this->assertStringContainsString('Code incorrect.', $page);
        $password();
        $attempts->execute([$userId]);
        $this->assertSame(1, (int) $attempts->fetchColumn(), 'signing in again gives no more attempts');

        // Too many attempts: even the right code is refused, and no other can be asked before the end of this one.
        for ($i = 1; $i < LoginCodeRepository::MAX_ATTEMPTS; $i++) {
            [, $page] = $this->postLoginCode(['code' => '654321']);
        }
        $this->assertStringContainsString('Trop d’essais', $page);
        $this->assertStringNotContainsString('value="resend"', $page);
        $this->postLoginCode(['code' => '123456']);
        $this->postLoginCode(['action' => 'resend']);
        $this->assertFalse($signedIn());

        // Expired: refused, and another one can be asked.
        $this->giveLoginCode($email, '123456', -1);
        [, $page] = $this->send('login_code.php');
        $this->assertStringContainsString('value="resend"', $page);
        $this->postLoginCode(['code' => '123456']);
        $this->assertFalse($signedIn());

        // The right one, with spaces as people type it. It works once.
        $this->giveLoginCode($email);
        $password();
        $waiting = $this->cookie;
        [$headers] = $this->postLoginCode(['code' => '123 456']);
        $this->assertContains('Location: discover.php', $headers);
        $this->assertStringContainsString('campusdrive_remember', implode($headers));
        $this->cookie = $waiting;
        $this->assertContains('Location: login.php', $this->send('login_code.php')[0], 'the session of the first step is over');
        $attempts->execute([$userId]);
        $this->assertFalse($attempts->fetchColumn());

        // A password changed in the meantime cancels the sign-in.
        $this->cookie = '';
        $this->giveLoginCode($email);
        $password();
        $this->db->prepare('UPDATE users SET password = ? WHERE id = ?')->execute([password_hash('Another123!', PASSWORD_DEFAULT), $userId]);
        $this->assertContains('Location: login.php', $this->send('login_code.php')[0]);
    }

    public function testTheAuthenticationAppReplacesTheCodeByEmail(): void
    {
        [$userId, $email] = $this->createUser('student');
        $totp = new \RobThree\Auth\TwoFactorAuth(new \RobThree\Auth\Providers\Qr\QRServerProvider());
        $post = function (array $fields): string {
            [, $page] = $this->send('security.php');
            $this->assertSame(1, preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match));
            return $this->send('security.php', ['csrf_token' => $match[1]] + $fields)[1];
        };
        $password = function () use ($email): void {
            $this->cookie = '';
            [, $login] = $this->send('login.php');
            preg_match('/name="csrf_token" value="([^"]+)"/', $login, $match);
            [$headers] = $this->send('login.php', ['csrf_token' => $match[1], 'email' => $email, 'password' => 'Password123!', 'action' => 'login']);
            $this->assertContains('Location: login_code.php', $headers);
        };
        // The codes work once: each use takes the next time step, as if the previous one were long gone.
        $newStep = fn() => $this->db->prepare('UPDATE user_totp SET last_step = 0 WHERE user_id = ?')->execute([$userId]);
        $codesIn = static function (string $page): array {
            preg_match_all('/\b(?:[A-Z2-9]{4}-){3}[A-Z2-9]{4}\b/', $page, $match);
            return $match[0];
        };

        $laptop = $this->loginRemembered($email);
        $this->cookie = '';
        $this->login($email);
        $this->assertStringContainsString('incorrect', $post(['action' => 'start_app', 'current_password' => 'Wrong123!']));
        $page = $post(['action' => 'start_app', 'current_password' => 'Password123!']);
        $this->assertStringContainsString('src="data:image/svg+xml;base64,', $page);
        $this->assertSame(1, preg_match('/id="app-secret">([A-Z2-7 ]+)</', $page, $match));
        $secret = str_replace(' ', '', $match[1]);
        $this->assertStringContainsString('Code incorrect', $post(['action' => 'confirm_app', 'code' => '000000' === $totp->getCode($secret) ? '111111' : '000000']));
        $this->assertFalse((new MfaRepository($this->db))->hasApp($userId));
        $codes = $codesIn($post(['action' => 'confirm_app', 'code' => $totp->getCode($secret)]));
        $this->assertCount(MfaRepository::RECOVERY_CODES, array_unique($codes));
        // Shown once, and neither they nor the secret are readable in the database.
        [, $page] = $this->send('security.php');
        $this->assertSame([], $codesIn($page));
        $this->assertStringNotContainsString($secret, $page);
        $stored = json_encode($this->db->query("SELECT * FROM user_totp WHERE user_id = '$userId'")->fetchAll())
            . json_encode($this->db->query("SELECT * FROM recovery_codes WHERE user_id = '$userId'")->fetchAll());
        $this->assertStringNotContainsString($secret, $stored);
        $this->assertStringNotContainsString(str_replace('-', '', $codes[0]), $stored);
        $this->assertFalse($this->isRemembered($laptop), 'a device remembered before the app is forgotten');

        // Signing in: no email code, not even one that was still valid.
        $this->giveLoginCode($email);
        $password();
        [, $page] = $this->postLoginCode(['code' => '123456']);
        $this->assertStringContainsString('Code incorrect', $page);
        $this->postLoginCode(['action' => 'resend']);
        // The code that turned the app on was used: it does not work again.
        [, $page] = $this->postLoginCode(['code' => $totp->getCode($secret)]);
        $this->assertStringContainsString('déjà utilisé', $page);
        $newStep();
        [$headers] = $this->postLoginCode(['code' => $totp->getCode($secret)]);
        $this->assertContains('Location: discover.php', $headers);

        // A recovery code, typed in lower case without dashes, works once.
        $password();
        [$headers] = $this->postLoginCode(['code' => strtolower(str_replace('-', ' ', $codes[0]))]);
        $this->assertContains('Location: discover.php', $headers);
        [, $page] = $this->send('security.php');
        $this->assertStringContainsString('restants : 9', $page);
        $password();
        [, $page] = $this->postLoginCode(['code' => $codes[0]]);
        $this->assertStringContainsString('Code incorrect', $page);

        // Too many wrong codes: even a right one is refused.
        for ($i = 1; $i <= MfaRepository::MAX_ATTEMPTS; $i++) {
            [, $page] = $this->postLoginCode(['code' => $codes[0]]);
        }
        $this->assertStringContainsString('Trop d’essais', $page);
        [, $page] = $this->postLoginCode(['code' => $codes[1]]);
        $this->assertStringContainsString('Trop d’essais', $page);
        (new RateLimitRepository($this->db))->clear('mfa_code', $userId);
        $this->postLoginCode(['code' => $codes[1]]);

        // Changes take the password and a code.
        $this->assertSame([], $codesIn($post(['action' => 'renew_codes', 'current_password' => 'Password123!', 'code' => $codes[1]])));
        $new = $codesIn($post(['action' => 'renew_codes', 'current_password' => 'Password123!', 'code' => $codes[2]]));
        $this->assertCount(MfaRepository::RECOVERY_CODES, $new);
        $post(['action' => 'disable_app', 'current_password' => 'Password123!', 'code' => $codes[3]]);
        $post(['action' => 'disable_app', 'current_password' => 'Wrong123!', 'code' => $new[0]]);
        $this->assertTrue((new MfaRepository($this->db))->hasApp($userId));
        $post(['action' => 'disable_app', 'current_password' => 'Password123!', 'code' => $new[0]]);
        $this->assertFalse((new MfaRepository($this->db))->hasApp($userId));
        $this->assertSame(0, (new MfaRepository($this->db))->countRecoveryCodes($userId));
        $this->cookie = '';
        $this->login($email); // by email again

        $logs = $this->db->prepare("SELECT action FROM logs WHERE user_id = ? AND (action LIKE 'mfa%' OR action LIKE 'recovery%') AND status = 'success' ORDER BY id");
        $logs->execute([$userId]);
        $this->assertSame(['mfa_enabled', 'recovery_code_used', 'recovery_code_used', 'recovery_codes_renewed', 'mfa_disabled'], $logs->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testAPasskeyReplacesTheCodeByEmail(): void
    {
        [$userId, $email] = $this->createUser('student');
        $url = parse_url((string) (getenv('APP_BASE_URL') ?: 'https://campusdrive.fr'));
        $device = new SoftwarePasskey($url['scheme'] . '://' . $url['host'] . (isset($url['port']) ? ':' . $url['port'] : ''));
        $stranger = new SoftwarePasskey($url['scheme'] . '://' . $url['host'] . (isset($url['port']) ? ':' . $url['port'] : ''));
        $mfa = new MfaRepository($this->db);
        $optionsIn = function (string $page): string {
            $this->assertSame(1, preg_match('/data-options="([^"]+)"/', $page, $match), 'No passkey asked');
            return html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
        };
        $post = function (array $fields): array {
            [, $page] = $this->send('security.php');
            $this->assertSame(1, preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match));
            return $this->send('security.php', ['csrf_token' => $match[1]] + $fields);
        };
        $password = function () use ($email): void {
            $this->cookie = '';
            [, $login] = $this->send('login.php');
            preg_match('/name="csrf_token" value="([^"]+)"/', $login, $match);
            [$headers] = $this->send('login.php', ['csrf_token' => $match[1], 'email' => $email, 'password' => 'Password123!', 'action' => 'login']);
            $this->assertContains('Location: login_code.php', $headers);
        };
        $signIn = fn(SoftwarePasskey $passkey): array => $this->postLoginCode(['action' => 'passkey', 'passkey' => $passkey->get($optionsIn($this->send('login_code.php')[1]))]);

        $laptop = $this->loginRemembered($email);
        $this->cookie = '';
        $this->login($email);
        $this->assertStringContainsString('incorrect', $post(['action' => 'start_passkey', 'current_password' => 'Wrong123!'])[1]);
        [, $page] = $post(['action' => 'start_passkey', 'current_password' => 'Password123!', 'passkey_name' => '<b>Phone</b>']);
        $this->assertStringContainsString('&lt;b&gt;Phone', $page);
        $answer = $device->create($optionsIn($page));
        [, $page] = $post(['action' => 'confirm_passkey', 'passkey' => '{}']);
        $this->assertStringContainsString('pas été acceptée', $page);
        // The refusal used the challenge up.
        $post(['action' => 'confirm_passkey', 'passkey' => $answer]);
        $this->assertSame([], $mfa->passkeys($userId));
        [, $page] = $post(['action' => 'confirm_passkey', 'passkey' => $device->create($optionsIn($this->send('security.php')[1]))]);
        $this->assertStringContainsString('La passkey est ajoutée.', $page);
        $this->assertSame(1, preg_match('/id="recovery-codes-list">([^<]+)</', $page, $match));
        $codes = explode("\n", trim($match[1]));
        $this->assertCount(MfaRepository::RECOVERY_CODES, $codes);
        $this->assertFalse($this->isRemembered($laptop), 'a device remembered before the passkey is forgotten');

        // Signing in: another passkey is refused, and so is a code by email.
        $this->giveLoginCode($email);
        $password();
        [, $page] = $signIn($stranger);
        $this->assertStringContainsString('pas été acceptée', $page);
        [, $page] = $this->postLoginCode(['code' => '123456']);
        $this->assertStringContainsString('Code incorrect', $page);
        $answer = $device->get($optionsIn($this->send('login_code.php')[1]));
        [$headers] = $this->postLoginCode(['action' => 'passkey', 'passkey' => $answer]);
        $this->assertContains('Location: discover.php', $headers);
        $password();
        [, $page] = $this->postLoginCode(['action' => 'passkey', 'passkey' => $answer]);
        $this->assertStringContainsString('pas été acceptée', $page, 'an answer works once');
        [$headers] = $this->postLoginCode(['code' => $codes[0]]);
        $this->assertContains('Location: discover.php', $headers);

        // Turning the app on as well takes the passkey or a code, and keeps the recovery codes.
        [, $page] = $post(['action' => 'start_app', 'current_password' => 'Password123!']);
        $this->assertStringNotContainsString('id="app-secret"', $page);
        [, $page] = $post(['action' => 'start_app', 'current_password' => 'Password123!', 'passkey' => $device->get($optionsIn($this->send('security.php')[1]))]);
        $this->assertSame(1, preg_match('/id="app-secret">([A-Z2-7 ]+)</', $page, $match));
        $totp = new \RobThree\Auth\TwoFactorAuth(new \RobThree\Auth\Providers\Qr\QRServerProvider());
        [, $page] = $post(['action' => 'confirm_app', 'code' => $totp->getCode(str_replace(' ', '', $match[1]))]);
        $this->assertTrue($mfa->hasApp($userId));
        $this->assertStringNotContainsString('recovery-codes-list', $page);
        $this->assertSame(9, $mfa->countRecoveryCodes($userId));

        // Someone else's passkey cannot be deleted, nor one's own without a confirmation.
        $id = $mfa->passkeys($userId)[0]['id'];
        [, $otherEmail] = $this->createUser('student');
        $mine = $this->cookie;
        $this->cookie = '';
        $this->login($otherEmail);
        $post(['action' => 'delete_passkey:' . $id, 'current_password' => 'Password123!']);
        $this->cookie = $mine;
        $post(['action' => 'delete_passkey:' . $id, 'current_password' => 'Password123!']);
        $this->assertCount(1, $mfa->passkeys($userId));
        [$headers] = $post(['action' => 'delete_passkey:' . $id, 'current_password' => 'Password123!', 'code' => $codes[1]]);
        $this->assertContains('Location: security.php?success=passkey_deleted', $headers);
        $this->assertSame([], $mfa->passkeys($userId));
        // The app remains: so do the recovery codes. They go with it.
        $this->assertSame(8, $mfa->countRecoveryCodes($userId));
        $post(['action' => 'disable_app', 'current_password' => 'Password123!', 'code' => $codes[2]]);
        $this->assertFalse($mfa->isProtected($userId));
        $this->assertSame(0, $mfa->countRecoveryCodes($userId));
        $this->cookie = '';
        $this->login($email); // by email again

        $logs = $this->db->prepare("SELECT action FROM logs WHERE user_id = ? AND (action LIKE 'mfa%' OR action LIKE 'passkey%') AND status = 'success' ORDER BY id");
        $logs->execute([$userId]);
        $this->assertSame(['passkey_added', 'mfa_enabled', 'passkey_deleted', 'mfa_disabled'], $logs->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Adds a passkey to the account, without the pages. */
    private function givePasskey(string $userId, string $email): SoftwarePasskey
    {
        $site = getenv('APP_BASE_URL') ?: 'https://campusdrive.fr';
        $url = parse_url($site);
        $device = new SoftwarePasskey($url['scheme'] . '://' . $url['host'] . (isset($url['port']) ? ':' . $url['port'] : ''));
        $passkeys = new Passkeys($site);
        $challenge = random_bytes(32);
        $passkey = $passkeys->register($device->create($passkeys->creationOptions($challenge, $userId, $email, [])), $challenge, $userId, $email, []);
        $this->assertNotNull($passkey);
        (new MfaRepository($this->db))->addPasskey($userId, $passkey, 'Test');
        return $device;
    }

    public function testAPasskeySignsInFromTheLoginPageWithoutThePassword(): void
    {
        [$studentId, $studentEmail] = $this->createUser('student');
        [$adminId, $adminEmail] = $this->createUser('admin');
        $student = $this->givePasskey($studentId, $studentEmail);
        $admin = $this->givePasskey($adminId, $adminEmail);
        $answer = '';
        $signIn = function (SoftwarePasskey $passkey, array $fields = [], string $query = '') use (&$answer): array {
            $this->cookie = '';
            [, $page] = $this->send('login.php' . $query);
            $this->assertSame(1, preg_match('/data-options="([^"]+)"/', $page, $options));
            preg_match('/name="csrf_token" value="([^"]+)"/', $page, $csrf);
            $answer = $passkey->get(html_entity_decode($options[1], ENT_QUOTES, 'UTF-8'));
            return $this->send('login.php' . $query, $fields + ['csrf_token' => $csrf[1], 'action' => 'passkey', 'passkey' => $answer]);
        };
        $remembers = static fn(array $headers): bool => preg_grep('/^Set-Cookie: campusdrive_remember=[0-9a-f]{64}/', $headers) !== [];

        [$headers] = $signIn($student);
        $this->assertContains('Location: discover.php', $headers);
        $this->assertFalse($remembers($headers));
        [, $settings] = $this->send('settings.php');
        $this->assertStringContainsString($studentEmail, $settings);

        [$headers] = $signIn($student, ['remember' => '1']);
        $this->assertTrue($remembers($headers));
        [$headers] = $signIn($admin, ['remember' => '1']);
        $this->assertContains('Location: admin.php', $headers);
        $this->assertFalse($remembers($headers), 'an administrator is never remembered');
        $next = 'invitation.php?token=' . str_repeat('a', 64);
        [$headers] = $signIn($student, [], '?next=' . urlencode($next));
        $this->assertContains('Location: ' . $next, $headers);

        // Someone is trying passwords on the account: its owner can still sign in.
        $limits = new RateLimitRepository($this->db);
        for ($i = 0; $i <= RateLimitRepository::LOGIN_ACCOUNT_MAX; $i++) {
            $limits->hit('login_account', $studentId, RateLimitRepository::LOGIN_WINDOW);
        }
        [$headers] = $signIn($student);
        $this->assertContains('Location: discover.php', $headers);
        $limits->clear('login_account', $studentId);

        // Refused: an answer already used, an unknown passkey, a device that did not check who uses it, anything else.
        $used = $answer;
        $refused = function (array $response): void {
            $this->assertStringContainsString('n’a pas été acceptée', $response[1]);
            [$headers] = $this->send('settings.php');
            $this->assertContains('Location: login.php', $headers);
        };
        $refused($signIn($student, ['passkey' => $used]));
        $refused($signIn(new SoftwarePasskey($student->origin)));
        $refused($signIn($student, ['passkey' => '{"rawId":["a"]}']));
        $student->verifiesUser = false;
        $refused($signIn($student));
        $student->verifiesUser = true;
        [$headers, $page] = $signIn($student, ['csrf_token' => 'wrong']);
        $this->assertStringNotContainsString('Location:', implode("\n", $headers));
        $this->db->prepare("UPDATE users SET activation_token = 'x' WHERE id = ?")->execute([$studentId]);
        $refused($signIn($student));
        $this->db->prepare('UPDATE users SET activation_token = NULL WHERE id = ?')->execute([$studentId]);
        (new MfaRepository($this->db))->deletePasskey($studentId, (new MfaRepository($this->db))->passkeys($studentId)[0]['id']);
        $refused($signIn($student));

        $logs = $this->db->prepare("SELECT COUNT(*) FROM logs WHERE user_id = ? AND action = 'login' AND status = 'success'");
        $logs->execute([$studentId]);
        $this->assertSame(4, (int) $logs->fetchColumn());
    }

    public function testAdministratorsAndAmbassadorsMustHaveAnAppOrAPasskey(): void
    {
        [$adminId, $adminEmail] = $this->createUser('admin');
        [$userId, $email] = $this->createUser('student');
        $mfa = new MfaRepository($this->db);
        $post = function (string $page, array $fields): array {
            [, $body] = $this->send($page);
            $this->assertSame(1, preg_match('/name="csrf_token" value="([^"]+)"/', $body, $match), $page);
            return $this->send($page, ['csrf_token' => $match[1]] + $fields);
        };
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $this->db->prepare("INSERT INTO promotions (id, name, status, university_id, created_by) VALUES (?, 'Mfa', 'pending', ?, ?)")
            ->execute([$this->promotionId, TestUniversity::forDomain($this->db), $userId]);
        $setRole = fn(string $role) => $this->db->prepare('REPLACE INTO promotion_members (promotion_id, user_id, role) VALUES (?, ?, ?)')->execute([$this->promotionId, $userId, $role]);

        // An administrator signs in with the code by email, then only sees the security page.
        $this->login($adminEmail);
        foreach (glob(dirname(__DIR__, 2) . '/*.php') as $file) {
            $page = basename($file);
            if (in_array($page, ['security.php', 'logout.php', 'index.php', 'contact.php', 'maintenance.php', 'login.php', 'login_code.php', 'register.php', 'activate.php', 'forgot_password.php', 'reset_password.php'], true)) {
                continue;
            }
            $this->assertContains('Location: security.php', $this->send($page)[0], $page);
            $this->assertContains('Location: security.php', $this->send($page . '/security.php')[0], $page);
            $this->assertContains('Location: security.php', $this->send($page, ['action' => 'delete', 'user_id' => $userId])[0], $page);
        }
        [, $page] = $this->send('security.php');
        $this->assertStringContainsString('id="mfa-required"', $page);

        // Setting the app up opens the site.
        [, $page] = $post('security.php', ['action' => 'start_app', 'current_password' => 'Password123!']);
        $this->assertSame(1, preg_match('/id="app-secret">([A-Z2-7 ]+)</', $page, $match));
        $totp = new \RobThree\Auth\TwoFactorAuth(new \RobThree\Auth\Providers\Qr\QRServerProvider());
        [, $page] = $post('security.php', ['action' => 'confirm_app', 'code' => $totp->getCode(str_replace(' ', '', $match[1]))]);
        $this->assertSame(1, preg_match('/id="recovery-codes-list">([^<]+)</', $page, $match));
        $codes = explode("\n", trim($match[1]));
        $this->assertStringContainsString('href="admin.php"', $page);
        $this->assertStringNotContainsString('id="mfa-required"', $page);
        $this->assertStringContainsString('200', $this->send('admin.php')[0][0]);

        // The last method stays; another one can replace it.
        [, $page] = $post('security.php', ['action' => 'disable_app', 'current_password' => 'Password123!', 'code' => $codes[0]]);
        $this->assertStringContainsString('ajoutez-en une autre', $page);
        $this->assertTrue($mfa->hasApp($adminId));
        $this->givePasskey($adminId, $adminEmail);
        [$headers] = $post('security.php', ['action' => 'disable_app', 'current_password' => 'Password123!', 'code' => $codes[0]]);
        $this->assertContains('Location: security.php?success=disabled', $headers);
        $passkeyId = $mfa->passkeys($adminId)[0]['id'];
        [, $page] = $post('security.php', ['action' => 'delete_passkey:' . $passkeyId, 'current_password' => 'Password123!', 'code' => $codes[1]]);
        $this->assertStringContainsString('ajoutez-en une autre', $page);
        $this->assertCount(1, $mfa->passkeys($adminId));
        $admin = $this->cookie;

        // A student is free to choose, also while their promotion request waits for an approval.
        $setRole('ambassador');
        $device = $this->loginRemembered($email);
        $this->assertStringContainsString('200', $this->send('settings.php')[0][0]);
        // Already signed in when the role comes: asked at the next page, on a remembered device too.
        $this->db->prepare("UPDATE promotions SET status = 'active' WHERE id = ?")->execute([$this->promotionId]);
        $this->assertContains('Location: security.php', $this->send('ambassador.php?promotion=' . $this->promotionId)[0]);
        $this->cookie = $device;
        $this->assertContains('Location: security.php', $this->send('settings.php')[0]);
        $setRole('member');
        $this->assertStringContainsString('200', $this->send('settings.php')[0][0]);
        $setRole('ambassador');
        $key = $this->givePasskey($userId, $email);
        $this->assertStringContainsString('200', $this->send('ambassador.php?promotion=' . $this->promotionId)[0][0]);

        // Devices lost: an administrator resets, but not their own account.
        $student = $this->cookie;
        $this->cookie = $admin;
        $this->assertStringContainsString('page Sécurité', $post('admin_users.php', ['action' => 'reset_mfa', 'user_id' => $adminId])[1]);
        $this->assertTrue($mfa->isProtected($adminId));
        [, $page] = $this->send('admin_users.php');
        $this->assertStringContainsString('mfa-modal-' . $userId, $page);
        $this->assertStringNotContainsString('mfa-modal-' . $adminId, $page);
        [$headers] = $post('admin_users.php', ['action' => 'reset_mfa', 'user_id' => $userId]);
        $this->assertContains('Location: admin_users.php?success=admin_mfa_reset_done', $headers);
        $this->assertStringContainsString('ni application ni passkey', $post('admin_users.php', ['action' => 'reset_mfa', 'user_id' => $userId])[1]);
        $this->assertFalse($mfa->isProtected($userId));
        $this->assertSame(0, $mfa->countRecoveryCodes($userId));
        $this->assertFalse($this->isRemembered($device));
        $this->cookie = $student;
        $this->assertContains('Location: security.php', $this->send('settings.php')[0]);
        $this->cookie = '';
        $this->login($email); // by email again
        // Only an administrator can do it.
        $this->db->prepare("DELETE FROM promotion_members WHERE user_id = ?")->execute([$userId]);
        $this->assertContains('Location: login.php', $this->send('admin_users.php', ['action' => 'reset_mfa', 'user_id' => $adminId])[0]);

        // The last administrator is rescued from the server.
        $rescue = function (string $email): array {
            exec('php ' . escapeshellarg(dirname(__DIR__, 2) . '/scripts/reset-mfa.php') . ' ' . escapeshellarg($email) . ' 2>&1', $output, $status);
            return [$status, implode("\n", $output)];
        };
        $this->assertSame(1, $rescue('nobody@example.com')[0]);
        [$status, $output] = $rescue($adminEmail);
        $this->assertSame(0, $status, $output);
        $this->assertFalse($mfa->isProtected($adminId));
        $this->assertSame(1, $rescue($adminEmail)[0], 'nothing left to reset');

        $logs = $this->db->prepare("SELECT user_id, details FROM logs WHERE action = 'mfa_reset' AND (details LIKE ? OR details LIKE ?) ORDER BY id");
        $logs->execute(["%{$userId}%", "%{$adminId}%"]);
        $this->assertSame([[$adminId, "account: {$email} ({$userId})"], [null, "account: {$adminEmail} ({$adminId})"]], $logs->fetchAll(PDO::FETCH_NUM));
    }

    /** An administrator cannot turn their only app off, but a recovery code is enough to move to another phone. */
    public function testALostAppIsReplacedWithARecoveryCode(): void
    {
        [$userId, $email] = $this->createUser('admin');
        $mfa = new MfaRepository($this->db);
        $totp = new \RobThree\Auth\TwoFactorAuth(new \RobThree\Auth\Providers\Qr\QRServerProvider());
        $lost = MfaRepository::newSecret();
        $codes = $mfa->enableApp($userId, $lost, $totp->getCode($lost));
        $stored = fn(): string => (string) $this->db->query("SELECT secret FROM user_totp WHERE user_id = '$userId'")->fetchColumn();
        $before = $stored();
        $post = function (array $fields): string {
            [, $page] = $this->send('security.php');
            $this->assertSame(1, preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match));
            return $this->send('security.php', ['csrf_token' => $match[1]] + $fields)[1];
        };

        [, $login] = $this->send('login.php');
        preg_match('/name="csrf_token" value="([^"]+)"/', $login, $match);
        $this->send('login.php', ['csrf_token' => $match[1], 'email' => $email, 'password' => 'Password123!', 'action' => 'login']);
        $this->postLoginCode(['code' => $codes[0]]);

        $this->assertStringNotContainsString('id="app-secret"', $post(['action' => 'start_app', 'current_password' => 'Password123!']));
        $this->assertStringNotContainsString('id="app-secret"', $post(['action' => 'start_app', 'current_password' => 'Wrong123!', 'code' => $codes[1]]));
        $page = $post(['action' => 'start_app', 'current_password' => 'Password123!', 'code' => $codes[1]]);
        $this->assertSame(1, preg_match('/id="app-secret">([A-Z2-7 ]+)</', $page, $match));
        $new = str_replace(' ', '', $match[1]);
        $post(['action' => 'confirm_app', 'code' => $totp->getCode($new) === '000000' ? '111111' : '000000']);
        $this->assertSame($before, $stored(), 'the previous app stays until the new one is confirmed');

        $this->assertStringContainsString('L’application est remplacée', $post(['action' => 'confirm_app', 'code' => $totp->getCode($new)]));
        $this->assertNotSame($before, $stored());
        $this->assertSame(8, $mfa->countRecoveryCodes($userId), 'the other recovery codes are kept');
        $this->db->prepare('UPDATE user_totp SET last_step = 0 WHERE user_id = ?')->execute([$userId]);
        $this->assertNull($mfa->consume($userId, $totp->getCode($lost)));
        $this->assertSame('app', $mfa->consume($userId, $totp->getCode($new)));
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM logs WHERE action = 'mfa_replaced' AND user_id = '$userId'")->fetchColumn());
    }

    public function testTheLastRecoveryCodeLetsCreateNewOnes(): void
    {
        [$userId, $email] = $this->createUser('student');
        $mfa = new MfaRepository($this->db);
        $totp = new \RobThree\Auth\TwoFactorAuth(new \RobThree\Auth\Providers\Qr\QRServerProvider());
        $secret = MfaRepository::newSecret();
        $codes = $mfa->enableApp($userId, $secret, $totp->getCode($secret));
        $keepOne = fn(string $code) => $this->db->prepare('DELETE FROM recovery_codes WHERE user_id = ? AND code_hash <> ?')
            ->execute([$userId, hash('sha256', str_replace('-', '', $code))]);
        $signIn = function (string $code) use ($email): array {
            $this->cookie = '';
            [, $login] = $this->send('login.php');
            preg_match('/name="csrf_token" value="([^"]+)"/', $login, $match);
            $this->send('login.php', ['csrf_token' => $match[1], 'email' => $email, 'password' => 'Password123!', 'action' => 'login']);
            return $this->postLoginCode(['code' => $code])[0];
        };
        $post = function (array $fields): string {
            [, $page] = $this->send('security.php');
            $this->assertSame(1, preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match));
            return $this->send('security.php', ['csrf_token' => $match[1]] + $fields)[1];
        };

        // A session opened with the app cannot do without a code, even when none is left.
        $this->db->prepare('UPDATE user_totp SET last_step = 0 WHERE user_id = ?')->execute([$userId]);
        $this->assertContains('Location: discover.php', $signIn($totp->getCode($secret)));
        $appSession = $this->cookie;

        $keepOne($codes[0]);
        $this->assertContains('Location: security.php', $signIn($codes[0]));
        $lastCodeSession = $this->cookie;
        $this->assertStringContainsString('id="last-code-used"', $this->send('security.php')[1]);
        $this->cookie = $appSession;
        $this->assertStringNotContainsString('id="last-code-used"', $this->send('security.php')[1]);
        $post(['action' => 'renew_codes', 'current_password' => 'Password123!']);
        $this->assertSame(0, $mfa->countRecoveryCodes($userId));

        // The other one can only create codes, with the password.
        $this->cookie = $lastCodeSession;
        $post(['action' => 'renew_codes', 'current_password' => 'Wrong123!']);
        $post(['action' => 'disable_app', 'current_password' => 'Password123!']);
        $this->assertStringNotContainsString('id="app-secret"', $post(['action' => 'start_app', 'current_password' => 'Password123!']));
        $this->assertTrue($mfa->hasApp($userId));
        $this->assertSame(0, $mfa->countRecoveryCodes($userId));
        $page = $post(['action' => 'renew_codes', 'current_password' => 'Password123!']);
        $this->assertSame(1, preg_match('/id="recovery-codes-list">([^<]+)</', $page, $match));
        $this->assertStringNotContainsString('id="last-code-used"', $page);
        $new = explode("\n", trim($match[1]));
        $this->assertStringNotContainsString('id="recovery-codes-list"', $post(['action' => 'renew_codes', 'current_password' => 'Password123!']), 'only once');
        $this->assertContains('Location: discover.php', $signIn($new[0]));

        // The last code used on the security page: the same, if the new app is not confirmed.
        $keepOne($new[1]);
        $this->assertStringContainsString('id="app-secret"', $post(['action' => 'start_app', 'current_password' => 'Password123!', 'code' => $new[1]]));
        $this->assertStringContainsString('id="last-code-used"', $post(['action' => 'cancel_setup']));
    }

    public function testTheLanguageChosenOnTheHomePageIsKeptByTheAccount(): void
    {
        [$userId, $email] = $this->createUser('student');
        $choose = function (string $locale): void {
            [, $page] = $this->send('index.php');
            $this->assertSame(1, preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match));
            $this->send('index.php', ['csrf_token' => $match[1], 'action' => 'change_locale', 'locale' => $locale]);
        };
        $language = $this->db->prepare('SELECT language FROM users WHERE id = ?');
        $stored = function () use ($language, $userId): string {
            $language->execute([$userId]);
            return (string) $language->fetchColumn();
        };
        $choose('en'); // not signed in: only this visit
        $this->assertSame('fr', $stored());
        $this->login($email);
        $choose('en');
        $this->assertSame('en', $stored());
        $choose('xx');
        $this->assertSame('en', $stored());
        $this->cookie = '';
        $this->login($email);
        $this->assertStringContainsString('<html lang="en">', $this->send('settings.php')[1]);
    }

    public function testDyslexicModeIsKeptByTheAccount(): void
    {
        [$userId, $email] = $this->createUser('student');
        $stylesheet = '<link href="/assets/css/dyslexic.css" rel="stylesheet">';
        $choose = function (string $page, string $action, array $fields): void {
            [, $body] = $this->send($page);
            $this->assertSame(1, preg_match('/name="csrf_token" value="([^"]+)"/', $body, $match), $page);
            $this->send($page, ['csrf_token' => $match[1], 'action' => $action] + $fields);
        };
        $mode = $this->db->prepare('SELECT dyslexic_mode FROM users WHERE id = ?');
        $stored = function () use ($mode, $userId): int {
            $mode->execute([$userId]);
            return (int) $mode->fetchColumn();
        };

        $choose('index.php', 'change_display', ['dyslexic_mode' => '1']); // not signed in: only this visit
        $this->assertStringContainsString($stylesheet, $this->send('login.php')[1]);
        $this->assertSame(0, $stored());

        $this->login($email); // the setting of the account wins
        $this->assertStringNotContainsString($stylesheet, $this->send('settings.php')[1]);
        $choose('settings.php', 'update_display', ['dyslexic_mode' => '1']);
        $this->assertSame(1, $stored());

        $this->cookie = '';
        $this->login($email);
        $this->assertStringContainsString($stylesheet, $this->send('settings.php')[1]);
        $choose('settings.php', 'update_display', []); // unchecked box
        $this->assertSame(0, $stored());
        $this->assertStringNotContainsString($stylesheet, $this->send('settings.php')[1]);
        $choose('index.php', 'change_display', ['dyslexic_mode' => '1']);
        $this->assertSame(1, $stored());
    }

    public function testTheTimeZoneIsKeptByTheAccount(): void
    {
        [$userId, $email] = $this->createUser('admin');
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $this->db->prepare("INSERT INTO promotions (id, name, status, university_id, created_at) VALUES (?, 'Time zone', 'active', ?, '2026-01-15 22:30:00')")
            ->execute([$this->promotionId, TestUniversity::forDomain($this->db)]);
        $page = 'admin_promotion.php?id=' . $this->promotionId;
        $choose = function (string $timeZone): string {
            [, $body] = $this->request('settings.php');
            $this->assertSame(1, preg_match('/name="csrf_token" value="([^"]+)"/', $body, $match));
            return $this->request('settings.php', ['csrf_token' => $match[1], 'action' => 'update_time_zone', 'time_zone' => $timeZone])[1];
        };
        $stored = $this->db->prepare('SELECT time_zone FROM users WHERE id = ?');

        $this->login($email);
        $this->assertStringContainsString('<option value="Europe/Paris" selected>', $this->request('settings.php')[1]);
        $this->assertStringContainsString('15/01/2026', $this->request($page)[1]);

        $choose('Indian/Reunion');
        $this->assertStringContainsString('16/01/2026', $this->request($page)[1]);
        $this->assertStringContainsString('alert-danger', $choose('Nowhere/Unknown'));
        $stored->execute([$userId]);
        $this->assertSame('Indian/Reunion', $stored->fetchColumn());

        $this->cookie = '';
        $this->login($email);
        $this->assertStringContainsString('16/01/2026', $this->request($page)[1]);
    }

    /** PHP drops all the fields of a request above post_max_size, the promotion included. */
    public function testAFileTooLargeIsRefusedOnThePageOfThePromotion(): void
    {
        [$adminId, $email] = $this->createUser('admin');
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $this->db->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, 'Too large', 'active', ?)")
            ->execute([$this->promotionId, TestUniversity::forDomain($this->db)]);
        $this->db->prepare("INSERT INTO promotion_members (promotion_id, user_id, role) VALUES (?, ?, 'member')")->execute([$this->promotionId, $adminId]);
        $this->login($email);
        $tooLarge = ['promotion_id' => $this->promotionId, 'content' => str_repeat('x', 11 * 1024 * 1024)];

        // The page gives the limit to the browser, which refuses the file before sending it.
        $this->assertMatchesRegularExpression('/id="uploadFileInput"[^>]* data-max-bytes="[1-9]\d+"/', $this->request('student.php?promotion=' . $this->promotionId)[1]);

        [$headers, $body] = $this->request('student.php?promotion=' . $this->promotionId, $tooLarge);
        $this->assertStringContainsString('200', $headers[0]);
        $this->assertMatchesRegularExpression('/<div class="alert alert-danger[^>]*>\s*Ce fichier est trop lourd/', $body);
        $this->assertStringContainsString('Too large', $body);

        // The address of the form gives no access to a promotion the account does not belong to.
        $this->db->prepare('DELETE FROM promotion_members WHERE user_id = ?')->execute([$adminId]);
        [$headers] = $this->request('student.php?promotion=' . $this->promotionId, $tooLarge);
        $this->assertContains('Location: discover.php?error=promotion_missing', $headers);
    }

    /** Who did what, readable after the deletion of the account or the promotion concerned. */
    public function testSensitiveActionsAreLogged(): void
    {
        [$adminId, $adminEmail] = $this->createUser('admin');
        [$leadId, $leadEmail] = $this->createUser('student');
        [$targetId, $targetEmail] = $this->createUser('student');
        $universityId = TestUniversity::forDomain($this->db);
        $tag = bin2hex(random_bytes(4));
        $add = $this->db->prepare("INSERT INTO promotions (id, name, status, university_id, created_by) VALUES (?, ?, 'pending', ?, ?)");
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $add->execute([$this->promotionId, 'Droit &amp; Eco', $universityId, $leadId]);
        $this->otherPromotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $add->execute([$this->otherPromotionId, 'Refused', $universityId, $leadId]);
        $lastLogId = (int) $this->db->query('SELECT COALESCE(MAX(id), 0) FROM logs')->fetchColumn();

        $post = function (string $page, array $fields): void {
            [, $body] = $this->request($page);
            $this->assertSame(1, preg_match('/name="csrf_token" value="([^"]+)"/', $body, $match), $page);
            $this->request($page, ['csrf_token' => $match[1]] + $fields);
        };
        $promotionPage = 'admin_promotion.php?id=' . $this->promotionId;
        $settings = $this->db->query("SELECT setting_key, value FROM settings WHERE setting_key LIKE 'announcement%'")->fetchAll(PDO::FETCH_KEY_PAIR);
        $shown = $settings['announcement_enabled'] === 'true';

        $this->login($adminEmail);
        $post('admin.php', ['approve_promo_id' => $this->promotionId]);
        $post('admin.php', ['reject_promo_id' => $this->otherPromotionId, 'reject_message' => '']);
        $post('admin_users.php', ['action' => 'email', 'user_id' => $targetId, 'email' => 'new_' . $targetEmail]);
        $post('admin_users.php', ['action' => 'email', 'user_id' => $targetId, 'email' => 'new_' . $targetEmail]); // no change: no entry
        $post('admin_users.php', ['action' => 'reset', 'user_id' => $targetId]);
        $post('admin_users.php', ['action' => 'delete', 'user_id' => $targetId]);
        $post('admin_users.php', ['action' => 'delete', 'user_id' => $adminId]); // refused: no entry
        $post('admin_settings.php', ['announcement_text' => html_entity_decode($settings['announcement_text'], ENT_QUOTES, 'UTF-8'), 'announcement_enabled' => $shown ? '1' : '0']);
        $post('admin_universities.php', ['action' => 'create', 'name' => "Log {$tag}", 'domains' => "a.log-{$tag}.fr"]);
        $created = (string) $this->db->query("SELECT id FROM universities WHERE name = 'Log {$tag}'")->fetchColumn();
        $post('admin_universities.php', ['action' => 'update', 'university_id' => $created, 'name' => "Log {$tag}", 'domains' => "b.log-{$tag}.fr"]);
        $post('admin_universities.php', ['action' => 'delete', 'university_id' => $created]);

        $this->cookie = '';
        $this->login($leadEmail);
        $post('ambassador.php?promotion=' . $this->promotionId, ['promotion_id' => $this->promotionId, 'invite_email' => "invited_{$tag}@example.com"]);
        $post('settings.php', ['action' => 'revoke_other_sessions', 'current_password' => 'Password123!']);
        $post('settings.php', ['action' => 'change_password', 'current_password' => 'Password123!', 'new_password' => 'Another-Pass-456!', 'confirm_password' => 'Another-Pass-456!']);

        $this->cookie = '';
        $this->login($adminEmail);
        $post($promotionPage, ['promotion_id' => $this->promotionId, 'action' => 'rename', 'name' => 'Droit']);
        $post($promotionPage, ['promotion_id' => $this->promotionId, 'action' => 'delete']);

        // The author deletes their own account: the entry keeps the address.
        [$leaverId, $leaverEmail] = $this->createUser('student');
        $this->cookie = '';
        $this->login($leaverEmail);
        $post('settings.php', ['action' => 'delete_account', 'current_password' => 'Password123!']);

        $stmt = $this->db->prepare("SELECT action, user_id, COALESCE(details, user_email) FROM logs WHERE id > ? AND action <> 'login' AND (user_id IN (?, ?) OR user_email = ?) ORDER BY id");
        $stmt->execute([$lastLogId, $adminId, $leadId, $leaverEmail]);
        $promotion = ' (' . $this->promotionId . ')';
        $this->assertSame([
            ['promotion_approved', $adminId, 'promotion: Droit & Eco' . $promotion],
            ['promotion_rejected', $adminId, 'promotion: Refused (' . $this->otherPromotionId . ')'],
            ['account_email_changed', $adminId, "account: {$targetEmail} ({$targetId}) · new email: new_{$targetEmail}"],
            ['password_reset_sent', $adminId, "account: new_{$targetEmail} ({$targetId})"],
            ['account_deleted', $adminId, "account: new_{$targetEmail} ({$targetId})"],
            ['announcement_changed', $adminId, 'shown: ' . ($shown ? 'yes' : 'no')],
            ['university_created', $adminId, "university: Log {$tag} [a.log-{$tag}.fr]"],
            ['university_updated', $adminId, "university: Log {$tag} [a.log-{$tag}.fr] · now: Log {$tag} [b.log-{$tag}.fr]"],
            ['university_deleted', $adminId, "university: Log {$tag} [b.log-{$tag}.fr]"],
            ['invitation_sent', $leadId, 'promotion: Droit & Eco' . $promotion . " · email: invited_{$tag}@example.com"],
            ['sessions_revoked', $leadId, null],
            ['password_changed', $leadId, null],
            ['promotion_renamed', $adminId, 'promotion: Droit & Eco' . $promotion . ' · new name: Droit'],
            ['promotion_deleted', $adminId, 'promotion: Droit' . $promotion . ' · members: 1'],
            ['account_deleted', null, $leaverEmail],
        ], $stmt->fetchAll(PDO::FETCH_NUM));
    }

    public function testDashboardShowsCountsAndWhoRequestedEachPromotion(): void
    {
        [, $adminEmail] = $this->createUser('admin');
        [$requesterId, $requesterEmail] = $this->createUser('student');
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $this->db->prepare("INSERT INTO promotions (id, name, status, university_id, created_by) VALUES (?, 'Requested & pending', 'pending', ?, ?)")
            ->execute([$this->promotionId, TestUniversity::forDomain($this->db), $requesterId]);
        $pending = (int) $this->db->query("SELECT COUNT(*) FROM promotions WHERE status = 'pending'")->fetchColumn();
        $memberships = (int) $this->db->query('SELECT COUNT(*) FROM promotion_members')->fetchColumn();

        $this->login($adminEmail);
        [, $page] = $this->request('admin.php');
        $this->assertStringContainsString('data-count="pending_promotions">' . $pending . '<', $page);
        $this->assertStringContainsString('data-count="memberships">' . $memberships . '<', $page);
        foreach (['universities', 'active_promotions', 'users', 'files'] as $key) {
            $this->assertStringContainsString('data-count="' . $key . '"', $page);
        }
        $this->assertStringContainsString('Requested &amp; pending', $page);
        $this->assertStringNotContainsString('&amp;amp;', $page);
        $this->assertStringContainsString('Test university example.com', $page);
        $this->assertStringContainsString($requesterEmail, $page);
    }

    public function testDashboardWarnsAboutPromotionsWithoutMembers(): void
    {
        [$adminId, $adminEmail] = $this->createUser('admin');
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $this->db->prepare("INSERT INTO promotions (id, name, status, university_id, empty_since) VALUES (?, 'Empty &amp; alone', 'active', ?, '2026-01-10 12:00:00')")
            ->execute([$this->promotionId, TestUniversity::forDomain($this->db)]);

        $this->login($adminEmail);
        [, $page] = $this->request('admin.php');
        $this->assertStringContainsString('id="empty-promotions"', $page);
        $this->assertStringContainsString('admin_promotion.php?id=' . $this->promotionId . '">Empty &amp; alone</a>', $page);
        $this->assertStringContainsString('09/02/2026', $page, '30 days later');

        // Just emptied: shown at once, before the worker notes it.
        $this->db->prepare('UPDATE promotions SET empty_since = NULL WHERE id = ?')->execute([$this->promotionId]);
        [, $page] = $this->request('admin.php');
        $this->assertStringContainsString('admin_promotion.php?id=' . $this->promotionId . '">Empty &amp; alone</a>', $page);

        $this->db->prepare("INSERT INTO promotion_members (promotion_id, user_id, role) VALUES (?, ?, 'member')")->execute([$this->promotionId, $adminId]);
        [, $page] = $this->request('admin.php');
        $this->assertStringNotContainsString('Empty &amp; alone', $page);
    }

    public function testAmbassadorsAndAdminsSetThePromotionPrivacy(): void
    {
        [$ambassadorId, $ambassadorEmail] = $this->createUser('student');
        [, $memberEmail] = $this->createUser('student');
        [$adminId, $adminEmail] = $this->createUser('admin');
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $this->db->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, 'Private & co', 'active', ?)")
            ->execute([$this->promotionId, TestUniversity::forDomain($this->db)]);
        $member = $this->db->prepare('INSERT INTO promotion_members (promotion_id, user_id, role) SELECT ?, id, ? FROM users WHERE email = ?');
        $member->execute([$this->promotionId, 'ambassador', $ambassadorEmail]);
        $member->execute([$this->promotionId, 'member', $memberEmail]);
        $settings = $this->db->prepare('SELECT description, visibility, join_policy FROM promotions WHERE id = ?');
        $current = function () use ($settings): array {
            $settings->execute([$this->promotionId]);
            return $settings->fetch();
        };
        $area = 'ambassador.php?promotion=' . urlencode($this->promotionId);

        $this->login($ambassadorEmail);
        [, $page] = $this->request($area);
        $this->assertStringContainsString('id="privacy"', $page);
        $this->assertMatchesRegularExpression('/name="visibility" id="visibility-hidden" value="hidden" checked/', $page);
        $this->assertMatchesRegularExpression('/name="join_policy" id="join-invite" value="invite" checked/', $page);
        preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match);
        $post = fn(array $fields): array => $this->request('ambassador.php', ['csrf_token' => $match[1], 'promotion_id' => $this->promotionId, 'action' => 'update_privacy'] + $fields);

        [$headers] = $post(['description' => '<b>Bienvenue</b>', 'visibility' => 'visible', 'join_policy' => 'request']);
        $this->assertContains('Location: ' . $area . '&success=privacy_updated', $headers);
        $this->assertSame(['description' => '<b>Bienvenue</b>', 'visibility' => 'visible', 'join_policy' => 'request'], $current());
        [, $page] = $this->request($area . '&success=privacy_updated');
        $this->assertStringContainsString('&lt;b&gt;Bienvenue&lt;/b&gt;</textarea>', $page);
        $this->assertMatchesRegularExpression('/value="request" checked/', $page);

        [$headers] = $post(['description' => '', 'visibility' => 'hidden', 'join_policy' => 'open']);
        $this->assertContains('Location: ' . $area . '&success=privacy_updated', $headers);
        $this->assertSame(['description' => null, 'visibility' => 'hidden', 'join_policy' => 'invite'], $current());
        foreach ([[['description' => str_repeat('a', 501), 'visibility' => 'visible', 'join_policy' => 'open'], 'promotion_description_too_long'],
                  [['description' => '', 'visibility' => 'everyone', 'join_policy' => 'open'], 'invalid_privacy_settings']] as [$fields, $key]) {
            [$headers] = $post($fields);
            $this->assertContains('Location: ' . $area . '&error=' . $key, $headers);
        }
        $this->assertSame('hidden', $current()['visibility']);

        // A plain member cannot change them.
        $this->cookie = '';
        $this->login($memberEmail);
        [, $studentPage] = $this->request('student.php?promotion=' . urlencode($this->promotionId));
        preg_match('/name="csrf_token" value="([^"]+)"/', $studentPage, $match);
        [$headers] = $this->request('ambassador.php', ['csrf_token' => $match[1], 'promotion_id' => $this->promotionId, 'action' => 'update_privacy', 'description' => '', 'visibility' => 'visible', 'join_policy' => 'open']);
        $this->assertContains('Location: student.php?promotion=' . urlencode($this->promotionId), $headers);
        $this->assertSame('hidden', $current()['visibility']);

        // The administrator sets them on the promotion's page.
        $this->cookie = '';
        $this->login($adminEmail);
        $adminPage = 'admin_promotion.php?id=' . $this->promotionId;
        [, $page] = $this->request($adminPage);
        $this->assertStringContainsString('id="privacy"', $page);
        preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match);
        [$headers] = $this->request($adminPage, ['csrf_token' => $match[1], 'promotion_id' => $this->promotionId, 'action' => 'privacy', 'description' => 'Open to all', 'visibility' => 'visible', 'join_policy' => 'open']);
        $this->assertContains('Location: ' . $adminPage . '&success=privacy_updated', $headers);
        $this->assertSame(['description' => 'Open to all', 'visibility' => 'visible', 'join_policy' => 'open'], $current());

        $logs = $this->db->prepare("SELECT user_id, details FROM logs WHERE action = 'promotion_privacy_changed' AND details LIKE ? ORDER BY id");
        $logs->execute(['%(' . $this->promotionId . ')%']);
        $this->assertSame([
            ['user_id' => $ambassadorId, 'details' => 'promotion: Private & co (' . $this->promotionId . ') · visibility: visible · join: request'],
            ['user_id' => $ambassadorId, 'details' => 'promotion: Private & co (' . $this->promotionId . ') · visibility: hidden · join: invite'],
            ['user_id' => $adminId, 'details' => 'promotion: Private & co (' . $this->promotionId . ') · visibility: visible · join: open'],
        ], $logs->fetchAll());
    }

    public function testHubListsOnlyTheVisibleActivePromotionsOfTheUniversity(): void
    {
        [$userId, $email] = $this->createUser('student');
        [$otherId, $otherEmail] = $this->createUser('student');
        $tag = bin2hex(random_bytes(4));
        $university = TestUniversity::forDomain($this->db);
        $elsewhere = TestUniversity::forDomain($this->db, 'hub-elsewhere.test');
        $insert = $this->db->prepare('INSERT INTO promotions (id, name, status, university_id, description, visibility, join_policy) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $ids = [];
        foreach ([
            'open' => ["Hub open $tag", 'active', $university, "<b>Welcome</b>\nSecond line", 'visible', 'open'],
            'mine' => ["Hub mine $tag", 'active', $university, null, 'visible', 'request'],
            'invite' => ["Hub invite $tag", 'active', $university, null, 'visible', 'invite'],
            'hidden' => ["Hub hidden $tag", 'active', $university, null, 'hidden', 'invite'],
            'pending' => ["Hub pending $tag", 'pending', $university, null, 'visible', 'open'],
            'elsewhere' => ["Hub elsewhere $tag", 'active', $elsewhere, null, 'visible', 'open'],
        ] as $key => $row) {
            $ids[$key] = $this->db->query('SELECT UUID()')->fetchColumn();
            $insert->execute([$ids[$key], ...$row]);
        }
        $member = $this->db->prepare("INSERT INTO promotion_members (promotion_id, user_id, role) VALUES (?, ?, 'member')");
        $member->execute([$ids['mine'], $userId]);
        $member->execute([$ids['open'], $otherId]);

        try {
            $this->login($email);
            [, $page] = $this->request('discover.php?q=' . $tag);
            preg_match_all('/data-promotion="([^"]+)"/', $page, $listed);
            $this->assertSame([$ids['invite'], $ids['mine'], $ids['open']], $listed[1], 'active, visible, same university, by name');
            $this->assertStringContainsString('&lt;b&gt;Welcome&lt;/b&gt;', $page);
            $this->assertStringContainsString('1 membre(s)', $page);
            $this->assertStringNotContainsString($otherEmail, $page, 'no member address');
            $this->assertStringContainsString('href="student.php?promotion=' . $ids['mine'] . '"', $page);
            $this->assertStringContainsString('Sur invitation', $page);

            [, $page] = $this->request('discover.php?q=' . urlencode("open $tag"));
            preg_match_all('/data-promotion="([^"]+)"/', $page, $listed);
            $this->assertSame([$ids['open']], $listed[1]);
            [, $page] = $this->request('discover.php?q=' . urlencode('Second line'));
            $this->assertStringContainsString('data-promotion="' . $ids['open'] . '"', $page, 'the search covers the description');
            [, $page] = $this->request('discover.php?q=nothing-' . $tag);
            $this->assertStringContainsString('id="hub-empty"', $page);

            // Joining: only the open promotion has a button, and the server checks again.
            [, $page] = $this->request('discover.php?q=' . $tag);
            $this->assertSame(1, substr_count($page, 'value="join_promotion"'));
            $this->assertMatchesRegularExpression('/value="join_promotion">\\s*<input type="hidden" name="promotion_id" value="' . $ids['open'] . '"/', $page);
            preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match);
            $join = fn(string $id): array => $this->request('discover.php', ['csrf_token' => $match[1], 'action' => 'join_promotion', 'promotion_id' => $id]);
            [$headers] = $this->request('discover.php', ['action' => 'join_promotion', 'promotion_id' => $ids['open']]);
            $this->assertStringContainsString('400', $headers[0]);
            foreach (['invite', 'hidden', 'pending', 'elsewhere'] as $key) {
                [$headers] = $join($ids[$key]);
                $this->assertContains('Location: discover.php?error=join_not_allowed', $headers, $key);
            }
            $isMember = $this->db->prepare('SELECT role FROM promotion_members WHERE promotion_id = ? AND user_id = ?');
            $isMember->execute([$ids['elsewhere'], $userId]);
            $this->assertFalse($isMember->fetchColumn());
            [$headers] = $join($ids['open']);
            $this->assertContains('Location: student.php?promotion=' . $ids['open'], $headers);
            $isMember->execute([$ids['open'], $userId]);
            $this->assertSame('member', $isMember->fetchColumn());
            [$headers] = $join($ids['open']);
            $this->assertContains('Location: student.php?promotion=' . $ids['open'], $headers, 'already a member: the promotion opens');
            $this->assertSame([['membership_added', $userId]], array_map(static fn(array $l): array => array_slice($l, 0, 2), $this->membershipLogs($ids['open'])));
            [, $page] = $this->request('discover.php?error=join_not_allowed');
            $this->assertStringContainsString('ses réglages ont peut-être changé', $page);

            // Requests: the promotion on request offers one, which can be cancelled.
            $this->db->prepare("UPDATE promotions SET join_policy = 'request' WHERE id = ?")->execute([$ids['invite']]);
            [, $page] = $this->request('discover.php?q=' . $tag);
            $this->assertSame(1, substr_count($page, 'value="request_join"'));
            $request = fn(string $action, string $id): array => $this->request('discover.php', ['csrf_token' => $match[1], 'action' => $action, 'promotion_id' => $id]);
            [$headers] = $request('request_join', $ids['hidden']);
            $this->assertContains('Location: discover.php?error=join_not_allowed', $headers);
            [$headers] = $request('request_join', $ids['invite']);
            $this->assertContains('Location: discover.php?success=join_request_sent', $headers);
            $notified = $this->db->prepare('SELECT join_requests_notified_at IS NOT NULL FROM promotions WHERE id = ?');
            $notified->execute([$ids['invite']]);
            $this->assertSame(1, (int) $notified->fetchColumn(), 'the ambassadors were emailed');
            [$headers] = $request('request_join', $ids['invite']);
            $this->assertContains('Location: discover.php?error=join_request_pending', $headers);
            [$headers] = $request('request_join', $ids['mine']);
            $this->assertContains('Location: student.php?promotion=' . $ids['mine'], $headers, 'already a member');
            [, $page] = $this->request('discover.php?q=' . $tag . '&success=join_request_sent');
            $this->assertStringContainsString('envoyée aux ambassadeurs', $page);
            $this->assertStringContainsString('data-request="pending"', $page);
            $this->assertSame(1, substr_count($page, 'value="cancel_join_request"'));
            [$headers] = $request('cancel_join_request', $ids['invite']);
            $this->assertContains('Location: discover.php?success=join_request_cancelled', $headers);
            [, $page] = $this->request('discover.php?q=' . $tag);
            $this->assertStringNotContainsString('data-request="pending"', $page);

            // Declined recently: no button, the date of the next possible request.
            $request('request_join', $ids['invite']);
            $this->db->prepare("UPDATE join_requests SET status = 'rejected', decided_at = NOW() WHERE promotion_id = ? AND user_id = ?")->execute([$ids['invite'], $userId]);
            [, $page] = $this->request('discover.php?q=' . $tag);
            $this->assertStringContainsString('data-request="rejected"', $page);
            $this->assertStringNotContainsString('value="request_join"', $page);
            [$headers] = $request('request_join', $ids['invite']);
            $this->assertContains('Location: discover.php?error=join_request_too_soon', $headers);
            $logs = $this->db->prepare("SELECT action FROM logs WHERE action LIKE 'join\\_request\\_%' AND user_id = ? ORDER BY id");
            $logs->execute([$userId]);
            $this->assertSame(['join_request_sent', 'join_request_cancelled', 'join_request_sent'], $logs->fetchAll(PDO::FETCH_COLUMN));
        } finally {
            $this->db->prepare('DELETE FROM promotions WHERE id IN (?, ?, ?, ?, ?, ?)')->execute(array_values($ids));
            $this->db->prepare('DELETE FROM universities WHERE id = ?')->execute([$elsewhere]);
        }
    }

    public function testAmbassadorsHandleJoinRequestsFromTheirArea(): void
    {
        [$ambassadorId, $ambassadorEmail] = $this->createUser('student');
        [$acceptedId, $acceptedEmail] = $this->createUser('student');
        [$declinedId, $declinedEmail] = $this->createUser('student');
        [$outsiderId] = $this->createUser('student');
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $this->db->prepare("INSERT INTO promotions (id, name, status, university_id, visibility, join_policy) VALUES (?, 'Requested', 'active', ?, 'visible', 'request')")
            ->execute([$this->promotionId, TestUniversity::forDomain($this->db)]);
        $this->db->prepare("INSERT INTO promotion_members (promotion_id, user_id, role) VALUES (?, ?, 'ambassador')")->execute([$this->promotionId, $ambassadorId]);
        $ask = $this->db->prepare('INSERT INTO join_requests (promotion_id, user_id) VALUES (?, ?)');
        $ask->execute([$this->promotionId, $acceptedId]);
        $ask->execute([$this->promotionId, $declinedId]);
        $area = 'ambassador.php?promotion=' . urlencode($this->promotionId);

        $this->login($ambassadorEmail);
        [, $hub] = $this->request('discover.php');
        $this->assertMatchesRegularExpression('/data-waiting-requests>2</', $hub);
        [, $studentPage] = $this->request('student.php?promotion=' . urlencode($this->promotionId));
        $this->assertMatchesRegularExpression('/data-waiting-requests>2</', $studentPage);
        [, $page] = $this->request($area);
        $this->assertStringContainsString('id="join-requests"', $page);
        $this->assertStringContainsString($acceptedEmail, $page);
        $this->assertStringContainsString($declinedEmail, $page);
        preg_match('/name="csrf_token" value="([^"]+)"/', $page, $match);
        $post = fn(string $action, string $requester): array => $this->request('ambassador.php', [
            'csrf_token' => $match[1], 'promotion_id' => $this->promotionId, 'action' => $action, 'requester_id' => $requester,
        ]);

        [$headers] = $post('accept_request', $outsiderId);
        $this->assertContains('Location: ' . $area . '&error=join_request_missing', $headers);
        [$headers] = $post('accept_request', $acceptedId);
        $this->assertContains('Location: ' . $area . '&success=join_request_accepted', $headers);
        $this->assertMatchesRegularExpression('/id="decline-modal-' . $declinedId . '".*?name="decline_message"/s', $page);
        [$headers] = $this->request('ambassador.php', ['csrf_token' => $match[1], 'promotion_id' => $this->promotionId, 'action' => 'decline_request',
            'requester_id' => $declinedId, 'decline_message' => 'Promotion réservée aux L3.']);
        $this->assertContains('Location: ' . $area . '&success=join_request_declined', $headers);
        [$headers] = $post('decline_request', $declinedId);
        $this->assertContains('Location: ' . $area . '&error=join_request_missing', $headers);

        $role = $this->db->prepare('SELECT role FROM promotion_members WHERE promotion_id = ? AND user_id = ?');
        $role->execute([$this->promotionId, $acceptedId]);
        $this->assertSame('member', $role->fetchColumn());
        $role->execute([$this->promotionId, $declinedId]);
        $this->assertFalse($role->fetchColumn());
        [, $page] = $this->request($area . '&success=join_request_accepted');
        $this->assertStringContainsString('la personne est maintenant membre', $page);
        $this->assertStringNotContainsString('id="join-requests"', $page);
        [, $hub] = $this->request('discover.php');
        $this->assertStringNotContainsString('data-waiting-requests', $hub);
        $actions = static fn(array $logs): array => array_map(static fn(array $l): array => array_slice($l, 0, 2), $logs);
        $this->assertSame([['membership_added', $ambassadorId]], $actions($this->membershipLogs($this->promotionId)));
        $this->assertSame([['join_request_declined', $ambassadorId]], $actions($this->joinRequestLogs($this->promotionId)));
    }

    /** The join request log entries about a promotion, oldest first: [action, actor id, details]. */
    private function joinRequestLogs(string $promotionId): array
    {
        $stmt = $this->db->prepare("SELECT action, user_id, details FROM logs WHERE action LIKE 'join\\_request\\_%' AND details LIKE ? ORDER BY id");
        $stmt->execute(['%(' . $promotionId . ')%']);
        return array_map(static fn(array $row): array => [$row['action'], $row['user_id'], $row['details']], $stmt->fetchAll());
    }

    public function testAdminSeesTheWaitingRequestsAndAddingTheAccountClosesItsRequest(): void
    {
        [, $adminEmail] = $this->createUser('admin');
        [$requesterId, $requesterEmail] = $this->createUser('student');
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $this->db->prepare("INSERT INTO promotions (id, name, status, university_id, visibility, join_policy) VALUES (?, 'Admin requests', 'active', ?, 'visible', 'request')")
            ->execute([$this->promotionId, TestUniversity::forDomain($this->db)]);
        $this->db->prepare('INSERT INTO join_requests (promotion_id, user_id) VALUES (?, ?)')->execute([$this->promotionId, $requesterId]);
        $page = 'admin_promotion.php?id=' . $this->promotionId;

        $this->login($adminEmail);
        [, $body] = $this->request($page);
        $this->assertMatchesRegularExpression('/id="join-requests".*?' . preg_quote($requesterEmail, '/') . '/s', $body);
        $this->assertStringContainsString('Visible · Sur demande', $body);
        preg_match('/name="csrf_token" value="([^"]+)"/', $body, $match);
        [$headers] = $this->request($page, ['csrf_token' => $match[1], 'promotion_id' => $this->promotionId, 'action' => 'add_member', 'email' => $requesterEmail, 'role' => 'member']);
        $this->assertContains('Location: ' . $page . '&success=admin_member_added', $headers);
        $status = $this->db->prepare('SELECT status FROM join_requests WHERE promotion_id = ? AND user_id = ?');
        $status->execute([$this->promotionId, $requesterId]);
        $this->assertSame('approved', $status->fetchColumn());
        [, $body] = $this->request($page);
        $this->assertStringContainsString('Aucune demande en attente.', $body);
    }

    public function testAnnouncementsAndFolderPathsAreEscapedWhenShown(): void
    {
        [$userId, $email] = $this->createUser('student');
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        // One text stored as is, which the application never does, and one stored encoded, as usual.
        $raw = '<img src=x onerror=alert(1)>';
        $this->db->prepare("INSERT INTO promotions (id, name, status, university_id, announcement_text, announcement_enabled) VALUES (?, 'Escaping', 'active', ?, ?, 1)")
            ->execute([$this->promotionId, TestUniversity::forDomain($this->db), '</textarea>' . $raw]);
        $this->db->prepare("INSERT INTO promotion_members (promotion_id, user_id, role) VALUES (?, ?, 'ambassador')")->execute([$this->promotionId, $userId]);
        foreach ([$raw, 'Droit &amp; &lt;Eco&gt;'] as $name) {
            $folderId = $this->db->query('SELECT UUID()')->fetchColumn();
            $this->db->prepare('INSERT INTO folders (id, promotion_id, name) VALUES (?, ?, ?)')->execute([$folderId, $this->promotionId, $name]);
            $this->db->prepare("INSERT INTO files (id, user_id, promotion_id, original_name, file_path, file_type, folder_id, status, processing_status) VALUES (UUID(), ?, ?, 'a.pdf', ?, 'application/pdf', ?, 'pending', 'clean')")
                ->execute([$userId, $this->promotionId, 'escaping_' . $folderId . '.pdf', $folderId]);
        }
        $settings = new SettingsRepository($this->db);
        $before = $settings->getAnnouncementDetails();
        try {
            $settings->updateAnnouncement('Exam & <b>results</b>', true);
            $this->login($email);
            [, $student] = $this->request('student.php?promotion=' . $this->promotionId);
            [, $ambassador] = $this->request('ambassador.php?promotion=' . $this->promotionId);
        } finally {
            $settings->updateAnnouncement(html_entity_decode($before['text'], ENT_QUOTES, 'UTF-8'), $before['enabled']);
        }
        $escaped = '&lt;img src=x onerror=alert(1)&gt;';
        $this->assertStringContainsString('</strong> Exam &amp; &lt;b&gt;results&lt;/b&gt;', $student);
        $this->assertStringContainsString('</strong> &lt;/textarea&gt;' . $escaped, $student);
        $this->assertStringContainsString('rows="3">&lt;/textarea&gt;' . $escaped . '</textarea>', $ambassador);
        $this->assertStringContainsString('>/' . $escaped . '</div>', $ambassador);
        $this->assertStringContainsString('>/Droit &amp; &lt;Eco&gt;</div>', $ambassador);
        foreach ([$student, $ambassador] as $page) {
            $this->assertStringNotContainsString($raw, $page);
            $this->assertStringNotContainsString('&amp;amp;', $page);
        }
    }

    public function testEverySignedInPageHasTheSameBannerWithTheCurrentPageHighlighted(): void
    {
        [$userId, $email] = $this->createUser('student');
        [, $adminEmail] = $this->createUser('admin');
        $university = TestUniversity::forDomain($this->db);
        $this->promotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $this->otherPromotionId = $this->db->query('SELECT UUID()')->fetchColumn();
        $insert = $this->db->prepare("INSERT INTO promotions (id, name, status, university_id) VALUES (?, ?, 'active', ?)");
        $insert->execute([$this->promotionId, 'Banner & co', $university]);
        $insert->execute([$this->otherPromotionId, 'Banner other', $university]);
        $member = $this->db->prepare('INSERT INTO promotion_members (promotion_id, user_id, role) VALUES (?, ?, ?)');
        $member->execute([$this->promotionId, $userId, 'ambassador']);
        $member->execute([$this->otherPromotionId, $userId, 'member']);
        $query = '?promotion=' . urlencode($this->promotionId);
        $banner = function (string $page): array {
            [, $body] = $this->request($page);
            $this->assertSame(1, preg_match('/<nav class="navbar navbar-dark (bg-[a-z]+)[^"]*" id="app-header">(.*?)<\/nav>/s', $body, $match), $page);
            preg_match_all('/<a href="([^"?]+)[^"]*" class="dropdown-item( active)?"/', $match[2], $links);
            $current = array_values(array_map(static fn(int $i): string => $links[1][$i], array_keys($links[2], ' active', true)));
            $this->assertStringContainsString('<button type="submit" class="dropdown-item text-danger">', $match[2], $page);
            $this->assertStringContainsString('id="header-menu"', $match[2], $page);
            $this->assertStringContainsString('bootstrap.bundle.min.js', $body, $page . ': the menu needs it');
            return ['colour' => $match[1], 'links' => $links[1], 'current' => $current, 'html' => $match[2]];
        };

        $this->login($email);
        $promotionLinks = ['student.php', 'ambassador.php', 'discover.php', 'settings.php'];
        $student = $banner('student.php' . $query);
        $this->assertSame(['colour' => 'bg-primary', 'links' => $promotionLinks, 'current' => ['student.php']], array_slice($student, 0, 3));
        $this->assertStringContainsString('Banner &amp; co', $student['html']);
        $this->assertStringNotContainsString('&amp;amp;', $student['html']);
        $this->assertStringContainsString('id="promotion-switcher"', $student['html']);
        $ambassador = $banner('ambassador.php' . $query);
        $this->assertSame(['colour' => 'bg-success', 'links' => $promotionLinks, 'current' => ['ambassador.php']], array_slice($ambassador, 0, 3));
        $this->assertStringContainsString('Banner &amp; co', $ambassador['html']);
        $this->assertStringContainsString('id="promotion-switcher"', $ambassador['html']);
        $this->assertSame(['colour' => 'bg-primary', 'links' => ['discover.php', 'settings.php'], 'current' => ['discover.php']], array_slice($banner('discover.php'), 0, 3));
        $this->assertSame(['colour' => 'bg-primary', 'links' => ['discover.php', 'settings.php'], 'current' => ['settings.php']], array_slice($banner('settings.php'), 0, 3));
        // A plain member of the other promotion: no ambassador link there.
        $this->assertSame(['student.php', 'discover.php', 'settings.php'], $banner('student.php?promotion=' . urlencode($this->otherPromotionId))['links']);

        $this->cookie = '';
        $this->login($adminEmail);
        $this->assertSame(['colour' => 'bg-dark', 'links' => ['discover.php', 'admin.php', 'settings.php'], 'current' => ['settings.php']], array_slice($banner('settings.php'), 0, 3));
        $this->assertSame(['colour' => 'bg-dark', 'links' => ['discover.php', 'admin.php', 'settings.php'], 'current' => ['admin.php']], array_slice($banner('admin.php'), 0, 3));
        $this->assertSame(['discover.php', 'admin.php', 'settings.php'], $banner('admin_users.php')['links']);
    }
}
