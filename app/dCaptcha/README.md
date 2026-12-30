# dCaptcha
## Description
A free and open-source captcha generator for PHP.

- Random uppercase letters, each one rotated and shifted
- Answers accepted in upper or lower case
- Each captcha can be checked only once and expires after 5 minutes
## Requirements
- PHP 8.0 or later
- The GD extension, with FreeType and JPEG support
## Installation
1. Download the latest release from the releases page.
2. Extract the files to your project directory. Keep the `assets` folder next to `captcha.php`.
3. Include the `captcha.php` file in your project, before any output: it starts the session if none is active.
4. Adapt the code to your needs.
## Usage
Display a captcha, for example in a `captcha-image.php` file used as the `src` of an `<img>` tag:
```php
<?php
include 'captcha.php';

header('Content-Type: image/jpeg');
(new Captcha())->generateCaptcha(6);
```
Check the answer when the form is submitted:
```php
<?php
include 'captcha.php';

if ((new Captcha())->checkCaptcha($_POST['captcha'] ?? null)) {
    // correct answer
} else {
    // wrong, expired or already used: display a new captcha
}
```
`generateCaptcha()` takes the number of letters, from 4 to 10 (4 by default). Any other value throws an `InvalidArgumentException`. Set it in your code, never from user input.

The letters D, O, Q and U are not used, because they are hard to tell apart from other characters in the Destroy font. The alphabet, rotation, spacing and lifetime can be changed with the constants at the top of the `Captcha` class.
## Example
See the `example.php` file for an example of how to use the captcha generator.
## Security
- dCaptcha stops simple bots, but a program written specifically for it can read the images. For sensitive forms, use a dedicated service such as Turnstile or hCaptcha.
- Limit the number of attempts per IP address in your application: dCaptcha does not do it.
- If your application starts the session itself, enable the `HttpOnly`, `SameSite` and `Secure` cookie options there. dCaptcha only sets them when it starts the session.
## License
Inspired by [PrimeFX's captcha](https://www.primfx.com/tuto-php-creer-captcha-438/)
Destroy font by [Typografski](https://www.dafont.com/typografski.d519)