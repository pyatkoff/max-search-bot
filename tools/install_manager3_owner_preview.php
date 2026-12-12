<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__).'/services/Manager3PreviewAccess.php';

/** Single owner-approved bootstrap. The HTTP entry point remains a read-only ACL consumer. */
final class Manager3OwnerGrant
{
    private const BASE = '6efa6b8e9a3a93f766fa37c5c26410a330aa961c';

    public static function publish(string $app, array $manager, callable $source): bool
    {
        $raw = $manager['id'] ?? null;
        $id = (int)$raw;
        if ((!is_int($raw) && !is_string($raw)) || $id < 1 || (string)$id !== (string)$raw
            || ($manager['login'] ?? null) !== 'Manager' || ($manager['role'] ?? null) !== 'admin'
            || (int)($manager['is_active'] ?? 0) !== 1
            || !in_array('anytour', array_column($manager['projects'] ?? [], 'project_key'), true)) return false;

        $dir = dirname($app).'/max-search-bot-private-logs';
        $file = $dir.'/manager3-preview-allowlist.json';
        $used = $dir.'/.manager3-owner-20261212.used';
        $safe = static function () use ($dir, $file, $source): bool {
            clearstatcache(true);
            return realpath($dir) === $dir && is_dir($dir) && !is_link($file)
                && !file_exists($file) && $source();
        };
        if (!$safe()) return false;
        $payload = json_encode(['schema'=>'anytour.manager3-preview.v1','manager_ids'=>[$id]], JSON_THROW_ON_ERROR)."\n";
        $tmp = $dir.'/.m3-'.bin2hex(random_bytes(16));
        $mask = umask(0077);
        try {
            $fp = @fopen($tmp, 'xb');
            if (!$fp) return false;
            try {
                if (fwrite($fp, $payload) !== strlen($payload) || !fflush($fp) || !fsync($fp)) return false;
                fclose($fp);
                if (!$safe()) return false;
                // Consume before publication. Unknown outcomes and later revocations cannot regrant.
                $marker = @fopen($used, 'xb');
                if (!$marker) return false;
                fclose($marker);
                if (!$safe() || !@link($tmp, $file)) return false;
                clearstatcache(true);
                return !is_link($file) && file_get_contents($file) === $payload
                    && Manager3PreviewAccess::allowed($app, $manager, $id);
            } finally {
                if (is_resource($fp)) fclose($fp);
                @unlink($tmp);
            }
        } finally {
            umask($mask);
        }
    }

    public static function apply(string $sha): bool
    {
        $root = dirname(__DIR__);
        if ($root !== '/var/www/anytoour/data/www/app.anytoour.ru' || getcwd() !== $root
            || !preg_match('/^[a-f0-9]{40}$/D', $sha)) return false;
        $source = static fn(): bool => trim((string)shell_exec('git rev-list --parents -n1 HEAD')) === $sha.' '.self::BASE
            && trim((string)shell_exec('git rev-parse HEAD:tools/install_manager3_owner_preview.php'))
                === sha1('blob '.filesize(__FILE__)."\0".file_get_contents(__FILE__));
        if (!$source()) return false;
        require_once $root.'/config.php';
        require_once $root.'/services/ManagerAuthService.php';
        ProjectAccessService::initializeReadOnly();
        $pdo = ConversationDb::connection();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql' || !$pdo->beginTransaction()) return false;
        try {
            $q = $pdo->prepare('SELECT id,login FROM managers WHERE login=? FOR UPDATE');
            $q->execute(['Manager']);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) !== 1 || $rows[0]['login'] !== 'Manager') return false;
            $id = (int)$rows[0]['id'];
            if ($id < 1 || (string)$id !== (string)$rows[0]['id']) return false;
            $manager = ManagerAuthService::byId($id, true);
            return $manager && (int)$manager['id'] === $id && self::publish($root, $manager, $source);
        } finally {
            $pdo->rollBack(); // Only lock current identity and project membership. No DB writes.
        }
    }
}

if (realpath($argv[0] ?? '') === __FILE__) {
    try {
        $ok = count($argv) === 2 && Manager3OwnerGrant::apply($argv[1]);
    } catch (Throwable $ignored) { $ok = false; }
    echo $ok ? "MANAGER3_OWNER_PREVIEW=verified\n" : "MANAGER3_OWNER_PREVIEW=unconfirmed\n";
    exit($ok ? 0 : 1);
}
