<?php
/**
 * An ambassador rejected a file: sent to its author.
 *
 * @var string $fileName
 */

return [
    'subject' => 'Votre fichier a été refusé',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#dc3545;">Fichier refusé</h2>
<p>Bonjour,</p>
<p>Votre fichier <strong>{$fileName}</strong> a été refusé par l’ambassadeur de votre promotion et a été supprimé.</p>
<p>N'hésitez pas à le contacter si vous avez des questions à ce sujet.</p>
HTML,
];
