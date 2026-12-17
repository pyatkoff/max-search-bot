# Manager3 with its own PHP process

This is a candidate for an isolated read-only Manager3. Production still uses
[the installed APP host](MANAGER3_OPERATION_V2.md). Checking out this change
does not route traffic, provision a database, start a daemon or issue access.
The HTTP test runs in a temporary directory with an empty document root, no
APP code, no APP session, no application database and no network providers.

## Reproduce the isolation test

Run `python3 -B tests/run_manager3_runtime.py` with PHP 8.2+, fileinfo,
sodium and a local filesystem with flock, atomic rename and fsync. The test starts independent PHP reader and issuer
processes. It uses synthetic users and ephemeral signing keys. It exercises
the page, digest URLs, transcript cache, attachment and logout. It also checks
replacement during a session, two viewers, rejected sync rollback, replay,
generation changes, role changes, revocation and expiry without refresh.
The normal Manager3 regression runs this test too. The loopback test server
is for CI only.

## Trust boundaries

1. Obtain the exact installed base and the two independently reviewed source
   commits and versions from the verified original publication receipts.
   Run `tools/manager3_runtime.py` offline with `--repository`, `--output`,
   `--base`, `--ui-source`, `--ui-version`, `--server-source` and
   `--server-version`. Both parents must equal that base. Installation needs
   the complete directory and an independently pinned SHA-256 of runtime.json.
   Never derive that pin from the directory being served.
2. Keep the approved Runtime.php, ViewerFile.php and ReadStore.php separate from the bundle.
   An operator-owned private front controller calls
   `Manager3Runtime::servePrivate($directory, $digest, $store)` with fixed
   absolute paths. Mount all code and the store read-only for the reader.
   Retain the immutable version path through worker drain. Restrict its pool
   to these files, with no APP checkout, credentials, PHP session startup,
   outbound network or PHP error output. No user-controlled script paths.
   Pass only the exact preview, read and hashed asset routes in Runtime.php.
   The current login remains responsible for unauthenticated redirects.
3. Isolate the CLI writer from HTTP. Provision a private directory (0700)
   with files (0600) outside both document roots. Use the same numeric
   owner inside isolated mount namespaces and a read-only mount for HTTP.
   Set umask 0077. The writer requires Sync.php, ViewerFile.php, the reviewed Manager3ReadV1.php and two
   pinned, distinct Ed25519 public keys. Use different key pairs per
   environment. Provision each viewer once via `enroll` under an approved migration.
   A viewer file contains a checksummed access header and bounded payload.
   The writer locks a stable private file and syncs data before replacing
   the old inode. It syncs the directory before reporting success. Reads
   open the current header again after loading the payload. Keep each
   directory on one local volume. Never restore an old file or discard a
   pending .new file to unblock a writer. Lost files mean lost revocation
   and replay history. Halt on loss and
   reconcile against the current authority before any new admission.
4. Only an authenticated login broker may exchange a signed assertion via
   `login`. Deliver its 128-character result (viewer scope and 32 random bytes) over TLS as a host-only
   `__Host-manager3` cookie with Secure, HttpOnly, SameSite=Strict and Path=/.
   At ingress strip this cookie from APP and all APP cookies from Manager3.
   Never log cookies, assertions, keys, projections or attachment bytes.
   Use `logout` to revoke a single session. Changes of access require immediate
   delivery of a tombstone or a new access generation, independently of APP.

## Signed input contract

Sign exactly the UTF-8 bytes emitted by PHP `json_encode($data, JSON_THROW_ON_ERROR)`
in the indicated key order. Use detached binary signatures. Timestamps are
integer UTC seconds. Synchronize clocks and halt issuance on clock rollback.

* Both messages start with `schema, actor, generation, issued`. The identifiers
  and generation are positive integers. The login schema is
  `anytour.manager3.login.v1`. Append `nonce, expires` with a fresh random
  32-byte lowercase hex nonce. The assertion lasts under 30 seconds. Up to 64 sessions and 128 unexpired assertions per viewer are supported. A session
  lasts at most one hour, subject to current access on every read.
* The feed schema is `anytour.manager3.view.v1`. Append
  `sequence, role, deadline, inbox, details, files`. A trusted source must
  check active membership, project, role, conversation visibility and media
  access in one consistent view. No extra credentials, personal fields or
  records outside this viewer's existing Manager3 contract are permitted.
  The consumer cannot infer those permissions from a transcript.
* Each update replaces one viewer's entire projection atomically. Use a
  strictly increasing sequence across restarts. Allow gaps for full snapshots.
  The supported roles are manager and admin. Supply current v1 inbox and
  conversation responses in inbox order. Include one canonical base64 string
  for each downloadable attachment in traversal order. The current prototype
  accepts up to 100 conversations, 200 messages per conversation and 8 MiB
  per signed update. Reject an oversized update in full.
* To withdraw access send role `revoked`, deadline 0, null inbox and two
  empty lists. Keep the sequence watermark. Increase generation before
  re-admission, after a role change or after losing the access lease. The
  consumer deletes that viewer's snapshots, files and sessions on revocation.
* The maximum lease in this test is 60 seconds. A live, independent authority
  must refresh it before expiry. Stopping APP must leave the authority and
  feed running. If the authority is also unavailable, access stops at expiry.
  A disconnected reader cannot learn a new revocation instantaneously.

## Production acceptance still required

Confirm a supervised private pool and ingress, a separate trusted identity
and visibility feed, production data approval, a storage migration and
retention policy, and a tested rollback before routing users. Keep the
[existing publisher and release gates](RELEASE_PRIORITY.md#independent-manager3-operations).
First exercise a private synthetic identity with no access to APP. Verify
that a revoked session, conditional request and attachment all fail, and
that the current APP login and the existing releases are unchanged. Verify
new logins, fresh updates and revocation during APP unavailability before
claiming independence. Never stop the live APP for this test.
