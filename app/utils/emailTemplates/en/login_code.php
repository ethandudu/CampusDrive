<?php
/**
 * The code asked after the password.
 *
 * @var string $code
 * @var int $minutes how long it works
 */

$style = 'font-size:32px;font-weight:bold;letter-spacing:6px;margin:24px 0;';

return [
    'subject' => 'Your sign-in code',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">Your sign-in code</h2>
<p>Enter this code on the CampusDrive sign-in page:</p>
<p style="{$style}">{$code}</p>
<p>It is valid for {$minutes} minutes and works once. Never share it with anyone.</p>
<p>If you are not trying to sign in, someone knows your password: change it now.</p>
HTML,
];
