# Manager3 with its own PHP process

This is a candidate for an isolated read-only Manager3. Production still uses
[the installed APP host](MANAGER3_OPERATION_V2.md). Checking out this change
does not route traffic, provision a database, start a daemon or issue access.
The HTTP test runs in a temporary directory with an empty document root, no
APP code, no APP session, no application database and no network providers.

## Reproduce the isolation test

Run `python3 -B tests/run_manager3_runtime.py` with PHP 8.2+, fileinfo,
sodium and a local filesystem with flock, atomic rename and fsync. The test starts separate PHP processes for the reader, synthetic signer
and private receiver. Each update starts a new receiver. It uses synthetic users and ephemeral signing keys. It exercises
the page, digest URLs, transcript cache, attachment and logout. It also checks
replacement during a session, two viewers, rejected sync rollback, replay,
generation changes, role changes, revocation and expiry without refresh.
The normal Manager3 regression runs this test too. The loopback test server
is for CI only.

## Offline build and transfer

Use a clean source checkout containing the reviewed host commit and both
direct child commits of the reviewed content base. This build can run
before either candidate is published on APP. It has no network operations
and cannot authorize a production action. Keep the existing publisher,
fresh release admission, installation checks, original receipts for active
components and four production locks for any server operation.

```sh
python3 -B tools/manager3_runtime.py --repository . --base "$CONTENT_BASE" \
  --host-source "$HOST_SHA" --ui-source "$UI_SHA" --ui-version "$UI_VERSION" \
  --server-source "$PHP_SHA" --server-version "$PHP_VERSION" --output private.zip
```

Record the printed SHA-256 with all six pins and the reviewed builder
commit in the release evidence. Rebuilding with the same pins on a later
APP checkout must yield identical bytes. To check a transfer, put the
reviewed tool and ZIP in an empty private directory, use the expected hash
from trusted build evidence and unpack to a new directory.

```sh
python3 -I -S -B manager3_runtime.py --unpack private.zip \
  --sha256 "$EXPECTED_KIT_SHA256" --output candidate
```

Unpacking needs only Python's standard library. The test removes the
source repository first. It checks every member, the pinned entry point,
the runtime manifest, shared contract files and refusal to overwrite.
Discard partial staging output on failure. Never serve a staging area.
The package excludes credentials, fixtures, private state and APP config.

## Trust boundaries

1. Review the content base, host, UI and server commits and the matching
   versions independently. The UI and server must have the same direct
   parent. The private host must use the exact same PHP port contract.
   Without `--host-source` the build emits only the legacy content bundle.
2. Install only the immutable `reader` tree in the HTTP pool. Route requests
   to its fixed `index.php`, set open_basedir to that directory exactly,
   disable allow_url_fopen and display_errors, and mount the viewer store
   read-only at `reader/state`. Keep `writer` outside the pool.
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

## Private receiver

A trusted supervisor starts one CLI process per request. Give the worker
only the immutable writer directory and the writable state mount. In its
mount namespace the paths are sibling directories `writer` and
`reader/state`. The HTTP process has its own read-only view of that state.
Never mount the writer, signer or key directory in the HTTP process.
Keep the input and output on private pipes with a bounded lifetime.
Disable URL streams, error display and error logging, use a clean CLI
environment and set open_basedir to the absolute writer path followed by
a colon and the absolute state path. The supervisor must never forward a
request to a shell or put a token, signature or payload into argv or logs.

Provision `writer/authorities.pub` separately. It must be an immutable,
single-link regular file, mode 0400, owned by the directory owner. Its
64 bytes are the raw feed verification key followed by the raw identity
verification key. Neither signing key belongs on this worker. Changing
trust anchors requires its own approved operation. The package omits
the keys and all user state.

Run `Receiver.php` with exactly one operation argument. Close stdin
after the last byte. For `view` or `login` send the raw 64-byte detached
signature followed by the exact JSON bytes below. A revocation uses
`view`. For `logout` send the 128 ASCII bytes of the session token with
no trailing newline. Only the authenticated broker handles session
operations. Never expose the CLI as a public endpoint. There is no
enrollment operation on this channel.

Require exit status zero and exactly one LF-terminated reply. For
`login` the broker receives the private token. Other successes return
`ok`. Treat a failure, timeout or lost acknowledgement as unknown.
Do not retry automatically or accept an unconfirmed session. Reconcile
against the trusted authority before continuing.

## Time-limited pilot for one viewer

Provision a separate empty state mount for the approved viewer only.
The writer requires an immutable `pilot.json` with the same ownership
and permissions as `authorities.pub`. Neither file is included in the kit.
Use canonical compact JSON with keys `actor`, `role`, `until` in this
order. Use the approved numeric manager ID, the role `manager` and an
absolute UTC cutoff in integer seconds. No default ID, automatic extension
or administrator access is authorized for a manager pilot. Approve a
fixed end before any synchronization. Do not edit the file in place.
Stop issuance, revoke and verify cleanup before changing a pilot.
The signed feed must not extend a lease beyond this cutoff.

Under a separate local supervisor, start `Receiver.php retention` with
the same CLI restrictions and no standard input before enabling the
feed. It checks the fixed viewer at startup and every five seconds,
exits successfully after its last cleanup at the cutoff and requires no
issuing keys. Restart on failure with an alert, including on lock conflict.
Stop synchronization and admission if the supervisor loses the timer.
Never run it as a web request. To verify a single cleanup cycle over
private pipes, run `Receiver.php expire` with an empty frame.

A signed withdrawal immediately replaces the projection. On expiry
the reader denies access without waiting for cleanup. The timer drops
sessions, nonces, messages and attachments from the active file under
the same writer lock. It preserves the identity and sequence and generation
watermarks to block stale replacements. Verification must include old
sessions, stale projections, absence of the payload and attachment bytes,
and the end of in-flight reads. Atomic replacement does not erase
open descriptors or backups. Exclude the transient store from backups,
logs and public paths. Original APP data stays at its source.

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

## Private system services

The offline renderer is for a dedicated Linux system account. It does not
change login persistence, install a service, start a process, publish a kit
or configure a web server. Generate a candidate in a fresh private directory
from the same reviewed checkout as `tools/manager3_receive.py`.

```sh
python3 -I -S -B tools/manager3_service.py --kit private.zip \
  --sha256 "$EXPECTED_KIT_SHA256" --php "$PHP_CLI" --fpm "$PHP_FPM" \
  --app "$APP_ROOT" --private "$APP_PRIVATE" --output candidate
systemd-analyze verify candidate/*.service candidate/*.socket
```

Record the configuration hashes with the kit and tool commits. Use absolute
verified paths on the host. Require an administrator to confirm systemd
mount, process and network isolation, Python 3, PHP CLI with sodium and
FPM with fileinfo. Verify the unpacked content independently as described
above. Keep all files outside both web roots. The release root is
`/srv/anytour-manager3/releases/<kit sha256>`. It contains the private kit,
`manager3_receive.py` and `pool.conf`. Use the unprivileged user and group
`anytour-m3`, immutable code and a read-only release mount. Provide empty
mount points for the state directory and the two writer configuration files.
Keep state, pilot.json and authorities.pub under `/var/lib/anytour-manager3`
with the ownership and modes required by the receiver. Enroll the approved
viewer only once. Never install test fixtures, signing keys or a default user.

Use distinct groups for the ingress, feed and authenticated broker. The web
server needs only `anytour-m3-ingress` for `/run/anytour-manager3/reader.sock`.
Each private socket below is root-owned, mode 0660. Its group determines
the allowed sender. The operation comes exclusively from the service unit.

| Unix socket | Group | Frame |
| --- | --- | --- |
| /run/anytour-m3-view.sock | anytour-m3-feed | Signed view or withdrawal |
| /run/anytour-m3-login.sock | anytour-m3-identity | Signed one-time assertion |
| /run/anytour-m3-logout.sock | anytour-m3-identity | Session token |

Send one frame, shut down the write side and require the exact reply and EOF.
Each connection runs a bounded process with private pipes. Never repeat an
unconfirmed operation. No network listener, enrollment or signing operation
is available on this channel. Keep the sender and broker outside the reader.
Only a trusted authority may supply a signed projection or login assertion.

Test privately first. Confirm the reader cannot write state or read APP or
writer files, and that only the correct groups can connect. Check service
survival after logout, interruption of the retention service, access expiry,
revocation and restart. The reader and sockets are bound to retention.
After a failure, reconcile before reopening admission. Roll back by closing
pilot ingress and issuance, restoring the verified APP routes and login,
withdrawing the projection and draining active reads. Keep cleanup running
until the private content and sessions are gone. Preserve sequence and
generation. Verify the original routes, release evidence and journals again.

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
