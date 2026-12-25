<?php
/**
 * Someone tried to register with an address that already has an account. The register page answers as for a new
 * account, so as not to reveal it: this email tells the owner.
 *
 * @var string $email
 * @var string $link sign-in page
 */

return [
    'subject' => 'You already have a CampusDrive account',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">You already have an account</h2>
<p>Hello,</p>
<p>Someone just tried to register with <strong>{$email}</strong>, but a CampusDrive account already exists for this address.</p>
<p>If it was you, simply sign in. If you forgot your password, use "Forgot password" on the sign-in page.</p>
<p>Did you receive an invitation to join a promotion? Open the link of the invitation email again and sign in: you can join it with your current account.</p>
<p style="text-align:center;margin:28px 0;"><a href="{$link}" style="background-color:#0d6efd;color:#ffffff;padding:12px 24px;border-radius:6px;text-decoration:none;display:inline-block;">Sign in</a></p>
<p>If you did not make this request, you can ignore this message: your account has not been changed.</p>
HTML,
];
