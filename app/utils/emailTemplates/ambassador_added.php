<?php
require_once __DIR__ . '/layout.php';

/**
 * Email sent to the ambassadors of a promotion when another member becomes one of its ambassadors.
 *
 * @param string $promotionName      Name of the promotion (plain text).
 * @param string $newAmbassadorEmail Address of the new ambassador (plain text).
 * @param string $areaLink           Full URL to the ambassador area of that promotion.
 * @return array{subject: string, body: string}
 */
function ambassadorAddedEmailTemplate(string $promotionName, string $newAmbassadorEmail, string $areaLink): array
{
    $subject = 'Nouvel ambassadeur dans votre promotion / New ambassador in your promotion';
    $safePromotion = htmlspecialchars($promotionName, ENT_QUOTES, 'UTF-8');
    $safeEmail = htmlspecialchars($newAmbassadorEmail, ENT_QUOTES, 'UTF-8');
    $safeLink = htmlspecialchars($areaLink, ENT_QUOTES, 'UTF-8');

    $bodyFr = <<<HTML
<h2 style="margin-top:0;color:#198754;">Nouvel ambassadeur</h2>
<p>Bonjour,</p>
<p><strong>{$safeEmail}</strong> est désormais ambassadeur de la promotion <strong>{$safePromotion}</strong>, avec les mêmes droits que vous.</p>
<p>Vous pouvez consulter la liste des membres et des ambassadeurs dans l’espace ambassadeur.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$safeLink}" style="background-color:#198754;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Ouvrir l’espace ambassadeur</a>
</p>
HTML;

    $bodyEn = <<<HTML
<h2 style="margin-top:0;color:#198754;">New ambassador</h2>
<p>Hello,</p>
<p><strong>{$safeEmail}</strong> is now an ambassador of the <strong>{$safePromotion}</strong> promotion, with the same rights as you.</p>
<p>You can see the list of members and ambassadors in the ambassador area.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$safeLink}" style="background-color:#198754;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Open the ambassador area</a>
</p>
HTML;

    return [
        'subject' => $subject,
        'body' => renderEmailLayout($bodyFr, $bodyEn),
    ];
}
