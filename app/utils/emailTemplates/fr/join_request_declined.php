<?php
/**
 * The ambassadors declined the request to join a promotion.
 *
 * @var string $promotion
 * @var string $message from the ambassador, or empty
 * @var int $days before another request
 */

$note = trim($message) === '' ? '' : '<p><strong>Message de l’ambassadeur :</strong><br>' . nl2br(trim($message)) . '</p>';

return [
    'subject' => 'Demande d’adhésion refusée',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#dc3545;">Demande refusée</h2>
<p>Bonjour,</p>
<p>Votre demande pour rejoindre la promotion <strong>{$promotion}</strong> a été refusée par ses ambassadeurs.</p>
{$note}
<p>Vous pourrez envoyer une nouvelle demande dans {$days} jours.</p>
HTML,
];
