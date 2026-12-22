<?php

namespace CampusDrive\Infrastructure\Database;

use InvalidArgumentException;

final class InvitationRepository extends DatabaseRepository
{
    public function getInvitationByToken(string $token): ?array
    {
        $stmt = $this->connection()->prepare(
            'SELECT * FROM invitations WHERE token = ? AND is_used = 0 AND (expires_at IS NULL OR expires_at > NOW())'
        );
        $stmt->execute([InputSanitizer::sanitize($token)]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Marks a valid invitation as used and returns it, or returns null if the token is unknown, used or expired.
     * The update is conditional, so two requests with the same token cannot both get the invitation.
     */
    public function consumeInvitation(string $token): ?array
    {
        $invitation = $this->getInvitationByToken($token);
        if ($invitation === null) {
            return null;
        }
        $stmt = $this->connection()->prepare(
            'UPDATE invitations SET is_used = 1 WHERE id = ? AND is_used = 0 AND (expires_at IS NULL OR expires_at > NOW())'
        );
        $stmt->execute([$invitation['id']]);
        return $stmt->rowCount() === 1 ? $invitation : null;
    }

    public function markInvitationAsUsed(string $token): bool
    {
        $stmt = $this->connection()->prepare("UPDATE invitations SET is_used = 1 WHERE token = ?");
        return $stmt->execute([InputSanitizer::sanitize($token)]);
    }

    /**
     * Why an address cannot be invited to a promotion, or null if it can: only the students of the promotion's
     * university can be invited, so the address's domain must be listed by that university.
     *
     * @return 'invalid_email_domain'|'invite_other_university'|null 'invalid_email_domain' if the domain belongs
     *         to no university (or the promotion does not exist), 'invite_other_university' if it belongs to another one
     */
    public function inviteeRefusal(string $email, string $promotionId): ?string
    {
        $inviteeUniversity = (new UniversityRepository($this->connection()))->findByEmail($email);
        if ($inviteeUniversity === null) {
            return 'invalid_email_domain';
        }
        $stmt = $this->connection()->prepare('SELECT university_id FROM promotions WHERE id = ?');
        $stmt->execute([$promotionId]);
        $promotionUniversity = $stmt->fetchColumn();
        if ($promotionUniversity === false) {
            return 'invalid_email_domain';
        }
        return $inviteeUniversity['id'] === $promotionUniversity ? null : 'invite_other_university';
    }

    public function checkIfEmailIsAlreadyInvited(string $email, string $promotion_id): bool
    {
        $stmt = $this->connection()->prepare("SELECT COUNT(*) FROM invitations WHERE email = ? AND promotion_id = ?");
        $stmt->execute([InputSanitizer::sanitize($email), InputSanitizer::sanitize($promotion_id)]);
        return $stmt->fetchColumn() > 0;
    }

    public function createInvitation(string $email, string $promotion_id, string $token): bool
    {
        if (!InputSanitizer::isValidEmail($email)) {
            throw new InvalidArgumentException("Adresse email invalide.");
        }
        $stmt = $this->connection()->prepare("INSERT INTO invitations (email, promotion_id, token) VALUES (?, ?, ?)");
        return $stmt->execute([InputSanitizer::sanitize($email), $promotion_id, InputSanitizer::sanitize($token)]);
    }

    public function deleteInvitation(string $invitation_id, string $promotion_id): bool
    {
        $stmt = $this->connection()->prepare("DELETE FROM invitations WHERE id = ? AND promotion_id = ?");
        return $stmt->execute([InputSanitizer::sanitize($invitation_id), InputSanitizer::sanitize($promotion_id)]);
    }

    public function getPromotionInvitations(string $promotion_id): array
    {
        $stmt = $this->connection()->prepare("SELECT * FROM invitations WHERE promotion_id = ? ORDER BY created_at DESC");
        $stmt->execute([$promotion_id]);
        return $stmt->fetchAll();
    }
}
