<?php
/**
 * An administrator approved the promotion request: its author is now its ambassador.
 *
 * @var string $promotion
 */

return [
    'subject' => 'Votre espace de promotion est actif',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#198754;">Espace de promotion activé</h2>
<p>Bonjour,</p>
<p>Votre demande d'ouverture de l'espace <strong>{$promotion}</strong> a été validée par l'administration.</p>
<p>Vous êtes désormais l’ambassadeur de cette promotion et pouvez inviter vos camarades et gérer les documents partagés.</p>
HTML,
];
