<?php
require_once __DIR__ . '/layout.php';

/**
 * Email sent to an account that will be deleted for inactivity: signing in before the date keeps it.
 *
 * @param string $deletionDate Date of the deletion, YYYY-MM-DD.
 * @param string $loginLink Full URL to the sign-in page.
 * @return array{subject: string, body: string}
 */
function inactiveAccountWarningEmailTemplate(string $deletionDate, string $loginLink): array
{
    $subject = 'Votre compte va être supprimé / Your account will be deleted';
    $timestamp = strtotime($deletionDate);
    $dateFr = htmlspecialchars(date('d/m/Y', $timestamp), ENT_QUOTES, 'UTF-8');
    $dateEn = htmlspecialchars(date('Y-m-d', $timestamp), ENT_QUOTES, 'UTF-8');
    $safeLink = htmlspecialchars($loginLink, ENT_QUOTES, 'UTF-8');
    $button = 'style="background-color:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;"';

    $bodyFr = <<<HTML
<h2 style="margin-top:0;color:#dc3545;">Compte inactif</h2>
<p>Bonjour,</p>
<p>Vous ne vous êtes pas connecté(e) à CampusDrive depuis près d’un an. Sans connexion de votre part, votre compte sera supprimé le <strong>{$dateFr}</strong>.</p>
<p>Pour le garder, il suffit de vous connecter avant cette date.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$safeLink}" {$button}>Me connecter</a>
</p>
<p>Les fichiers que vous avez partagés restent dans leurs promotions.</p>
HTML;

    $bodyEn = <<<HTML
<h2 style="margin-top:0;color:#dc3545;">Inactive account</h2>
<p>Hello,</p>
<p>You have not signed in to CampusDrive for almost a year. Unless you sign in, your account will be deleted on <strong>{$dateEn}</strong>.</p>
<p>To keep it, just sign in before that date.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$safeLink}" {$button}>Sign in</a>
</p>
<p>The files you shared stay in their promotions.</p>
HTML;

    return [
        'subject' => $subject,
        'body' => renderEmailLayout($bodyFr, $bodyEn),
    ];
}
