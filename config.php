<?php

declare(strict_types=1);

/*
 * MarkSurvey defaults. Edit this file, or put only the values you change into config.local.php:
 * it has the same structure, overrides this file and is ignored by git, so it is the right place for passwords.
 */
return [
    // Language to look for when the address has no ?lang=
    'default_locale' => 'en',

    // Survey opened at the root address. An empty string shows "not found" instead.
    'default_survey' => 'demo',

    // Database: sqlite | pgsql | mysql (also MariaDB). See config.pgsql.example.php and config.mysql.example.php.
    'db' => [
        'driver' => 'sqlite',
        'dsn' => 'sqlite:' . __DIR__ . '/data/survey.sqlite',
        'user' => null,
        'pass' => null,
    ],

    // Database file, secret key, log and backups. Keep it outside the web root if your hosting allows it.
    'data_dir' => __DIR__ . '/data',

    // Save answers while the visitor moves between fields.
    'autosave' => true,
    // true: send nothing to the server until the consent checkbox is ticked. Ask your lawyer which one you need.
    'autosave_requires_consent' => false,

    // A new submission with the same email replaces the earlier one. Email ownership is not verified, so anyone
    // who knows the address can replace that response. false: match only by the private token in the browser.
    'match_by_email' => true,

    // Cleaning of incoming text. A second layer only: output is always escaped and SQL values are always bound.
    'sanitize' => [
        // Replace < and > with [ and ], so an answer can never look like an HTML tag.
        'angle_brackets' => true,
        // Remove everything that looks like a tag. Off: it also eats normal text such as "price <100 and >50".
        'strip_tags' => false,
        // Replace ' with ". Off: it damages names and words such as O'Brien or don't and adds no protection.
        'quotes_to_double' => false,
        // Remove invisible control and text-direction characters used to disguise content.
        'strip_control_chars' => true,
        // Store visually identical letters the same way (Unicode NFC), so search and comparison work.
        'normalize_unicode' => true,
    ],

    // Lengths are counted in characters, not bytes.
    'limits' => [
        'text' => 255,
        'textarea' => 1500,
        'links' => 10,
        'body_bytes' => 262144,
    ],

    // Requests allowed per visitor address in each window (seconds).
    'rate_limit' => [
        'autosave' => ['max' => 120, 'window' => 600],
        'submit' => ['max' => 10, 'window' => 600],
    ],

    // Addresses of your own reverse proxies. X-Forwarded-For is ignored unless the request comes from one of them.
    'trusted_proxies' => [],

    // Local IP address for connections to SMTP and Telegram, if the server has several (IPv4 or IPv6).
    // An empty string lets the system choose. PHP mail() is not affected: the hosting's mail server sends those.
    'outgoing_ip' => '',

    'form' => [
        // Button under the form that clears the answers in the browser. Useful on shared computers.
        'clear_button' => true,
        // "Edit my answers" on the thank-you page. Hiding it does not forbid changes: a visitor who opens
        // the form again in the same browser can still send new answers.
        'edit_link' => true,
    ],

    // Visitor counters such as Google Analytics, on every page. Examples and privacy notes: docs/OPERATIONS.md.
    'analytics' => [
        // The code exactly as the service gives it, with its <script> tags. An empty string turns counters off.
        'code' => '',
        // Addresses the counter may use, such as 'https://www.googletagmanager.com'. All others are blocked.
        'hosts' => [],
    ],

    // How long an open form stays valid, in seconds.
    'csrf_ttl' => 86400,

    'notify' => [
        // Command-line PHP for background sending. An empty string means automatic detection.
        'php_cli' => '',
        'email' => [
            // An empty "to" turns email off.
            'to' => '',
            // Use an address on the site's own domain, otherwise messages are likely to be rejected.
            'from' => '',
            'include_answers' => true,
            // An empty host means PHP mail(). When SMTP fails, mail() is used as well.
            'smtp' => [
                'host' => '',
                'port' => 587,
                'encryption' => 'tls', // tls (STARTTLS) | ssl | none
                'user' => '',
                'pass' => '',
                'timeout' => 10,
            ],
        ],
        'telegram' => [
            // An empty token turns Telegram off.
            'bot_token' => '',
            'chat_id' => '',
            // Off by default: Telegram is a third-party service and answers contain personal data.
            'include_answers' => false,
        ],
    ],

    // Days to keep files made by bin/backup.php.
    'backup_keep_days' => 14,

    // Chrome origin trial token for WebMCP. Not needed in browsers that support WebMCP natively.
    'webmcp_origin_trial_token' => '',
];
