<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // YouTube Data API v3, for feed sources in the "YouTube channel" format.
    'youtube' => [
        'key' => env('YOUTUBE_API_KEY'),
    ],

    // Weekly security:check (vulnerable packages, PHP updates). Mails MAIL_FROM_ADDRESS when ALERT_EMAIL is empty.
    'security_check' => [
        'mail_to' => env('ALERT_EMAIL'),
        'composer' => env('COMPOSER_PHAR', dirname(PHP_BINARY, 2).'/composer.phar'),
        'npm' => env('NPM_PATH', 'C:\\Program Files\\nodejs\\npm.cmd'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
