<?php
require_once __DIR__ . '/layout.php';

/**
 * Email sent to a member removed from a promotion by one of its ambassadors or by an administrator.
 *
 * @param string $promotionName   Name of the promotion (plain text).
 * @param bool   $byAdministrator Whether an administrator, not an ambassador, removed the member.
 * @return array{subject: string, body: string}
 */
function membershipRemovedEmailTemplate(string $promotionName, bool $byAdministrator = false): array
{
    $subject = 'Vous ne faites plus partie d’une promotion / You are no longer part of a promotion';
    $safePromotion = htmlspecialchars($promotionName, ENT_QUOTES, 'UTF-8');
    $whoFr = $byAdministrator ? 'L’administration de CampusDrive vous a retiré de la promotion' : 'Un ambassadeur de la promotion';
    $whoFr .= " <strong>{$safePromotion}</strong>" . ($byAdministrator ? '.' : ' vous en a retiré.');
    $whoEn = $byAdministrator
        ? "The CampusDrive administration has removed you from the <strong>{$safePromotion}</strong> promotion."
        : "An ambassador of the <strong>{$safePromotion}</strong> promotion has removed you from it.";

    $bodyFr = <<<HTML
<h2 style="margin-top:0;color:#6c757d;">Retrait d’une promotion</h2>
<p>Bonjour,</p>
<p>{$whoFr} Vous n’avez plus accès à ses documents.</p>
<p>Les fichiers que vous y avez partagés restent dans la promotion. Votre compte CampusDrive et vos autres promotions ne changent pas.</p>
HTML;

    $bodyEn = <<<HTML
<h2 style="margin-top:0;color:#6c757d;">Removed from a promotion</h2>
<p>Hello,</p>
<p>{$whoEn} You no longer have access to its documents.</p>
<p>The files you shared there stay in the promotion. Your CampusDrive account and your other promotions do not change.</p>
HTML;

    return [
        'subject' => $subject,
        'body' => renderEmailLayout($bodyFr, $bodyEn),
    ];
}
