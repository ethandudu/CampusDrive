<?php
/**
 * An administrator rejected the promotion request.
 *
 * @var string $promotion
 * @var string $message from the administrator, or empty
 */

$note = trim($message) === '' ? '' : '<p><strong>Message de l’administration :</strong><br>' . nl2br(trim($message)) . '</p>';

return [
    'subject' => "Votre demande d'espace de promotion a été refusée",
    'content' => <<<HTML
<h2 style="margin-top:0;color:#dc3545;">Demande refusée</h2>
<p>Bonjour,</p>
<p>Votre demande d'ouverture de l'espace <strong>{$promotion}</strong> a été refusée par l'administration.</p>
{$note}
HTML,
];
