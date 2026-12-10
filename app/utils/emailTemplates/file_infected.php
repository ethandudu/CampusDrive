<?php
require_once __DIR__ . '/layout.php';

/**
 * Email sent to a student when the security scan refuses their file.
 *
 * @param string $fileName Original name of the refused file.
 * @return array{subject: string, body: string}
 */
function fileInfectedEmailTemplate(string $fileName): array
{
    $subject = 'Votre fichier a été refusé par l’analyse de sécurité / Your file failed the security scan';
    $safeName = htmlspecialchars($fileName, ENT_QUOTES, 'UTF-8');

    $bodyFr = <<<HTML
<h2 style="margin-top:0;color:#dc3545;">Fichier refusé</h2>
<p>Bonjour,</p>
<p>Votre fichier <strong>{$safeName}</strong> a été refusé par l’analyse de sécurité et a été supprimé. Il n’a été visible de personne.</p>
<p>Vérifiez votre fichier avant de le renvoyer.</p>
HTML;

    $bodyEn = <<<HTML
<h2 style="margin-top:0;color:#dc3545;">File refused</h2>
<p>Hello,</p>
<p>Your file <strong>{$safeName}</strong> was refused by the security scan and has been deleted. Nobody could see it.</p>
<p>Please check your file before uploading it again.</p>
HTML;

    return [
        'subject' => $subject,
        'body' => renderEmailLayout($bodyFr, $bodyEn),
    ];
}
