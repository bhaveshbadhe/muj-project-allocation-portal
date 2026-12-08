<?php
/**
 * Email settings for "Forgot password".
 *
 * Copy this file to mail_config.php and fill in your details.
 * mail_config.php is listed in .gitignore, so the password is never committed.
 *
 * For Gmail, create an App Password (Google Account > Security > App passwords)
 * and paste it below. Do not use your normal Gmail password.
 */
return [
    'host'       => 'smtp.gmail.com',
    'port'       => 587,
    'username'   => 'your.address@gmail.com',
    'password'   => 'your-16-character-app-password',
    'from_email' => 'your.address@gmail.com',
    'from_name'  => 'MUJ Project Portal',

    // Optional: the public address of the portal, used in the reset link.
    // Leave empty to use the address the user opened the page with.
    'base_url'   => '',
];
