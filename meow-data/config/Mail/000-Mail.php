<?php
/**
 * 000-Mail.php - Mailer and MailBox configuration (merged into Config::$data['Mail'])
 *
 * Mailer section: transport mode (smtp / sendmail / mail), host, port,
 * credentials, encryption, and async. When async is true, Mailer::send() queues
 * mail.send via QueueDispatcher::fireAndForget instead of talking to SMTP in the
 * request. MailBox section: default IMAP account, host, protocol, encryption,
 * timeout, and Webklex PHPIMAP fetch options for inbound mail.
 * 
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2
 */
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
