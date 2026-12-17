<?php
declare(strict_types=1);

/**
 * Front controller for an immutable, private runtime directory. The trusted
 * host supplies its digest and a per-request, already installed port factory.
 * Neither can be selected by a URL, a cookie, a header or the release itself.
 */
final class Manager3Runtime
{
    private const ASSETS = ['manager3.css', 'manager3.js', 'reader.css', 'reader.js'];
    private const CODE = ['Manager3ReadPortV1.php', 'Manager3ReadV1.php', 'Manager3ReadHttp.php', 'workspace.php'];

    private static function check(bool $ok): void
    {
        if (!$ok) throw new RuntimeException('invalid_manager3_runtime');
    }

    private static function read(string $path, string $digest, int $limit): string
    {
        $stat = @lstat($path);
        self::check($stat && ($stat['mode'] & 0177777) === 0100400 && $stat['nlink'] === 1
            && $stat['size'] > 0 && $stat['size'] <= $limit && realpath($path) === $path);
        $bytes = @file_get_contents($path, false, null, 0, $limit + 1);
        self::check(is_string($bytes) && strlen($bytes) === $stat['size'] && hash('sha256', $bytes) === $digest);
        return $bytes;
    }

    private static function unavailable(int $status): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo '{"ok":false,"error":"unavailable"}';
        exit;
    }

    /** Installed by a private front controller outside both sites. The ingress
     * only passes the dedicated host-only Secure/HttpOnly/SameSite cookie. */
    public static function servePrivate(string $directory, string $digest, string $database): never
    {
        self::serve($directory,$digest,static function() use ($database): Manager3ReadPortV1 {
            require_once __DIR__.'/ReadStore.php';
            $token = $_COOKIE['__Host-manager3'] ?? '';
            return new Manager3ReadStore($database, is_string($token) ? $token : '');
        });
    }

    private static function serve(string $directory, string $digest, Closure $connect): never
    {
        header_register_callback(static function(): void {
            header_remove('Set-Cookie');
            header('Cache-Control: no-store');
            header('Vary: Cookie');
            header('X-Frame-Options: DENY');
            header("Content-Security-Policy: frame-ancestors 'none'", false);
            header('X-Robots-Tag: noindex, nofollow');
            header('X-Content-Type-Options: nosniff');
            header('Referrer-Policy: no-referrer');
        });
        try {
            self::check(session_status() !== PHP_SESSION_ACTIVE && realpath($directory) === $directory
                && preg_match('/^[a-f0-9]{64}$/D', $digest) === 1);
            $manifest = json_decode(self::read($directory.'/runtime.json', $digest, 8192), true, 6, JSON_THROW_ON_ERROR);
            $names = [...self::CODE, ...self::ASSETS];
            sort($names);
            $profile = $manifest['profile'] ?? null;
            self::check($manifest['schema'] === 'anytour.manager3-runtime.v1'
                && in_array($profile, ['conditional', 'full'], true)
                && array_keys($manifest['files']) === $names
                && preg_match('/^[a-f0-9]{64}-[a-f0-9]{64}$/D', $manifest['server']) === 1);
            $uri = $_SERVER['REQUEST_URI'] ?? '';
            $method = $_SERVER['REQUEST_METHOD'] ?? '';
            $urls = [];
            foreach (self::ASSETS as $name) {
                $sha = $manifest['files'][$name];
                $urls[$name] = '/manager3/static/'.$sha.'/'.$name;
                if ($uri !== $urls[$name]) continue;
                if (!in_array($method, ['GET','HEAD'], true)) self::unavailable(405);
                $data = self::read($directory.'/'.$name, $sha, 1048576);
                header('Content-Type: '.(str_ends_with($name, '.js') ? 'text/javascript' : 'text/css').'; charset=utf-8');
                if ($method === 'GET') echo $data;
                exit;
            }
            $api = $uri === '/manager/manager3-read.php';
            if (!$api && !in_array($uri, ['/manager3/', '/manager/manager3-preview.php'], true)) self::unavailable(404);
            if (!$api && !in_array($method, ['GET','HEAD'], true)) self::unavailable(405);
            if ($uri === '/manager3/') {
                header('Location: /manager/manager3-preview.php', true, 302);
                exit;
            }
            // Verify every executable before loading the first one. Deployment
            // must mount the directory read-only at a unique immutable path.
            foreach (self::CODE as $name) self::read($directory.'/'.$name, $manifest['files'][$name], 1048576);
            require_once $directory.'/Manager3ReadPortV1.php';
            require_once $directory.'/Manager3ReadHttp.php';
            self::check(Manager3ReadPortV1::VERSION === Manager3ReadV1::VERSION);
            $host = new class($connect, $profile) implements Manager3ReadHostV1 {
                public function __construct(private readonly Closure $factory, private readonly string $profile) {}
                public function connect(): Manager3ReadPortV1 { return ($this->factory)(); }
                public function transcriptProfile(): string { return $this->profile; }
                public function respond(array $body, int $status): never
                {
                    $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                    http_response_code($status);
                    header('Content-Type: application/json; charset=utf-8');
                    echo $json;
                    exit;
                }
            };
            if ($api) {
                // A rewritten front-controller path is not a client route.
                $_SERVER['SCRIPT_NAME'] = $uri;
                header('X-Manager3-Server: '.$manifest['server']);
                Manager3ReadHttp::serve($host);
            }
            require_once $directory.'/workspace.php';
            foreach (self::ASSETS as $name) self::read($directory.'/'.$name, $manifest['files'][$name], 1048576);
            $session = $host->connect()->session();
            self::check(($session['ok'] ?? null) === true && is_int($session['actorId']) && $session['actorId'] > 0
                && is_string($session['csrf']) && $session['csrf'] !== ''
                && preg_match('/^[a-f0-9]{64}$/D', $session['binding']) === 1);
            header('Content-Type: text/html; charset=utf-8');
            if ($method === 'GET') manager3Render(...array_values($urls));
            exit;
        } catch (Manager3ReadDenied $denied) {
            if (in_array($denied->getCode(), [401,403], true)) {
                header('Location: /manager/', true, 302);
                exit;
            }
            self::unavailable(503);
        } catch (Throwable $ignored) {
            self::unavailable(503);
        }
    }
}
