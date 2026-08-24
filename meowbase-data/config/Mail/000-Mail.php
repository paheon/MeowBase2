<?php
return [
    "Mailer" => [
        'mode' => 'smtp',
        'host' => 'smtp.example.com',
        'port' => 587,
        'username' => 'user',
        'password' => 'pass',
        'encryption' => 'tls',
        'async' => false,
    ],
    "MailBox" => [
        'default' => 'default',
        'account' => 'default',
        'autoConnect' => false,
        'exceptions' => false,
        'host' => 'imap.example.com',
        'port' => 993,
        'protocol' => 'imap',
        'encryption' => 'ssl',
        'validate_cert' => true,
        'username' => 'user@example.com',
        'password' => '',
        'timeout' => 30,
        'options' => [
            'fetch' => \Webklex\PHPIMAP\IMAP::FT_PEEK,
            'debug' => false,
        ],
    ],
];
