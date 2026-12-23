<?php
require_once __DIR__ . '/layout.php';

/**
 * Email sent to the ambassadors of a promotion when someone asks to join it. At most one an hour per
 * promotion: the requests that follow are only listed in the ambassador area.
 *
 * @param string $promotionName Name of the promotion (plain text).
 * @param string $requesterEmail Address of the account that asked (plain text).
 * @param string $areaLink Full URL to the ambassador area of that promotion.
 * @return array{subject: string, body: string}
 */
function joinRequestReceivedEmailTemplate(string $promotionName, string $requesterEmail, string $areaLink): array
{
    $subject = 'Nouvelle demande d’adhésion / New join request';
    $safePromotion = htmlspecialchars($promotionName, ENT_QUOTES, 'UTF-8');
    $safeRequester = htmlspecialchars($requesterEmail, ENT_QUOTES, 'UTF-8');
    $safeLink = htmlspecialchars($areaLink, ENT_QUOTES, 'UTF-8');

    $bodyFr = <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">Nouvelle demande d’adhésion</h2>
<p>Bonjour,</p>
<p><strong>{$safeRequester}</strong> demande à rejoindre la promotion <strong>{$safePromotion}</strong>. Vous pouvez accepter ou refuser sa demande depuis l’espace ambassadeur.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$safeLink}" style="background-color:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Voir les demandes</a>
</p>
<p>Vous recevez au plus un e-mail par heure pour cette promotion : d’autres demandes peuvent vous attendre.</p>
HTML;

    $bodyEn = <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">New join request</h2>
<p>Hello,</p>
<p><strong>{$safeRequester}</strong> asks to join the <strong>{$safePromotion}</strong> promotion. You can accept or decline the request from the ambassador area.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$safeLink}" style="background-color:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">See the requests</a>
</p>
<p>You receive at most one email an hour for this promotion: other requests may be waiting.</p>
HTML;

    return [
        'subject' => $subject,
        'body' => renderEmailLayout($bodyFr, $bodyEn),
    ];
}
