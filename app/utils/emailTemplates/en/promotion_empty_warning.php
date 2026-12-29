<?php
/**
 * To the administrators: a promotion has no members left and will be deleted, unless a member is added.
 *
 * @var string $promotion
 * @var string $date YYYY-MM-DD
 * @var string $link page of the promotion in the administration
 */

$day = date('Y-m-d', strtotime($date));
$button = 'style="background-color:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;"';

return [
    'subject' => 'A promotion without members will be deleted',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#dc3545;">Promotion without members</h2>
<p>Hello,</p>
<p>The promotion <strong>{$promotion}</strong> has no members left. It will be deleted automatically from <strong>{$day}</strong>, with its folders and files.</p>
<p>To keep it, add a member to it before that date.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$link}" {$button}>Open the promotion</a>
</p>
HTML,
];
