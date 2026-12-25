<?php
/**
 * The account will be deleted for inactivity: signing in before the date keeps it.
 *
 * @var string $date YYYY-MM-DD
 * @var string $link sign-in page
 */

$day = date('Y-m-d', strtotime($date));
$button = 'style="background-color:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;"';

return [
    'subject' => 'Your account will be deleted',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#dc3545;">Inactive account</h2>
<p>Hello,</p>
<p>You have not signed in to CampusDrive for almost a year. Unless you sign in, your account will be deleted on <strong>{$day}</strong>.</p>
<p>To keep it, just sign in before that date.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$link}" {$button}>Sign in</a>
</p>
<p>The files you shared stay in their promotions.</p>
HTML,
];
