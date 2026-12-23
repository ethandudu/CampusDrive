<?php
require_once __DIR__ . '/layout.php';

/**
 * Email sent to a student invited by a promotion ambassador.
 *
 * @param string $promotionName Name of the promotion the student is invited to.
 * @param string $invitationLink Full URL to the invitation page (invitation.php), including the token.
 *                               It serves both new and existing accounts.
 * @return array{subject: string, body: string}
 */
function invitationEmailTemplate(string $promotionName, string $invitationLink): array
{
    $subject = 'Invitation à rejoindre une promotion sur CampusDrive / Invitation to join a promotion on CampusDrive';
    $safeLink = htmlspecialchars($invitationLink, ENT_QUOTES, 'UTF-8');
    $days = \CampusDrive\Infrastructure\Database\InvitationRepository::LIFETIME_DAYS;
    $safePromotion = htmlspecialchars($promotionName, ENT_QUOTES, 'UTF-8');

    $bodyFr = <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">Vous êtes invité(e) sur CampusDrive</h2>
<p>Bonjour,</p>
<p>L’ambassadeur de la promotion <strong>{$safePromotion}</strong> vous invite à la rejoindre sur CampusDrive.</p>
<p>Ouvrez le lien ci-dessous : vous pourrez vous connecter à votre compte, ou en créer un, puis rejoindre la promotion. Ce lien est valable {$days} jours.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$safeLink}" style="background-color:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Voir l’invitation</a>
</p>
<p>Si le bouton ne fonctionne pas, copiez-collez ce lien dans votre navigateur : <br>{$safeLink}</p>
HTML;

    $bodyEn = <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">You've been invited to CampusDrive</h2>
<p>Hello,</p>
<p>The ambassador of the <strong>{$safePromotion}</strong> promotion has invited you to join it on CampusDrive.</p>
<p>Open the link below: you can sign in to your account, or create one, then join the promotion. This link is valid for {$days} days.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$safeLink}" style="background-color:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">View the invitation</a>
</p>
<p>If the button does not work, copy and paste this link into your browser: <br>{$safeLink}</p>
HTML;

    return [
        'subject' => $subject,
        'body' => renderEmailLayout($bodyFr, $bodyEn),
    ];
}
