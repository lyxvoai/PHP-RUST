<?php

declare(strict_types=1);

return [
    // The user model (php lyxvo make:auth creates App\Models\User).
    'model' => 'App\\Models\\User',
    // Column used to sign in.
    'login' => 'email',
    // Where browsers go when a page needs sign-in ('' answers 401 instead).
    'login_path' => '/login',
    // Sign-in attempts per login name and IP, per window.
    'max_attempts' => 5,
    'decay_seconds' => 60,
];
