<?php

return [

    // ONB-07: platform contact info, shown in the site footer and the "Contact us" page.
    // Values come from .env. Address and working hours live in lang/{ar,en,de}/contact.php.
    'support_email' => env('CONTACT_SUPPORT_EMAIL', 'support@example.com'),
    'phone' => env('CONTACT_PHONE', '+963000000000'),

    // Social links. An empty link is left out of the API response.
    'social' => [
        'facebook' => env('CONTACT_FACEBOOK_URL'),
        'linkedin' => env('CONTACT_LINKEDIN_URL'),
        'instagram' => env('CONTACT_INSTAGRAM_URL'),
        'youtube' => env('CONTACT_YOUTUBE_URL'),
    ],

];
