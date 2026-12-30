<?php
/**
 * To the administrators: a promotion has no members left and will be deleted, unless a member is added.
 *
 * @var string $promotion
 * @var string $date YYYY-MM-DD
 * @var string $link page of the promotion in the administration
 */

$day = date('d/m/Y', strtotime($date));
$button = 'style="background-color:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;"';

return [
    'subject' => 'Une promotion sans membres va être supprimée',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#dc3545;">Promotion sans membres</h2>
<p>Bonjour,</p>
<p>La promotion <strong>{$promotion}</strong> n’a plus aucun membre. Elle sera supprimée automatiquement à partir du <strong>{$day}</strong>, avec ses dossiers et ses fichiers.</p>
<p>Pour la garder, ajoutez-lui un membre avant cette date.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$link}" {$button}>Ouvrir la promotion</a>
</p>
HTML,
];
