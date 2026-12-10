function removeDeletedTelegramOffers(string $raw): void
{
    $editor = $timer = null;
    $renamed = [];
    $dir = OPS . '/telegram-removed-posts-1820-1834-feed-cleanup-v1';
    try {
        appCheck();
        need(hash_equals('0a1aa288dec091ed07c91f03eb053440e5ad8c304a5241f8730f8b684e791b95', hash('sha256', $raw)), 'approved_manifest_changed');
        $plan = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        need(count($plan['remove']) === 15 && array_values($plan['remove']) === array_map(
            static fn(int $id): string => 'https://t.me/anytour/' . $id, range(1820, 1834)), 'remove_scope_changed');
        $timer = acquire('/var/www/anytoour/data/hotel-price-monitor/timer.lock', LOCK_SH);
        $editor = acquire(OPS . '/monitor-price-after-collection-v1.jsonl', LOCK_EX);
        $paths = $before = $after = [];
        foreach (['telegram', 'max', 'all'] as $name) {
            $path = APP . '/feed/hotel-posts-' . $name . '.xml';
            $paths[$name] = $path;
            need(realpath($path) === $path && !is_link($path) && is_file($path), 'feed_file_identity_changed');
            $before[$name] = $after[$name] = bytes($path);
            need(hash('sha256', $before[$name]) === $plan['preimages'][$name], 'feed_preimage_changed');
        }
        foreach ($plan['remove'] as $id => $url) {
            need(preg_match('/\Atg_[1-9][0-9]*\z/D', $id) === 1, 'invalid_offer_id');
            foreach (['telegram', 'all'] as $name) {
                $pattern = '~^      <offer id="' . preg_quote($id, '~') . '">(?:(?!</offer>).)*</offer>\r?\n~ms';
                need(preg_match($pattern, $after[$name], $match) === 1
                    && str_contains($match[0], '<url>' . $url . '</url>'), 'offer_route_changed');
                $after[$name] = preg_replace($pattern, '', $after[$name], -1, $count);
                need($count === 1, 'offer_removal_not_unique');
            }
        }
        foreach ($after as $name => $new) {
            need(hash('sha256', $new) === $plan['postimages'][$name], 'postimage_not_exact_prior_baseline');
        }
        need(realpath(OPS) === OPS && !is_link($dir) && !file_exists($dir) && mkdir($dir, 0700), 'cleanup_attempt_exists_reconcile_first');
        $names = ['telegram', 'all'];
        foreach ($names as $name) {
            $mode = fileperms($paths[$name]) & 0777;
            need(stat($dir)['dev'] === stat($paths[$name])['dev'], 'staging_not_same_filesystem');
            appendText($dir . '/' . $name . '.before.xml', $before[$name]);
            appendText($dir . '/' . $name . '.next.xml', $after[$name]);
            need(chmod($dir . '/' . $name . '.next.xml', $mode)
                && chmod($dir . '/' . $name . '.before.xml', $mode), 'stage_mode_failed');
        }
        appendText($dir . '/intent.json', $raw);
        appCheck();
        foreach ($paths as $name => $path) need(bytes($path) === $before[$name], 'feed_changed_before_commit');
        foreach ($names as $name) {
            need(rename($dir . '/' . $name . '.next.xml', $paths[$name]), 'feed_commit_failed');
            $renamed[] = $name;
        }
        foreach ($paths as $name => $path) need(hash_file('sha256', $path) === $plan['postimages'][$name], 'disk_readback_failed');
        $result = ['ok' => true, 'removed' => array_keys($plan['remove']), 'files_written' => 2,
            'provider_writes' => 0, 'files_sha256' => $plan['postimages']];
        $receipt = json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        appendText($dir . '/receipt.json', $receipt);
        echo $receipt;
    } catch (Throwable $e) {
        $restored = true;
        foreach (array_reverse($renamed) as $name) {
            $path = $paths[$name];
            $restored = hash_file('sha256', $path) === $plan['postimages'][$name]
                && rename($dir . '/' . $name . '.before.xml', $path)
                && hash_file('sha256', $path) === $plan['preimages'][$name] && $restored;
        }
        $reason = $e instanceof RuntimeException && preg_match('/\A[a-z_]{1,100}\z/D', $e->getMessage()) === 1
            ? $e->getMessage() : 'unexpected_error';
        echo json_encode(['ok' => false, 'reason' => $reason, 'renamed' => $renamed, 'restored' => $restored]) . "\n";
        exit(2);
    } finally {
        if (is_resource($editor)) fclose($editor);
        if (is_resource($timer)) fclose($timer);
    }
}
