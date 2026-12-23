<?php
require_once __DIR__ . '/layout.php';

/**
 * Email sent to a member removed from a promotion by one of its ambassadors.
 *
 * @param string $promotionName Name of the promotion (plain text).
 * @return array{subject: string, body: string}
 */
function membershipRemovedEmailTemplate(string $promotionName): array
{
    $subject = 'Vous ne faites plus partie d’une promotion / You are no longer part of a promotion';
    $safePromotion = htmlspecialchars($promotionName, ENT_QUOTES, 'UTF-8');

    $bodyFr = <<<HTML
<h2 style="margin-top:0;color:#6c757d;">Retrait d’une promotion</h2>
<p>Bonjour,</p>
<p>Un ambassadeur de la promotion <strong>{$safePromotion}</strong> vous en a retiré. Vous n’avez plus accès à ses documents.</p>
<p>Les fichiers que vous y avez partagés restent dans la promotion. Votre compte CampusDrive et vos autres promotions ne changent pas.</p>
HTML;

    $bodyEn = <<<HTML
<h2 style="margin-top:0;color:#6c757d;">Removed from a promotion</h2>
<p>Hello,</p>
<p>An ambassador of the <strong>{$safePromotion}</strong> promotion has removed you from it. You no longer have access to its documents.</p>
<p>The files you shared there stay in the promotion. Your CampusDrive account and your other promotions do not change.</p>
HTML;

    return [
        'subject' => $subject,
        'body' => renderEmailLayout($bodyFr, $bodyEn),
    ];
}
