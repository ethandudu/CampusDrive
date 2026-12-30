<?php
/**
 * An ambassador accepted the request to join a promotion.
 *
 * @var string $promotion
 * @var string $link student area
 */

return [
    'subject' => 'Demande d’adhésion acceptée',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#198754;">Demande acceptée</h2>
<p>Bonjour,</p>
<p>Votre demande pour rejoindre la promotion <strong>{$promotion}</strong> a été acceptée : vous pouvez consulter ses documents et partager les vôtres.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$link}" style="background-color:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">Ouvrir la promotion</a>
</p>
HTML,
];
