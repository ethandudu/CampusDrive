<?php
/**
 * An administrator took the ambassador role away; the person stays a member.
 *
 * @var string $promotion
 */

return [
    'subject' => 'Vous n’êtes plus ambassadeur d’une promotion',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#6c757d;">Rôle d’ambassadeur retiré</h2>
<p>Bonjour,</p>
<p>L’administration de CampusDrive vous a retiré le rôle d’ambassadeur de la promotion <strong>{$promotion}</strong>.</p>
<p>Vous restez membre de la promotion et gardez l’accès à ses documents.</p>
HTML,
];
