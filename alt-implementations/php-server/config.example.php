<?php

// Copy this file to config.php and edit it. See README.md, step 4.

return [
    // Public address of this server, without a trailing slash.
    // It becomes part of the id of everything published here.
    'base_url' => 'https://feedback.example.com',

    // MySQL or MariaDB, as given by your host.
    'db_host' => 'localhost',
    'db_port' => 3306,
    'db_name' => 'freedback',
    'db_user' => 'freedback',
    'db_password' => '',

    // Let web pages on any other domain read and publish here.
    // Needed by the Freedback widgets, unless they are on this same domain.
    'cors_allow_all' => true,

    // How long, in seconds, clients may reuse a page of results.
    'cache_max_age' => 30,

    // Optional license for annotations that do not state their own, e.g.
    // 'https://creativecommons.org/licenses/by/4.0/'
    'default_license' => '',

    // Optional keys for a private server (README, "A private server"). When a list
    // is not empty, publishing or reading needs one of its keys:
    // 'my-app' => 'a-long-random-key',
    'app_keys' => [],
    'read_keys' => [],

    // Optional tokens for apps that publish on behalf of their users:
    // 'a-long-random-token' => ['app-id', 'user-id'],
    'oauth_tokens' => [],

    // Set a long random value to enable /check.php?key=..., then empty it again.
    'check_key' => '',
];
