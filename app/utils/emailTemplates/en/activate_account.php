<?php
/**
 * A new account must be activated from this email.
 *
 * @var string $email
 * @var string $link activation page
 */

return [
    'subject' => 'Activate your account !',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">Welcome to CampusDrive!</h2>
<p>Hello,</p>
<p>Your account <strong>{$email}</strong> has been created successfully.</p>
<p>Please open the link below and enter the password you chose when registering to activate your account: <a href="{$link}">Activate my account</a>.</p>
<p>If you did not request to activate your account, you can ignore this email.</p>
<p>See you soon on CampusDrive!</p>
HTML,
];
