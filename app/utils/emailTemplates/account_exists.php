<?php
require_once __DIR__ . '/layout.php';

/**
 * Email sent when someone tries to register with an address that already has an account.
 * The register page answers exactly as for a new account (so it does not reveal which
 * addresses are registered); this email lets the real owner know what happened.
 *
 * @param string $email The already registered email address.
 * @param string $loginLink Absolute URL of the login page.
 * @return array{subject: string, body: string}
 */
function accountExistsEmailTemplate(string $email, string $loginLink): array
{
    $subject = 'Vous avez déjà un compte CampusDrive / You already have a CampusDrive account';
    $email = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
    $loginLink = htmlspecialchars($loginLink, ENT_QUOTES, 'UTF-8');

    $bodyFr = <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">Vous avez déjà un compte</h2>
<p>Bonjour,</p>
<p>Une inscription vient d’être demandée avec l’adresse <strong>{$email}</strong>, mais un compte CampusDrive existe déjà pour cette adresse.</p>
<p>Si c’était vous, connectez-vous simplement. En cas d’oubli de votre mot de passe, utilisez « Mot de passe oublié » sur la page de connexion.</p>
<p>Vous avez reçu une invitation à rejoindre une promotion ? Ouvrez de nouveau le lien de l’e-mail d’invitation et connectez-vous : vous pourrez la rejoindre avec votre compte actuel.</p>
<p style="text-align:center;margin:28px 0;"><a href="{$loginLink}" style="background-color:#0d6efd;color:#ffffff;padding:12px 24px;border-radius:6px;text-decoration:none;display:inline-block;">Se connecter</a></p>
<p>Si vous n’êtes pas à l’origine de cette demande, vous pouvez ignorer ce message : votre compte n’a pas été modifié.</p>
HTML;

    $bodyEn = <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">You already have an account</h2>
<p>Hello,</p>
<p>Someone just tried to register with <strong>{$email}</strong>, but a CampusDrive account already exists for this address.</p>
<p>If it was you, simply sign in. If you forgot your password, use "Forgot password" on the sign-in page.</p>
<p>Did you receive an invitation to join a promotion? Open the link of the invitation email again and sign in: you can join it with your current account.</p>
<p style="text-align:center;margin:28px 0;"><a href="{$loginLink}" style="background-color:#0d6efd;color:#ffffff;padding:12px 24px;border-radius:6px;text-decoration:none;display:inline-block;">Sign in</a></p>
<p>If you did not make this request, you can ignore this message: your account has not been changed.</p>
HTML;

    return [
        'subject' => $subject,
        'body' => renderEmailLayout($bodyFr, $bodyEn),
    ];
}
