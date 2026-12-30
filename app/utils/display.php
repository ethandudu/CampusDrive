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

const DEFAULT_TIME_ZONE = 'Europe/Paris';

/** The time zone dates are shown in: a setting of the account (users.time_zone), copied to the session at sign-in. */
function displayTimeZone(): string
{
    $timeZone = $_SESSION['time_zone'] ?? null;

    return in_array($timeZone, DateTimeZone::listIdentifiers(), true) ? $timeZone : DEFAULT_TIME_ZONE;
}

/** Formats a date from the database, stored in UTC, in the time zone of the account. */
function displayDate(string $utcDate, string $format = 'd/m/Y H:i'): string
{
    return (new DateTimeImmutable($utcDate, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone(displayTimeZone()))
        ->format($format);
}
