<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::routes([
    'middleware' => ['auth:sanctum', 'session.valid'],
]);

Broadcast::channel('users.{uuid}', function ($user, string $uuid) {
    return (string) $user->uuid === (string) $uuid;
}, ['guards' => ['sanctum']]);
