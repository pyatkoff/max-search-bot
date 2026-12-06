<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/services/ManagerQwenShadowLedger.php';

/**
 * One-time APP installation of the approved compare-only cohort. A prior
 * configuration or an existing ledger remains under its current owner.
 */
final class ManagerQwenShadowPilotInstaller
{
    private const APP_ROOT = '/var/www/anytoour/data/www/app.anytoour.ru';

    public static function install(string $appRoot, string $expectedSha, callable $head, callable $ready): string
    {
        if (preg_match('/\A[0-9a-f]{40}\z/D', $expectedSha) !== 1 || realpath($appRoot) !== $appRoot
            || $head($appRoot) !== $expectedSha) {
            return 'source_changed';
        }
        if (!function_exists('posix_geteuid')) return 'unavailable';
        $uid = posix_geteuid();
        $directory = dirname($appRoot, 2) . '/private/manager-qwen-shadow';
        $config = $directory . '/config.json';
        $ledger = $directory . '/ledger';
        if (!self::ownedDirectory($directory, $uid)) return 'unavailable';
        if (ManagerQwenShadowLedger::present($config)) return 'preserved';
        if (ManagerQwenShadowLedger::present($ledger) && !self::ownedDirectory($ledger, $uid)) return 'preserved';

        if ($ready($appRoot, $directory) !== true) return 'not_ready';
        if ($head($appRoot) !== $expectedSha) return 'source_changed';
        if (!self::ownedDirectory($directory, $uid)) return 'unavailable';
        if (ManagerQwenShadowLedger::present($config)) return 'preserved';

        $umask = umask(0077);
        try {
            if (!ManagerQwenShadowLedger::present($ledger) && !@mkdir($ledger, 0700)
                && !ManagerQwenShadowLedger::present($ledger)) {
                return 'unavailable';
            }
            if (!self::ownedDirectory($ledger, $uid)) return 'preserved';
            $temporary = $directory . '/.pilot-config-' . bin2hex(random_bytes(16)) . '.tmp';
            $handle = @fopen($temporary, 'xb');
            if ($handle === false) return 'unavailable';
            try {
                $bytes = ManagerQwenShadowLedger::json([
                    'enabled' => true,
                    'model_id' => 'qwen4-anytour',
                    'transport' => 'epyc_ssh',
                    'ledger_dir' => $ledger,
                    'manager_ids' => 'all',
                ]) . "\n";
                if (!ManagerQwenShadowLedger::privateFile($temporary)
                    || fwrite($handle, $bytes) !== strlen($bytes) || !fflush($handle) || !fsync($handle)) {
                    return 'unavailable';
                }
                if ($head($appRoot) !== $expectedSha) return 'source_changed';
                if (!self::ownedDirectory($directory, $uid) || !self::ownedDirectory($ledger, $uid)) {
                    return 'unavailable';
                }
                // Publish a complete file without replacing a concurrent config.
                // Until the staging link is removed the worker rejects the link count.
                if (!@link($temporary, $config)) {
                    return ManagerQwenShadowLedger::present($config) ? 'preserved' : 'unavailable';
                }
                if (!@unlink($temporary)) return 'unavailable';
                return ManagerQwenShadowLedger::privateFile($config)
                    && @file_get_contents($config, false, null, 0, strlen($bytes) + 1) === $bytes
                    ? 'enabled' : 'unavailable';
            } finally {
                fclose($handle);
                if (is_file($temporary)) @unlink($temporary);
            }
        } finally {
            umask($umask);
        }
    }

    private static function ownedDirectory(string $path, int $uid): bool
    {
        return ManagerQwenShadowLedger::privateDirectory($path) && @fileowner($path) === $uid;
    }

    private static function head(string $root): ?string
    {
        if (!function_exists('proc_open')) return null;
        $process = @proc_open(['/usr/bin/git', '-C', $root, 'rev-parse', '--verify', 'HEAD'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) return null;
        $output = stream_get_contents($pipes[1], 42);
        fclose($pipes[1]);
        $exit = proc_close($process);
        return $exit === 0 && is_string($output) && preg_match('/\A[0-9a-f]{40}\n\z/D', $output) === 1
            ? trim($output) : null;
    }

    private static function ready(string $root, string $directory): bool
    {
        require_once $root . '/services/ManagerQwenShadowService.php';
        require_once $root . '/services/ManagerQwenSshTransport.php';
        $ssh = ManagerQwenSshTransport::fromFiles($directory . '/bridge_ed25519', $directory . '/bridge_known_hosts');
        return $ssh !== null && ManagerQwenShadowService::probe(
            static fn(string $path): ?string => $ssh($path, null, 1200)
        ) === 'ready';
    }

    public static function main(array $args): void
    {
        $root = dirname(__DIR__);
        $status = 'source_changed';
        if (count($args) === 2 && $root === self::APP_ROOT) {
            try {
                $status = self::install($root, $args[1], self::head(...), self::ready(...));
            } catch (Throwable $ignored) {
                $status = 'unavailable';
            }
        }
        echo 'MANAGER_QWEN_PILOT_INSTALL=' . $status . "\n";
    }
}

if (realpath($argv[0] ?? '') === __FILE__) {
    ManagerQwenShadowPilotInstaller::main($argv);
}
