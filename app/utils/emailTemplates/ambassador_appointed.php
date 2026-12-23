<?php
require_once __DIR__ . '/layout.php';

/**
 * Email sent to a member appointed ambassador of a promotion by one of its ambassadors.
 *
 * @param string $promotionName Name of the promotion (plain text).
 * @param string $areaLink      Full URL to the ambassador area of that promotion.
 * @return array{subject: string, body: string}
 */
function ambassadorAppointedEmailTemplate(string $promotionName, string $areaLink): array
{
    $subject = 'Vous êtes ambassadeur d’une promotion / You are now an ambassador of a promotion';
    $safePromotion = htmlspecialchars($promotionName, ENT_QUOTES, 'UTF-8');
    $safeLink = htmlspecialchars($areaLink, ENT_QUOTES, 'UTF-8');

    $bodyFr = <<<HTML
<h2 style="margin-top:0;color:#198754;">Vous êtes ambassadeur</h2>
<p>Bonjour,</p>
<p>Vous êtes désormais ambassadeur de la promotion <strong>{$safePromotion}</strong> : vous pouvez inviter des étudiants, gérer les membres et valider les documents partagés.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$safeLink}" style="background-color:#198754;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Ouvrir l’espace ambassadeur</a>
</p>
HTML;

    $bodyEn = <<<HTML
<h2 style="margin-top:0;color:#198754;">You are an ambassador</h2>
<p>Hello,</p>
<p>You are now an ambassador of the <strong>{$safePromotion}</strong> promotion: you can invite students, manage members and approve shared documents.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$safeLink}" style="background-color:#198754;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Open the ambassador area</a>
</p>
HTML;

    return [
        'subject' => $subject,
        'body' => renderEmailLayout($bodyFr, $bodyEn),
    ];
}
