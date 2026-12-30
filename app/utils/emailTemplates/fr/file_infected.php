<?php
/**
 * The security scan refused a file: sent to its author.
 *
 * @var string $fileName
 */

return [
    'subject' => 'Votre fichier a été refusé par l’analyse de sécurité',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#dc3545;">Fichier refusé</h2>
<p>Bonjour,</p>
<p>Votre fichier <strong>{$fileName}</strong> a été refusé par l’analyse de sécurité et a été supprimé. Il n’a été visible de personne.</p>
<p>Vérifiez votre fichier avant de le renvoyer.</p>
HTML,
];
