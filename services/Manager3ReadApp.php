<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3ReadPortV1.php';
require_once __DIR__.'/Manager3ReadAccess.php';

/** Installed APP adapter. Never load code or access rules from a release package. */
final class Manager3ReadApp implements Manager3ReadPortV1
{
    private bool $started = false;
    private bool $perspectiveAvailable = false;

    public function __construct(private readonly Closure $start, private readonly string $cookie) {}

    /**
     * Hand the opaque value only to the already admitted page, never in a URL.
     * A login can replace the session cookie while retaining its CSRF value.
     * This is a precondition for a read, never a source of identity or access.
     */
    public static function binding(): ?string
    {
        $actor = ManagerHttp::managerId();
        $csrf = ManagerHttp::csrf();
        if (session_status() !== PHP_SESSION_ACTIVE || session_id() === '' || $actor < 1 || $csrf === '') return null;
        $role = Manager3ReadAccess::role($actor);
        return $role === null ? null : self::sessionBinding($actor, $csrf, $role);
    }

    private static function sessionBinding(int $actor, string $csrf, string $role): string
    {
        return hash_hmac('sha256', 'manager3-read-v2|'.$role.'|'.$actor.'|'.$csrf, session_id());
    }

    private function begin(): int
    {
        if ($this->started || session_status() !== PHP_SESSION_NONE) self::deny(503);
        $this->started = true;
        ($this->start)();
        $actor = ManagerHttp::managerId();
        if ($actor < 1 || $this->cookie === '' || !hash_equals($this->cookie, session_id())) self::deny(401);
        return $actor;
    }

    public function session(): array
    {
        $actor = $this->begin();
        $csrf = ManagerHttp::csrf();
        $role = Manager3ReadAccess::role($actor);
        if ($role === null || $csrf === '' || session_id() === '' || $actor > 9007199254740991) self::deny(403);
        $binding = self::sessionBinding($actor, $csrf, $role);
        $current = Manager3ReadAccess::sessionActor($csrf);
        if (!$current || $current() !== $actor) self::deny(403);
        ProjectAccessService::initializeReadOnly();
        $pdo = ConversationDb::connection();
        if ($pdo->inTransaction() || Manager3ReadAccess::role($actor) !== $role
            || $current() !== $actor || $pdo->inTransaction() || Manager3ReadAccess::role($actor) !== $role) {
            self::deny(403);
        }
        $this->perspectiveAvailable = $role === 'admin';
        return ['ok'=>true, 'actorId'=>$actor, 'csrf'=>$csrf, 'binding'=>$binding];
    }

    /** A UI hint on an already authenticated session, never authority on a later read. */
    public function canSelectManager(): bool
    {
        return $this->perspectiveAvailable;
    }

    private function admit(string $csrf, string $binding): array
    {
        $actor = $this->begin();
        if (!ManagerHttp::validCsrf($csrf)) self::deny(403);
        $role = Manager3ReadAccess::role($actor);
        if ($role === null || !hash_equals(self::sessionBinding($actor, $csrf, $role), $binding)) self::deny(403);
        return [$actor, $role];
    }

    private static function checked(?array $data, int $actor, string $role): array
    {
        if (!$data || $data['viewer_id'] !== $actor || Manager3ReadAccess::role($actor) !== $role) self::deny(403);
        // Each snapshot validates access *after* its last session wait.
        // Starting another session here could make that authorization stale.
        return $data;
    }

    /** A private write can target a previously admitted Ideas turn outside the ordinary first page. */
    public function inbox(string $csrf, string $binding, ?int $target=null): array
    {
        [$actor, $role] = $this->admit($csrf, $binding);
        require_once __DIR__.'/Manager3InboxSnapshot.php';
        return self::checked(Manager3InboxSnapshot::fromSession($csrf, target:$target), $actor, $role);
    }

    /** Optional extension for the ranked page. Older v1 handlers still call inbox(). */
    public function ideas(string $csrf, string $binding, int $page=1): array
    {
        [$actor, $role] = $this->admit($csrf, $binding);
        require_once __DIR__.'/Manager3InboxSnapshot.php';
        return self::checked(Manager3InboxSnapshot::fromSession($csrf, true, page:$page), $actor, $role);
    }

    /** Opt-in only. A manager perspective requires fresh administrator access on every page. */
    public function feeds(string $csrf, string $binding, string $feed, int $page=1, ?int $manager=null): array
    {
        [$actor, $role] = $this->admit($csrf, $binding);
        if ($manager !== null && $role !== 'admin') self::deny(403);
        require_once __DIR__.'/Manager3InboxSnapshot.php';
        $view = Manager3InboxSnapshot::fromSession($csrf, true, $page, viewManager:$manager, feed:$feed);
        return self::checked($view, $actor, $role);
    }

    /** Optional v1 extension. A separate method prevents old APPs from silently
     * ignoring a new parameter and returning the administrator's own queue. */
    public function perspective(string $csrf, string $binding, ?int $manager, int $page): array
    {
        [$actor, $role] = $this->admit($csrf, $binding);
        if ($role !== 'admin') self::deny(403);
        if ($manager !== null) {
            require_once __DIR__.'/Manager3InboxSnapshot.php';
            $view = Manager3InboxSnapshot::fromSession($csrf, true, $page, viewManager:$manager);
            return self::checked($view, $actor, $role);
        }

        require_once __DIR__.'/Manager3Perspective.php';
        $current = Manager3ReadAccess::sessionActor($csrf);
        if (!$current || $current() !== $actor) self::deny(403);
        ProjectAccessService::initializeReadOnly();
        $pdo = ConversationDb::connection();
        if ($current() !== $actor || $pdo->inTransaction() || Manager3ReadAccess::role($actor) !== $role) self::deny(403);
        $list = Manager3Perspective::managers($pdo, $actor);
        if ($current() !== $actor || $pdo->inTransaction() || Manager3ReadAccess::role($actor) !== $role
            || Manager3Perspective::managers($pdo, $actor) !== $list) self::deny(403);
        return ['ok'=>true, 'viewer_id'=>$actor, 'managers'=>$list];
    }

    /** A single read against the manager's real queue, including rows outside
     * the first page. Hidden and absent dialogue IDs have the same response. */
    public function perspectiveReason(string $csrf, string $binding, int $manager, int $id): array
    {
        [$actor, $role] = $this->admit($csrf, $binding);
        if ($role !== 'admin' || $id<1 || $id>9007199254740991) self::deny(403);
        require_once __DIR__.'/Manager3Perspective.php';
        require_once __DIR__.'/Manager3IdeaFeed.php';
        $current = Manager3ReadAccess::sessionActor($csrf);
        if (!$current || $current() !== $actor) self::deny(403);
        ProjectAccessService::initializeReadOnly();
        $pdo = ConversationDb::connection();
        if ($current() !== $actor || !Manager3Perspective::allowed($pdo,$actor,$manager)) self::deny(403);
        $now = time();
        $before = Manager3IdeaFeed::explain($pdo,$manager,[$id],$now);
        // Recalculate after the unlocked wait. A reassignment, a new turn
        // or a changed personal hold cannot release the old reason.
        if ($current() !== $actor || !Manager3Perspective::allowed($pdo,$actor,$manager)) self::deny(403);
        $after = Manager3IdeaFeed::explain($pdo,$manager,[$id],$now);
        if (!Manager3Perspective::allowed($pdo,$actor,$manager) || (isset($before[$id]) && !isset($after[$id]))) self::deny(403);
        if ($after !== $before) throw new Manager3IdeaChanged();
        return ['ok'=>true,'viewer_id'=>$actor,'view_manager_id'=>$manager,'conversation_id'=>$id,
            'reason'=>$after[$id] ?? 'unavailable'];
    }

    public function conversation(string $csrf, string $binding, int $id): array
    {
        [$actor, $role] = $this->admit($csrf, $binding);
        require_once __DIR__.'/Manager3ConversationSnapshot.php';
        return self::checked(Manager3ConversationSnapshot::fromSession($id, $csrf), $actor, $role);
    }

    public function attachment(string $csrf, string $binding, int $id, int $message, int $index, string $revision): array
    {
        [$actor, $role] = $this->admit($csrf, $binding);
        require_once __DIR__.'/Manager3ConversationSnapshot.php';
        $file = Manager3ConversationSnapshot::openAttachment($id,$message,$index,$revision,$csrf);
        if ($file === null) self::deny(403);
        try {
            $sameRole = Manager3ReadAccess::role($actor) === $role;
        } finally {
            if (empty($sameRole) && is_resource($file['stream'] ?? null)) fclose($file['stream']);
        }
        if (!$sameRole) self::deny(403);
        if (!$file) self::deny(404);
        if (!empty($file['too_large'])) self::deny(413);
        return $file;
    }

    private static function deny(int $status): never
    {
        throw new Manager3ReadDenied('unavailable', $status);
    }
}

/** Trusted APP wiring. Only this side knows the session cookie and installed registry. */
final class Manager3ReadHost implements Manager3ReadHostV1
{
    public function __construct(private readonly Closure $start) {}

    public function connect(): Manager3ReadPortV1
    {
        $cookie = $_COOKIE['anytour_manager_panel'] ?? null;
        if (!is_string($cookie) || $cookie === '') throw new Manager3ReadDenied('unavailable', 401);
        if (session_status() !== PHP_SESSION_NONE) throw new Manager3ReadDenied('unavailable', 503);
        return new Manager3ReadApp($this->start, $cookie);
    }

    public function transcriptProfile(): string
    {
        require_once __DIR__.'/Manager3WorkspaceAssets.php';
        return Manager3WorkspaceAssets::transcriptProfile(dirname(__DIR__));
    }

    public function respond(array $body, int $status): never
    {
        if ($status !== 200 && session_status() === PHP_SESSION_ACTIVE) session_abort();
        ManagerHttp::respond($body, $status);
    }
}
