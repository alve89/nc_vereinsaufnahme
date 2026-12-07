<?php

declare(strict_types=1);

return [
    'routes' => [
        ['name' => 'settings#save', 'url' => '/settings', 'verb' => 'POST'],
        ['name' => 'settings#save_access', 'url' => '/settings/access', 'verb' => 'POST'],
        ['name' => 'settings#save_operation', 'url' => '/settings/operation', 'verb' => 'POST'],
        ['name' => 'settings#save_retention', 'url' => '/settings/retention', 'verb' => 'POST'],
        ['name' => 'settings#delete_test_data', 'url' => '/settings/test-data/delete', 'verb' => 'POST'],
        [
            'name' => 'page#detail',
            'url' => '/applications/{id}',
            'verb' => 'GET',
        ],
        [
            'name' => 'voting#vote',
            'url' => '/applications/{id}/vote',
            'verb' => 'POST',
        ],
        [
            'name' => 'management#delete',
            'url' => '/applications/{id}/delete',
            'verb' => 'POST',
        ],
        [
            'name' => 'management#reset_error',
            'url' => '/applications/{id}/reset-error',
            'verb' => 'POST',
        ],
        [
            'name' => 'management#resend_invitation',
            'url' => '/applications/{id}/resend-invitation',
            'verb' => 'POST',
        ],
        [
            'name' => 'management#start_admission',
            'url' => '/applications/{id}/start-admission',
            'verb' => 'POST',
        ],
        [
            'name' => 'page#index',
            'url' => '/',
            'verb' => 'GET',
        ],
        [
            'name' => 'page#application',
            'url' => '/antrag',
            'verb' => 'GET',
        ],
        [
            'name' => 'application#submit',
            'url' => '/antrag',
            'verb' => 'POST',
        ],
        [
            'name' => 'password_setup#show',
            'url' => '/passwort',
            'verb' => 'GET',
        ],
        [
            'name' => 'password_setup#set',
            'url' => '/passwort',
            'verb' => 'POST',
        ],
        [
            'name' => 'verification#show',
            'url' => '/verify',
            'verb' => 'GET',
        ],
        [
            'name' => 'verification#confirm',
            'url' => '/verify',
            'verb' => 'POST',
        ],
    ],
];
