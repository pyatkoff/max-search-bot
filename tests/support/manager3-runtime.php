<?php
declare(strict_types=1);
// Only copied into the temporary HTTP fixture. Never resolve a real account.
if (PHP_SAPI !== 'cli-server' || $_SERVER['REMOTE_ADDR'] !== '127.0.0.1'
    || ini_get('open_basedir') !== __DIR__ || !getenv('PIN')) exit;
require __DIR__.'/Runtime.php';
if (class_exists('ManagerHttp', false) || class_exists('ConversationDb', false)
    || class_exists('Manager3ReadApp', false) || is_file(__DIR__.'/Sync.php')) exit;
Manager3Runtime::servePrivate(__DIR__.'/bundle', getenv('PIN'), __DIR__.'/private.sqlite');
