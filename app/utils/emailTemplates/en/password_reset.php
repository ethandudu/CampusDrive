<?php
/**
 * Link to choose a new password.
 *
 * @var string $link
 */

return [
    'subject' => 'Reset your password',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">Password reset</h2>
<p>A password reset was requested for your CampusDrive account.</p>
<p><a href="{$link}">Choose a new password</a></p>
<p>This link will expire in one hour. If you did not make this request, you can ignore this email.</p>
HTML,
];
