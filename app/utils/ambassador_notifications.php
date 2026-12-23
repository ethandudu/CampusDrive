<?php

use CampusDrive\Infrastructure\Database\MembershipRepository;
use CampusDrive\Infrastructure\Database\PromotionRepository;
use CampusDrive\Infrastructure\Database\UserRepository;

require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/emailTemplates/ambassador_appointed.php';
require_once __DIR__ . '/emailTemplates/ambassador_added.php';

/**
 * Emails sent once a member has become an ambassador of a promotion, by an ambassador or an administrator:
 * the new ambassador is told of their rights, and every other ambassador of the promotion is told of the
 * new one, except the person who made the appointment.
 */
function notifyAmbassadorAppointment(string $promotionId, string $newAmbassadorId, ?string $appointedBy): void
{
    $promotion = (new PromotionRepository())->getPromotionDetails($promotionId);
    $newAmbassador = (new UserRepository())->getUserDetails($newAmbassadorId);
    if ($promotion === null || $newAmbassador === null) {
        return;
    }
    $promotionName = html_entity_decode((string) $promotion['name'], ENT_QUOTES, 'UTF-8');
    $newEmail = html_entity_decode((string) $newAmbassador['email'], ENT_QUOTES, 'UTF-8');
    $areaLink = rtrim(APP_BASE_URL, '/') . '/ambassador.php?promotion=' . urlencode($promotionId);

    // One Mailer per message: Mailer::sendMail() adds its recipient to the ones already set.
    $appointed = ambassadorAppointedEmailTemplate($promotionName, $areaLink);
    (new Mailer())->sendMail($newEmail, $appointed['subject'], $appointed['body']);

    $added = ambassadorAddedEmailTemplate($promotionName, $newEmail, $areaLink);
    $excluded = array_filter([$newAmbassadorId, $appointedBy], static fn(?string $id): bool => $id !== null);
    foreach ((new MembershipRepository())->ambassadorEmails($promotionId, $excluded) as $email) {
        (new Mailer())->sendMail(html_entity_decode($email, ENT_QUOTES, 'UTF-8'), $added['subject'], $added['body']);
    }
}
