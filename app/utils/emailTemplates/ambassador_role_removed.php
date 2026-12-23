<?php
require_once __DIR__ . '/layout.php';

/**
 * Email sent to an ambassador whose role an administrator took away: they stay a member of the promotion.
 *
 * @param string $promotionName Name of the promotion (plain text).
 * @return array{subject: string, body: string}
 */
function ambassadorRoleRemovedEmailTemplate(string $promotionName): array
{
    $subject = 'Vous n’êtes plus ambassadeur d’une promotion / You are no longer an ambassador of a promotion';
    $safePromotion = htmlspecialchars($promotionName, ENT_QUOTES, 'UTF-8');

    $bodyFr = <<<HTML
<h2 style="margin-top:0;color:#6c757d;">Rôle d’ambassadeur retiré</h2>
<p>Bonjour,</p>
<p>L’administration de CampusDrive vous a retiré le rôle d’ambassadeur de la promotion <strong>{$safePromotion}</strong>.</p>
<p>Vous restez membre de la promotion et gardez l’accès à ses documents.</p>
HTML;

    $bodyEn = <<<HTML
<h2 style="margin-top:0;color:#6c757d;">Ambassador role removed</h2>
<p>Hello,</p>
<p>The CampusDrive administration has taken away your ambassador role in the <strong>{$safePromotion}</strong> promotion.</p>
<p>You remain a member of the promotion and keep access to its documents.</p>
HTML;

    return [
        'subject' => $subject,
        'body' => renderEmailLayout($bodyFr, $bodyEn),
    ];
}
