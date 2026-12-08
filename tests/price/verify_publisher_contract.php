<?php
declare(strict_types=1);

// Run this trusted fixture against a disposable APP candidate checkout in CI.
// Provider calls use the injected callback. The database exists only in memory.
if (PHP_SAPI !== 'cli' || count($argv) !== 2 || ($app = realpath($argv[1])) === false || !is_dir($app)) {
    exit(2);
}

function priceFixtureAssert(bool $condition, string $name): void
{
    if (!$condition) {
        throw new RuntimeException($name);
    }
}

function priceFixtureDatabase(string $app): PDO
{
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA foreign_keys=ON');
    $db->exec("CREATE TABLE projects (id INTEGER PRIMARY KEY, project_key TEXT UNIQUE, display_name TEXT, is_active INTEGER);
        CREATE TABLE conversation_sources (id INTEGER PRIMARY KEY, project_id INTEGER, source_key TEXT, display_name TEXT,
            channel TEXT, is_active INTEGER, handling_mode TEXT, FOREIGN KEY (project_id) REFERENCES projects(id));
        CREATE TABLE conversations (id INTEGER PRIMARY KEY);
        INSERT INTO projects VALUES (1,'anytour','Fixture',1);
        INSERT INTO conversation_sources VALUES (1,1,'max_anytour_msk1','MAX','max',1,'manager'),
            (2,1,'tg_anytour_msk','Telegram','telegram',1,'ask');");

    // Keep the real migration structure and translate only MySQL storage syntax,
    // as in tests/fixtures/channel_post_registry_fixture.php.
    foreach (['033_channel_post_context.sql', '036_channel_post_member_delivery.sql', '040_channel_post_reconciliation.sql'] as $migration) {
        $sql = file_get_contents($app . '/migrations/' . $migration);
        priceFixtureAssert(is_string($sql) && $sql !== '', 'required_migration_missing');
        $sql = str_replace("TIMESTAMPDIFF(MICROSECOND,'1970-01-01 00:00:00',UTC_TIMESTAMP(3)) DIV 1000", '0', $sql);
        $sql = preg_replace(
            ['/^--.*$/m', '/\bid BIGINT UNSIGNED NOT NULL AUTO_INCREMENT\b/', '/^\s*PRIMARY KEY \(id\),?\s*$/m',
                '/^\s*KEY [a-zA-Z0-9_]+ \([^\n]+\),?\s*$/m', '/UNIQUE KEY [a-zA-Z0-9_]+/',
                '/ CHARACTER SET [a-zA-Z0-9_]+ COLLATE [a-zA-Z0-9_]+/', '/ UNSIGNED/',
                '/\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;/'],
            ['', 'id INTEGER PRIMARY KEY AUTOINCREMENT', '', '', 'UNIQUE', '', '', ');'],
            $sql
        );
        $db->exec($sql);
    }
    return $db;
}

function priceFixtureNativePost(string $platform, string $channel, string $mid): array
{
    $caption = "  Тестовый отель\nЦена за двоих 150 000 ₽  ";
    if ($platform === 'max') {
        return [
            'recipient' => ['chat_id' => (int)$channel, 'chat_type' => 'channel'],
            'timestamp' => 1791972294000,
            'url' => "https://max.ru/c/$channel/$mid",
            'body' => ['mid' => $mid, 'text' => $caption,
                'markup' => [['type' => 'strong', 'from' => 2, 'length' => 7]],
                'attachments' => [['type' => 'image', 'payload' => ['photo_id' => 901, 'token' => 'fixture-token']]]],
        ];
    }
    return [
        'chat' => ['id' => (int)$channel, 'type' => 'channel', 'username' => 'any_toour'],
        'message_id' => (int)$mid, 'date' => 1791972294, 'caption' => $caption,
        'caption_entities' => [['type' => 'bold', 'offset' => 2, 'length' => 7]],
        'photo' => [
            ['file_id' => 'small', 'file_unique_id' => 'stable-small', 'width' => 90, 'height' => 90],
            ['file_id' => 'large', 'file_unique_id' => 'stable-large', 'width' => 900, 'height' => 900],
        ],
    ];
}

function priceFixtureSnapshot(string $platform, array $message): array
{
    return $platform === 'max' ? ChannelPostIncomingAdapter::maxSnapshot($message) : ChannelPostIncomingAdapter::telegramSnapshot($message);
}

function priceFixtureProvider(
    string $platform, string $bot, string $channel, string $mid, string $label, string $url,
    array &$native, array &$writes, bool $loseWrite
): ChannelPostButtonTransport {
    return new ChannelPostButtonTransport(static function (string $kind, string $method, string $path, array $query, ?array $body)
        use ($platform, $bot, $channel, $mid, $label, $url, &$native, &$writes, $loseWrite): array {
        $ok = static fn(array $data): array => ['http' => 200, 'data' => $data, 'transport_error' => false];
        $tgOk = static fn(array $data): array => $ok(['ok' => true, 'result' => $data]);
        $identity = ['is_bot' => true, 'username' => $bot, 'user_id' => 42, 'id' => 42];
        priceFixtureAssert($kind === $platform, 'native_platform_changed');
        if ($platform === 'max') {
            if ($method === 'GET' && $path === '/me') return $ok($identity);
            if ($method === 'GET' && $path === "/chats/$channel/members/me") {
                return $ok($identity + ['is_admin' => true, 'permissions' => ['read_all_messages', 'edit']]);
            }
            if ($method === 'GET' && $path === "/chats/$channel") return $ok(['chat_id' => $channel, 'type' => 'channel']);
            if ($method === 'GET' && $path === "/messages/$mid") return $ok($native);
            $writes[] = [$method, $path, $query, $body];
            priceFixtureAssert($method === 'PUT' && $path === '/messages' && $query === ['message_id' => $mid]
                && ($body['attachments'] ?? []) === [
                    ['type' => 'image', 'payload' => ['token' => 'fixture-token']],
                    ['type' => 'inline_keyboard', 'payload' => ['buttons' => [[['type' => 'link', 'text' => $label, 'url' => $url]]]]],
                ], 'max_edit_request_changed');
            if (!$loseWrite) {
                $native['body']['attachments'][] = $body['attachments'][1];
                return $ok(['success' => true]);
            }
        } else {
            priceFixtureAssert($method === 'POST' && $query === [], 'telegram_transport_shape_changed');
            if ($path === 'getMe') return $tgOk($identity);
            if ($path === 'getChatMember' && $body === ['chat_id' => $channel, 'user_id' => 42]) {
                return $tgOk(['user' => $identity, 'status' => 'administrator', 'can_edit_messages' => true]);
            }
            if ($path === 'getChat' && $body === ['chat_id' => $channel]) return $tgOk(['id' => $channel, 'type' => 'channel']);
            $writes[] = [$method, $path, $query, $body];
            priceFixtureAssert($path === 'editMessageReplyMarkup' && $body === ['chat_id' => $channel, 'message_id' => $mid,
                'reply_markup' => ['inline_keyboard' => [[['text' => $label, 'url' => $url]]]]], 'telegram_edit_request_changed');
            if (!$loseWrite) {
                $native['reply_markup'] = $body['reply_markup'];
                return $tgOk($native);
            }
        }
        return ['http' => 0, 'data' => null, 'transport_error' => true];
    });
}

try {
    require $app . '/services/ChannelPostAdminService.php';
    require $app . '/services/ChannelPostEntryService.php';
    require $app . '/services/MaxTransport.php';

    $db = priceFixtureDatabase($app);
    (new ReflectionProperty(ConversationDb::class, 'pdo'))->setValue(null, $db);
    $registry = new ChannelPostRegistryService($db);
    $routes = [
        'max' => ['id9704048781_1_bot', '-80492244209683', 'max_anytour_msk1', 'PriceFixture1', 'PriceFixture2', 'https://max.ru/'],
        'telegram' => ['anyru_bot', '-1002262666616', 'tg_anytour_msk', '601', '602', 'https://t.me/'],
    ];
    $label = '✈️ Узнать стоимость тура';
    foreach ($routes as $platform => [$bot, $channel, $source, $mid, $unknownMid, $baseUrl]) {
        $botUrl = $baseUrl . $bot;
        priceFixtureAssert(ChannelPostRuntime::identity($platform) === [
            'project_key' => 'anytour', 'platform' => $platform, 'bot_key' => $bot, 'bot_url' => $botUrl,
        ], 'configured_bot_identity_changed');
        $settings = ['project_key' => 'anytour', 'platform' => $platform, 'bot_key' => $bot,
            'channel_id' => $channel, 'source_key' => $source, 'display_name' => 'Fixture', 'bot_url' => $botUrl,
            'button_text' => $label];
        $registry->configureChannel($settings);
        $configured = $registry->configureChannel($settings + ['expected_version' => 1, 'is_enabled' => true]);
        priceFixtureAssert((int)$configured['config_version'] === 2, 'configured_channel_version_changed');

        $native = priceFixtureNativePost($platform, $channel, $mid);
        $snapshot = priceFixtureSnapshot($platform, $native);
        $photoKey = $platform === 'max' ? 'photo_id' : 'file_unique_id';
        $photo = $platform === 'max' ? '901' : 'stable-large';
        $postUrl = $platform === 'max' ? "https://max.ru/c/$channel/$mid" : "https://t.me/any_toour/$mid";
        priceFixtureAssert($snapshot['metadata']['capability'] === 'supported' && $snapshot['post_url'] === $postUrl
            && count($snapshot['attachments']) === 1 && $snapshot['attachments'][0][$photoKey] === $photo,
            'native_photo_or_post_identity_changed');
        $snapshot['metadata']['source_event_id'] = 'fixture-initial';
        $first = $registry->registerPublication('anytour', $platform, $bot, $channel, $mid, $snapshot);
        $id = $first['publication_id'];
        $version = $first['version_id'];
        $token = $first['start_payload'];
        $url = $botUrl . '?start=' . rawurlencode($token);
        priceFixtureAssert($first['source_key'] === $source && ChannelPostButtonTransport::buttonUrl($first) === $url,
            'publication_source_or_button_url_changed');
        $writes = [];
        $transport = priceFixtureProvider($platform, $bot, $channel, $mid, $label, $url, $native, $writes, false);
        $writer = new ChannelPostAutomationService($registry, $transport);
        priceFixtureAssert($transport->verifyChannel($configured)['state'] === 'ready' && $writes === [], 'channel_preflight_changed');
        $result = $writer->processPublication('anytour', $platform, $bot, $id, $version);
        $readback = priceFixtureSnapshot($platform, $native);
        priceFixtureAssert($result['state'] === 'sent' && count($writes) === 1
            && ($result['receipt']['content_preserved'] ?? false) === true && ($result['receipt']['button_verified'] ?? false) === true
            && $readback['text'] === $snapshot['text'] && $readback['attachments'][0][$photoKey] === $photo
            && ChannelPostIncomingAdapter::containsOnlyButton($readback, $url, $label), 'first_native_edit_not_verified');

        $readback['text'] = str_replace('150 000', '151 000', $readback['text']);
        $readback['metadata']['source_event_id'] = 'fixture-price-edit';
        $readback['metadata']['observation_kind'] = 'authorized_admin_content_edit';
        $readback['metadata']['reviewed_max_hotel_dates_button'] = true;
        $next = $registry->registerPublication('anytour', $platform, $bot, $channel, $mid, $readback);
        $resolved = ChannelPostEntryService::resolve($platform, $token, $registry);
        priceFixtureAssert($id === $next['publication_id'] && $version !== $next['version_id'] && $token === $next['start_payload']
            && $resolved['version_id'] === $next['version_id'] && $resolved['source_key'] === $source
            && $resolved['snapshot']['text'] === $readback['text'] && ($next['publication_button_text'] ?? $label) === $label
            && $registry->versionForPublication($id, $version)['snapshot']['text'] === $snapshot['text'],
            'price_successor_or_ordinary_cta_changed');
        $replay = $registry->registerPublication('anytour', $platform, $bot, $channel, $mid, $snapshot);
        $stale = $writer->processPublication('anytour', $platform, $bot, $id, $version);
        priceFixtureAssert($replay['version_id'] === $next['version_id'] && $stale['reason'] === 'target_publication_changed'
            && count($writes) === 1, 'old_version_replay_allowed');

        $unknown = priceFixtureNativePost($platform, $channel, $unknownMid);
        $post = $registry->registerPublication('anytour', $platform, $bot, $channel, $unknownMid, priceFixtureSnapshot($platform, $unknown));
        $writes = [];
        $transport = priceFixtureProvider($platform, $bot, $channel, $unknownMid, $label,
            ChannelPostButtonTransport::buttonUrl($post), $unknown, $writes, true);
        $writer = new ChannelPostAutomationService($registry, $transport);
        $result = $writer->processPublication('anytour', $platform, $bot, $post['publication_id'], $post['version_id']);
        priceFixtureAssert($result['state'] === 'unknown' && count($writes) === 1
            && $registry->publication($post['publication_id'])['write_attempts'] === 1
            && $registry->claimPublication($post['publication_id'], $post['version_id']) === null, 'unknown_write_reopened');
        $retry = $writer->processPublication('anytour', $platform, $bot, $post['publication_id'], $post['version_id']);
        priceFixtureAssert($retry['state'] === 'unknown' && count($writes) === 1, 'unknown_write_retried');
    }

    // The reviewed MAX media route can coexist with an ordinary PRICE caption.
    // Seed an already approved snapshot in SQLite. The native MySQL fixtures own
    // the test of how it is authorized and registered under the MID lock.
    if (defined('ChannelPostRegistryService::REVIEWED_MAX_HOTEL_DATES_CTA')) {
        [$bot, , $source, , , $baseUrl] = $routes['max'];
        $reviewedChannel = '-68765999669267';
        $mid = 'mid.ffffc1752b045fed01234567890abcaa';
        $reviewed = ['project_key' => 'anytour', 'platform' => 'max', 'bot_key' => $bot,
            'channel_id' => $reviewedChannel, 'source_key' => $source, 'display_name' => 'Separate MAX fixture',
            'bot_url' => $baseUrl . $bot, 'button_text' => $label];
        $registry->configureChannel($reviewed);
        $registry->configureChannel($reviewed + ['expected_version' => 1, 'is_enabled' => true]);
        $snapshot = priceFixtureSnapshot('max', priceFixtureNativePost('max', $reviewedChannel, $mid));
        $snapshot['metadata']['reviewed_max_hotel_dates_button'] = true;
        $post = $registry->registerPublication('anytour', 'max', $bot, $reviewedChannel, $mid, $snapshot);
        priceFixtureAssert(!isset($post['publication_button_text']), 'unapproved_max_cta_accepted');
        $snapshot['metadata']['observation_kind'] = 'authorized_admin_media_button';
        $db->prepare('UPDATE post_versions SET snapshot_json=? WHERE id=?')
            ->execute([json_encode($snapshot, JSON_THROW_ON_ERROR), $post['version_id']]);
        $scoped = $registry->publication($post['publication_id']);
        priceFixtureAssert(ChannelPostButtonTransport::buttonLabel($scoped) === 'Рассчитать на мои даты'
            && $scoped['channel']['button_text'] === $label, 'reviewed_max_cta_scope_changed');
    }

    // The ordinary MAX caption call passes seven parameters. Retry-After in #1797
    // is optional for this caller. Exercise the real transport separately in the TLS suite.
    $request = new ReflectionMethod(MaxTransport::class, 'request');
    priceFixtureAssert($request->isStatic() && $request->getNumberOfRequiredParameters() <= 7
        && $request->getNumberOfParameters() >= 7, 'max_caption_transport_interface_changed');

    $allowed = [
        'project.php', 'integrations/ChannelPostApiTransport.php', 'integrations/ChannelPostIncomingAdapter.php',
        'services/ChannelPostAdminService.php', 'services/ChannelPostAutomationService.php',
        'services/ChannelPostButtonTransport.php', 'services/ChannelPostEntryService.php',
        'services/ChannelPostMemberDeliveryService.php', 'services/ChannelPostReconciliationState.php',
        'services/ChannelPostRegistryService.php', 'services/ChannelPostRuntime.php', 'services/ChannelPostTelegramAlbum.php',
        'services/ChildAgeValueContract.php', 'services/ConversationDb.php', 'services/ConversationRecordClock.php',
        'services/DiagnosticLogger.php', 'services/LegacyActionClassifier.php', 'services/MaxTlsConfig.php',
        'services/MaxTransport.php', 'services/ProjectConfig.php', 'services/ProjectConfiguration.php',
        'services/TourSearchHandoffService.php',
    ];
    foreach (get_included_files() as $included) {
        priceFixtureAssert($included === __FILE__ || (str_starts_with($included, $app . '/')
            && in_array(substr($included, strlen($app) + 1), $allowed, true)), 'unexpected_php_dependency');
    }
    echo "PRICE_PUBLISHER_CONTRACT_OK\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'PRICE_PUBLISHER_CONTRACT_V1_FAILED ' . $error->getMessage() . "\n");
    exit(1);
}
