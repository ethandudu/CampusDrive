<?php
require_once __DIR__ . '/layout.php';

/**
 * Email sent to an account whose request to join a promotion an ambassador declined.
 *
 * @param string $promotionName Name of the promotion (plain text).
 * @param string $message Optional message from the ambassador (plain text).
 * @param int $delayDays Days before the account can ask again.
 * @return array{subject: string, body: string}
 */
function joinRequestDeclinedEmailTemplate(string $promotionName, string $message, int $delayDays): array
{
    $subject = 'Demande d’adhésion refusée / Join request declined';
    $safePromotion = htmlspecialchars($promotionName, ENT_QUOTES, 'UTF-8');
    $safeMessage = nl2br(htmlspecialchars(trim($message), ENT_QUOTES, 'UTF-8'));

    $messageFr = $safeMessage !== '' ? "<p><strong>Message de l’ambassadeur :</strong><br>{$safeMessage}</p>" : '';
    $messageEn = $safeMessage !== '' ? "<p><strong>Message from the ambassador:</strong><br>{$safeMessage}</p>" : '';

    $bodyFr = <<<HTML
<h2 style="margin-top:0;color:#dc3545;">Demande refusée</h2>
<p>Bonjour,</p>
<p>Votre demande pour rejoindre la promotion <strong>{$safePromotion}</strong> a été refusée par ses ambassadeurs.</p>
{$messageFr}
<p>Vous pourrez envoyer une nouvelle demande dans {$delayDays} jours.</p>
HTML;

    $bodyEn = <<<HTML
<h2 style="margin-top:0;color:#dc3545;">Request declined</h2>
<p>Hello,</p>
<p>Your request to join the <strong>{$safePromotion}</strong> promotion has been declined by its ambassadors.</p>
{$messageEn}
<p>You can send a new request in {$delayDays} days.</p>
HTML;

    return [
        'subject' => $subject,
        'body' => renderEmailLayout($bodyFr, $bodyEn),
    ];
}
