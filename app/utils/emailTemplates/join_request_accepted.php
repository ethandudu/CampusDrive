<?php
require_once __DIR__ . '/layout.php';

/**
 * Email sent to an account whose request to join a promotion an ambassador accepted.
 *
 * @param string $promotionName Name of the promotion (plain text).
 * @param string $promotionLink Full URL to the student area of that promotion.
 * @return array{subject: string, body: string}
 */
function joinRequestAcceptedEmailTemplate(string $promotionName, string $promotionLink): array
{
    $subject = 'Demande d’adhésion acceptée / Join request accepted';
    $safePromotion = htmlspecialchars($promotionName, ENT_QUOTES, 'UTF-8');
    $safeLink = htmlspecialchars($promotionLink, ENT_QUOTES, 'UTF-8');

    $bodyFr = <<<HTML
<h2 style="margin-top:0;color:#198754;">Demande acceptée</h2>
<p>Bonjour,</p>
<p>Votre demande pour rejoindre la promotion <strong>{$safePromotion}</strong> a été acceptée : vous pouvez consulter ses documents et partager les vôtres.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$safeLink}" style="background-color:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Ouvrir la promotion</a>
</p>
HTML;

    $bodyEn = <<<HTML
<h2 style="margin-top:0;color:#198754;">Request accepted</h2>
<p>Hello,</p>
<p>Your request to join the <strong>{$safePromotion}</strong> promotion has been accepted: you can view its documents and share your own.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$safeLink}" style="background-color:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Open the promotion</a>
</p>
HTML;

    return [
        'subject' => $subject,
        'body' => renderEmailLayout($bodyFr, $bodyEn),
    ];
}
