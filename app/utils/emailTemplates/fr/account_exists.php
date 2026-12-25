<?php
/**
 * Someone tried to register with an address that already has an account. The register page answers as for a new
 * account, so as not to reveal it: this email tells the owner.
 *
 * @var string $email
 * @var string $link sign-in page
 */

return [
    'subject' => 'Vous avez déjà un compte CampusDrive',
    'content' => <<<HTML
<h2 style="margin-top:0;color:#0d6efd;">Vous avez déjà un compte</h2>
<p>Bonjour,</p>
<p>Une inscription vient d’être demandée avec l’adresse <strong>{$email}</strong>, mais un compte CampusDrive existe déjà pour cette adresse.</p>
<p>Si c’était vous, connectez-vous simplement. En cas d’oubli de votre mot de passe, utilisez « Mot de passe oublié » sur la page de connexion.</p>
<p>Vous avez reçu une invitation à rejoindre une promotion ? Ouvrez de nouveau le lien de l’e-mail d’invitation et connectez-vous : vous pourrez la rejoindre avec votre compte actuel.</p>
<p style="text-align:center;margin:28px 0;"><a href="{$link}" style="background-color:#0d6efd;color:#ffffff;padding:12px 24px;border-radius:6px;text-decoration:none;display:inline-block;">Se connecter</a></p>
<p>Si vous n’êtes pas à l’origine de cette demande, vous pouvez ignorer ce message : votre compte n’a pas été modifié.</p>
HTML,
];
