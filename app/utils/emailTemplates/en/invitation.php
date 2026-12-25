<?php
/**
 * An ambassador invites a student, who may already have an account or not.
 *
 * @var string $promotion
 * @var string $link invitation page
 * @var int $days how long the link works
 */

return [
    'subject' => 'Invitation to join a promotion on CampusDrive',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">You've been invited to CampusDrive</h2>
<p>Hello,</p>
<p>The ambassador of the <strong>{$promotion}</strong> promotion has invited you to join it on CampusDrive.</p>
<p>Open the link below: you can sign in to your account, or create one, then join the promotion. This link is valid for {$days} days.</p>
<p style="text-align:center;margin:24px 0;">
<a href="{$link}" style="background-color:#0d6efd;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;display:inline-block;">View the invitation</a>
</p>
<p>If the button does not work, copy and paste this link into your browser: <br>{$link}</p>
HTML,
];
