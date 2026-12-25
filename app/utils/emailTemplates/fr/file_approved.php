<?php
/**
 * An ambassador approved a file: sent to its author.
 *
 * @var string $fileName
 */

return [
    'subject' => 'Votre fichier a été validé',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#198754;">Fichier validé</h2>
<p>Bonjour,</p>
<p>Bonne nouvelle : votre fichier <strong>{$fileName}</strong> a été validé par l’ambassadeur de votre promotion.</p>
<p>Il est désormais visible par l'ensemble de la promotion.</p>
HTML,
];
