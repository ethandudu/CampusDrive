<?php
/**
 * Someone asks to join a promotion: sent to its ambassadors, at most once an hour.
 *
 * @var string $promotion
 * @var string $requester address of the account
 * @var string $link ambassador area
 */

return [
    'subject' => 'Nouvelle demande d’adhésion',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">Nouvelle demande d’adhésion</h2>
<p>Bonjour,</p>
<p><strong>{$requester}</strong> demande à rejoindre la promotion <strong>{$promotion}</strong>. Vous pouvez accepter ou refuser sa demande depuis l’espace ambassadeur.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$link}" style="background-color:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Voir les demandes</a>
</p>
<p>Vous recevez au plus un e-mail par heure pour cette promotion : d’autres demandes peuvent vous attendre.</p>
HTML,
];
