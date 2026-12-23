<?php
require_once __DIR__ . '/layout.php';

/**
 * Email sent to an account that an administrator added to a promotion as a member.
 *
 * @param string $promotionName Name of the promotion (plain text).
 * @param string $promotionLink Full URL to the student area of that promotion.
 * @return array{subject: string, body: string}
 */
function membershipAddedEmailTemplate(string $promotionName, string $promotionLink): array
{
    $subject = 'Vous avez rejoint une promotion / You have joined a promotion';
    $safePromotion = htmlspecialchars($promotionName, ENT_QUOTES, 'UTF-8');
    $safeLink = htmlspecialchars($promotionLink, ENT_QUOTES, 'UTF-8');

    $bodyFr = <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">Nouvelle promotion</h2>
<p>Bonjour,</p>
<p>L’administration de CampusDrive vous a ajouté(e) à la promotion <strong>{$safePromotion}</strong> : vous pouvez consulter ses documents et partager les vôtres.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$safeLink}" style="background-color:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Ouvrir la promotion</a>
</p>
<p>Vous pouvez quitter la promotion à tout moment depuis vos paramètres.</p>
HTML;

    $bodyEn = <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">New promotion</h2>
<p>Hello,</p>
<p>The CampusDrive administration has added you to the <strong>{$safePromotion}</strong> promotion: you can view its documents and share your own.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$safeLink}" style="background-color:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Open the promotion</a>
</p>
<p>You can leave the promotion at any time from your settings.</p>
HTML;

    return [
        'subject' => $subject,
        'body' => renderEmailLayout($bodyFr, $bodyEn),
    ];
}
