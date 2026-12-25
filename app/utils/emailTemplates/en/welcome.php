<?php
/**
 * The account was created from an invitation: it can be used at once.
 *
 * @var string $email
 */

return [
    'subject' => 'Welcome to CampusDrive!',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">Welcome to CampusDrive!</h2>
<p>Hello,</p>
<p>Your account <strong>{$email}</strong> has been created successfully.</p>
<p>You can now sign in to view your promotion's documents and share your own.</p>
<p>See you soon on CampusDrive!</p>
HTML,
];
