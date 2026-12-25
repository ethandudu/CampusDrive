<?php

/**
 * Dyslexic mode: the site in the OpenDyslexic font. Like the language, it is a setting of the account
 * (users.dyslexic_mode), copied to the session at sign-in; for a visitor it only lasts for the session.
 */
function dyslexicMode(): bool
{
    return ($_SESSION['dyslexic_mode'] ?? false) === true;
}

/** Goes last in the <head> of every page, to win over the other stylesheets. */
function displayStylesheet(): string
{
    return dyslexicMode() ? '<link href="/assets/css/dyslexic.css" rel="stylesheet">' : '';
}
