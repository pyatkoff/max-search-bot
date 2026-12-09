"""Read existing AppleService39 cohort and endpoint evidence without a MAX action."""
from collections import Counter
from datetime import datetime, timedelta, timezone
import gzip
import hashlib
import json
import os
from pathlib import Path
import re
import stat
import subprocess
from urllib.error import URLError
from urllib.request import HTTPRedirectHandler, ProxyHandler, Request, build_opener

START, END = "2026-12-01", "2026-12-07"
APP = Path("/var/www/anytoour/data/www/app.anytoour.ru")
VERSION = "3"
PART = re.compile(rb'\[([^\]]{20,32})\]\s+"([A-Z]+) ([^ ]{1,8192}) HTTP/[0-9.]+"\s+([0-9]{3})\s')
FILE = re.compile(r'app\.anytoour\.ru(?:[._-][A-Za-z0-9_-]+)?[._-]access(?:\.log)?(?:\.[0-9]+)?(?:\.gz)?$')
WEBHOOK = b"/appleservice39_webhook.php"
MSK = timezone(timedelta(hours=3))
FIRST = datetime.fromisoformat(START).replace(tzinfo=MSK)
UNTIL = datetime.fromisoformat(END).replace(tzinfo=MSK) + timedelta(days=2)
MAX_LOG_BYTES = 16_000_000
TOTAL_LOG_BYTES = 64_000_000

PHP = "declare(strict_types=1);\nini_set('display_errors', '0');\nini_set('log_errors', '0');\nob_start();\n$pdo = null;\n$stage = 'bootstrap';\ntry {\n    $app = '/var/www/anytoour/data/www/app.anytoour.ru';\n    if (realpath($app) !== $app || !chdir($app)) throw new RuntimeException();\n    require_once $app.'/config.php';\n    require_once $app.'/services/ProjectAccessService.php';\n    require_once $app.'/services/ConversationRecordClock.php';\n    ProjectAccessService::initializeReadOnly();\n    $pdo = ConversationDb::connection();\n    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');\n    $pdo->exec('SET TRANSACTION READ ONLY');\n    $pdo->beginTransaction();\n\n    $read = static function(string $sql, array $parameters = []) use ($pdo): array {\n        $statement = $pdo->prepare($sql);\n        $statement->execute($parameters);\n        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);\n        $statement->closeCursor();\n        return $rows;\n    };\n    $stage = 'signed_visits';\n    $start = strtotime('2026-12-01T00:00:00+03:00');\n    $end = strtotime('2026-12-08T00:00:00+03:00');\n    $visits = $read(\"SELECT /*+ MAX_EXECUTION_TIME(1800) */ visit_id, external_user_id, visit_at_unix, post_ref, campaign_id\n        FROM advertising_visit_observations\n        WHERE project_key='appleservice39' AND counter_id='42611469' AND source_key='max-miniapp'\n          AND platform='max' AND identity_status='verified' AND client_id<>''\n          AND campaign_id IN ('716182437','716208943') AND visit_at_unix>=? AND visit_at_unix<?\n        ORDER BY id LIMIT 101\", [$start, $end]);\n    $unique = [];\n    foreach ($visits as $visit) {\n        $key = $visit['visit_id'];\n        if (!preg_match('/\\Amax1_[0-9a-f]{64}\\z/D',$key)\n            || !preg_match('/\\A[1-9][0-9]{0,31}\\z/D',$visit['external_user_id'])) throw new RuntimeException();\n        if (isset($unique[$key]) && $visit !== $unique[$key]) throw new RuntimeException();\n        $unique[$key] = $visit;\n    }\n    if (count($visits) >= 101) throw new RuntimeException();\n\n    $stage = 'registered_conversations';\n    $pop = ['signed_visits'=>count($unique),'distinct_users'=>null,'post_count'=>null,'by_campaign'=>[],\n        'users_with_project_conversation'=>0,'visits_with_prior_start_by_record_clock'=>0,\n        'visits_with_start_within_24h'=>0,'visits_with_funnel_entry_within_24h'=>0,\n        'visits_with_other_inbound_message_within_24h'=>0,'visits_with_unclocked_event'=>0];\n    $byVisit = [];\n    $byUser = [];\n    $posts = [];\n    foreach ($unique as $key => $visit) {\n        $post = (string) $visit['post_ref'];\n        if (!preg_match('/\\A[a-z0-9_-]{1,56}\\z/D',$post)) throw new RuntimeException();\n        $byUser['native:'.$visit['external_user_id']][] = $key;\n        $posts[$post] = true;\n        $campaign = $visit['campaign_id'];\n        $pop['by_campaign'][$campaign] = 1 + ($pop['by_campaign'][$campaign] ?? 0);\n        $byVisit[$key] = ['prior_start_by_record_clock'=>false, 'start_within_24h'=>false,\n            'funnel_entry_within_24h'=>false,'other_inbound_message_within_24h'=>false,'unclocked_event'=>false];\n    }\n    $pop['distinct_users'] = count($byUser);\n    $pop['post_count'] = count($posts);\n    if ($byUser) {\n        $users = array_map(fn($k)=>substr($k, 7), array_keys($byUser));\n        $parameters = implode(',', array_fill(0, count($users), '?'));\n        $conversations = $read(\"SELECT /*+ MAX_EXECUTION_TIME(1800) */ c.id, cc.external_user_id\n            FROM customer_channels cc JOIN conversations c ON c.customer_channel_id=cc.id\n                AND c.customer_id=cc.customer_id\n            WHERE cc.project_key='appleservice39' AND cc.channel='max'\n              AND c.project_key='appleservice39' AND c.channel='max' AND c.is_test=0\n              AND cc.external_user_id IN ($parameters)\n            ORDER BY c.id LIMIT 101\", $users);\n        if (count($conversations) >= 101) throw new RuntimeException();\n        $subjects = [];\n        foreach ($conversations as $row) $subjects[$row['id']] = 'native:'.$row['external_user_id'];\n        $pop['users_with_project_conversation'] = count(array_unique(array_values($subjects)));\n\n        $stage = 'stored_event_clocks';\n        foreach ($subjects as $conversationId => $subject) {\n            $eventClock = ConversationRecordClock::sql('payload_json', true);\n            $messageClock = ConversationRecordClock::sql('metadata_json', true);\n            $events = $read(\"SELECT /*+ MAX_EXECUTION_TIME(1800) */ event_type, $eventClock AS recorded\n                FROM conversation_events WHERE conversation_id=?\n                  AND event_type IN ('bot_started','project_funnel_entry') ORDER BY id LIMIT 201\",\n                [$conversationId]);\n            $messages = $read(\"SELECT /*+ MAX_EXECUTION_TIME(1800) */ 'customer_message' AS event_type, $messageClock AS recorded\n                FROM messages WHERE conversation_id=? AND direction='inbound' AND sender_type='customer' AND channel='max'\n                ORDER BY id LIMIT 201\", [$conversationId]);\n            if (count($events) >= 201 || count($messages) >= 201) throw new RuntimeException();\n            foreach (array_merge($events, $messages) as $event) {\n                $time = $event['recorded'] === null ? null : (int) $event['recorded'];\n                foreach ($byUser[$subject] as $key) {\n                    $when = (int) $unique[$key]['visit_at_unix'];\n                    if ($time === null) {\n                        $byVisit[$key]['unclocked_event'] = true;\n                    } elseif ($time < $when && $event['event_type'] === 'bot_started') {\n                        $byVisit[$key]['prior_start_by_record_clock'] = true;\n                    } elseif ($time >= $when && $time < $when + 86400) {\n                        $metric = ['bot_started'=>'start_within_24h', 'project_funnel_entry'=>'funnel_entry_within_24h',\n                            'customer_message'=>'other_inbound_message_within_24h'][$event['event_type']];\n                        $byVisit[$key][$metric] = true;\n                    }\n                }\n            }\n        }\n        foreach ($byVisit as $checks)\n            foreach ($checks as $metric=>$found)\n                if ($found) $pop['visits_with_'.$metric]++;\n    }\n    $pdo->rollBack();\n    $out = ['status'=>'observed','internal_visit_times'=>array_map(fn($v)=>(int)$v['visit_at_unix'], array_values($unique))]+$pop;\n} catch (Throwable $error) {\n    $out=['status'=>'unavailable','stage'=>$stage,'type'=>$error instanceof PDOException?'database':'runtime'];\n} finally {\n    if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();\n    ob_end_clean();\n}\necho json_encode($out, JSON_THROW_ON_ERROR);\n"


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def asset():
    path = APP / "assets/project-funnel.js"
    try:
        if path.is_symlink() or path.stat().st_size > 250_000:
            return {"status": "local_asset_invalid"}
        source = path.read_bytes()
        digest = hashlib.sha256(source).hexdigest()
    except OSError:
        return {"status": "local_asset_unavailable"}
    result = {"status": "local_observed", "sha256": digest,
              "manual_bridge": b"max.openMaxLink(confirmedMaxPost)" in source,
              "ordinary_first": b"win.location.assign(data.redirect_url);opened=true" in source}
    try:
        opener = build_opener(ProxyHandler({}), NoRedirect())
        with opener.open(Request("https://app.anytoour.ru/assets/project-funnel.js",
                                 headers={"Cache-Control": "no-cache"}), timeout=12) as res:
            wire = res.read(250_001)
            result.update({"public_status": res.status,
                           "public_equals_installed": len(wire) <= 250_000 and wire == source})
    except (OSError, URLError):
        result["public_status"] = "unavailable"
    return result


def logs(visit_times):
    kinds = ("control_posts_200", "control_posts_non_200")
    totals = Counter(dict.fromkeys(kinds, 0))
    coverage = set()
    non_success = []
    per_stream = {}
    per_day_non_success = {}
    files, skipped, clipped, total_bytes = 0, 0, 0, 0
    roots = (APP.parent.parent / "logs", Path("/var/log/nginx"))
    for root in roots:
        try:
            names = sorted((p for p in root.iterdir() if FILE.fullmatch(p.name)), reverse=True)[:12]
        except OSError:
            continue
        for path in names:
            if total_bytes >= TOTAL_LOG_BYTES:
                break
            try:
                name = path.name
                role = "frontend" if "frontend" in name else "backend" if "backend" in name else "standard"
                fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
                with os.fdopen(fd, "rb") as raw:
                    if not stat.S_ISREG(os.fstat(raw.fileno()).st_mode):
                        raise OSError()
                    with (gzip.GzipFile(fileobj=raw) if path.suffix==".gz" else raw) as stream:
                        files += 1
                        size = 0
                        for line in stream:
                            size += len(line)
                            total_bytes += len(line)
                            if size > MAX_LOG_BYTES or total_bytes > TOTAL_LOG_BYTES:
                                clipped += 1
                                break
                            part = PART.search(line)
                            if part is None:
                                continue
                            try:
                                instant = datetime.strptime(part[1].decode("ascii"), "%d/%b/%Y:%H:%M:%S %z")
                            except (ValueError, UnicodeError):
                                continue
                            if not FIRST <= instant < UNTIL:
                                continue
                            coverage.add(instant.astimezone(MSK).date().isoformat())
                            if part[2] == b"POST" and part[3].partition(b"?")[0] == WEBHOOK:
                                status = int(part[4])
                                if not 100 <= status <= 599:
                                    continue
                                totals["control_posts_200" if status==200 else "control_posts_non_200"] += 1
                                totals[f"http_{status}"] += 1
                                per_stream.setdefault(role, Counter())[str(status)] += 1
                                if status != 200:
                                    observed_day = instant.astimezone(MSK).date().isoformat()
                                    per_day_non_success.setdefault(observed_day, Counter())[str(status)] += 1
                                    if len(non_success) < 201:
                                        non_success.append((int(instant.timestamp()), status))
            except (OSError, EOFError):
                skipped += 1
    windows = {}
    if visit_times and len(non_success) <= 200:
        for code in (499, 503):
            failures = [stamp for stamp, status in non_success if status == code]
            windows[str(code)] = {str(minutes): sum(
                any(visit <= stamp < visit + minutes * 60 for stamp in failures) for visit in visit_times
            ) for minutes in (5, 60, 1440)}
    return {"per_log_stream": per_stream, "non_success_by_msk_day": per_day_non_success,
            "visits_with_any_non_success_in_next_minutes": windows,
            "readable_files": files, "unreadable_files": skipped, "truncated_files": clipped,
            "budget_reached": total_bytes >= TOTAL_LOG_BYTES, "days_with_access_rows": sorted(coverage), "endpoint_counts": dict(totals) if coverage else None}


def cohort():
    try:
        proc = subprocess.run(["/usr/bin/php", "-d", "display_errors=0", "-d", "log_errors=0", "-r", PHP],
                              capture_output=True, timeout=30)
        if proc.returncode != 0:
            return {"status": "unavailable", "reason": "php_exit"}
        return json.loads(proc.stdout)
    except (OSError, ValueError, subprocess.SubprocessError):
        return {"status": "unavailable", "reason": "read_failed"}


proof = cohort()
visit_times = proof.pop("internal_visit_times", [])
print(json.dumps({"start": START, "end": END, "version": VERSION,
                  "cohort": proof, "http_logs": logs(visit_times)}, allow_nan=False))
