import base64
from datetime import datetime
from decimal import Decimal
import json
from pathlib import Path
import stat
import subprocess
from urllib.parse import urlencode

from dotenv import dotenv_values
from collect import METRIKA, Sources, Unavailable, request

START, END = "2026-12-01", "2026-12-07"
ROOT = Path("/var/www/anytoour/data/www/d.anytoour.ru")
ETC = Path("/etc/anytour-advertising")


def read_state(path):
    try:
        info = path.lstat()
        if stat.S_ISLNK(info.st_mode):
            return "symlink"
        if stat.S_ISDIR(info.st_mode):
            return "directory"
        if stat.S_ISREG(info.st_mode):
            return "restricted_file" if not info.st_mode & 0o077 else "file"
        return "unexpected_type"
    except FileNotFoundError:
        return "missing"
    except PermissionError:
        return "inaccessible"


def server_access():
    paths = {"base": ETC, "credential_root": ETC / "credentials",
             "runtime_reader": Path("/opt/anytour-advertising/reader.py"),
             "socket": Path("/run/anytour-advertising/mcp.sock")}
    result = {key: read_state(path) for key, path in paths.items()}
    for project in ("anytour", "appleservice39", "max20"):
        folder = ETC / "credentials" / project
        result[project] = {name: read_state(folder / (name + ".token"))
                           for name in ("direct", "metrika")}
    return result


def export_visits(sources, value):
    import csv
    import io
    import re
    import time
    from urllib.error import HTTPError, URLError
    from urllib.request import Request

    root = METRIKA + "/management/v1/counter/42611469/"
    headers = {"Authorization": f"OAuth {value}"}
    fields = ["ym:s:visitID", "ym:s:clientID", "ym:s:dateTime", "ym:s:goalsID",
              "ym:s:lastsignAdvEngine", "ym:s:lastsignDirectClickOrder"]
    params = urlencode({"date1": START, "date2": END, "source": "visits",
                        "fields": ",".join(fields), "attribution": "LASTSIGN"})

    def get(path):
        return request(sources.opener, "GET", root + path, headers)

    def exact(job):
        return (job.get("date1") == START and job.get("date2") == END
                and job.get("source") == "visits" and job.get("fields") == fields
                and (job.get("attribution") or "LASTSIGN") == "LASTSIGN")

    all_jobs = json.loads(get("logrequests")).get("requests", [])
    matches = [job for job in all_jobs if exact(job)]
    jobs = [job for job in matches if job.get("status") in ("created", "processed")]
    if jobs:
        job = max(jobs, key=lambda value: int(value["request_id"]))
    elif matches:
        return [], {"status": "matching_export_terminal"}
    else:
        return [], {"status": "exact_export_unavailable"}
    request_id = str(job.get("request_id", ""))
    if not re.fullmatch(r"[1-9][0-9]{0,16}", request_id):
        return [], {"status": "export_receipt_invalid"}
    path = "logrequest/" + request_id
    for _ in range(10):
        if job.get("status") != "created":
            break
        time.sleep(8)
        job = json.loads(get(path))["log_request"]
    if job.get("status") != "processed":
        return [], {"status": str(job.get("status", "unknown")), "export_id": request_id}
    if not exact(job):
        return [], {"status": "export_binding_invalid"}
    parts = job.get("parts", [])
    if not isinstance(parts, list) or not 1 <= len(parts) <= 8:
        return [], {"status": "export_parts_outside_bound"}
    groups, visited = [], set()
    counts = {"total_goal_visits": 0, "direct_goal_visits": 0, "missing_client": 0}
    campaigns = {}
    for part in parts:
        number = part.get("part_number")
        if type(number) is not int or not 0 <= number < 8:
            return [], {"status": "export_part_invalid"}
        tsv = csv.DictReader(io.StringIO(get(path + f"/part/{number}/download").decode("utf-8-sig")), delimiter="\t")
        if tsv.fieldnames != fields:
            return [], {"status": "export_fields_mismatch"}
        for row in tsv:
            visit = row[fields[0]]
            if visit in visited or len(visited) >= 3000:
                return [], {"status": "export_duplicate_or_row_bound"}
            visited.add(visit)
            goals = {int(g) for g in re.findall(r"[0-9]+", row[fields[3]])}
            if 681019917 not in goals:
                continue
            counts["total_goal_visits"] += 1
            engine = re.sub(r"[^a-z]", "", row[fields[4]].lower())
            direct = engine in ("yandexdirect", "yadirect")
            campaign_id = row[fields[5]] or ""
            if not direct and not re.fullmatch(r"[1-9][0-9]{0,14}", campaign_id):
                continue
            counts["direct_goal_visits"] += 1
            if re.fullmatch(r"[1-9][0-9]{0,14}", campaign_id):
                campaigns[campaign_id] = campaigns.get(campaign_id, 0) + 1
            cid = row[fields[1]]
            if not re.fullmatch(r"[1-9][0-9]{0,20}", cid or ""):
                counts["missing_client"] += 1
                continue
            stamp = datetime.fromisoformat(row[fields[2]]).replace(
                tzinfo=datetime.fromisoformat("2026-12-01T00:00:00+03:00").tzinfo)
            groups.append({"client_id": cid, "started_unix": int(stamp.timestamp()), "units": 1, "campaign_id": campaign_id})
    status = "cohort_identified" if counts["direct_goal_visits"] == 12 else "export_cohort_differs"
    return (groups if status == "cohort_identified" else []), {"status": status, "export_id": request_id,
             **counts, "goal_visits_by_campaign": campaigns, "scanned_visit_rows": len(visited)}


def main():
    report = {"start": START, "end": END, "access": server_access()}
    env = ROOT / ".env"
    if Path.cwd().resolve() != ROOT or ROOT.resolve() != ROOT or env.is_symlink() or env.stat().st_size>65536:
        return report | {"status": "PARTIAL", "reason": "server_root_unverified"}
    config = dotenv_values(env, interpolate=False)
    value = config.get("YANDEX_OAUTH_TOKEN")
    report["legacy_integration_read_only_setting"] = str(config.get("READ_ONLY")).lower() == "true"
    if not value or not report["legacy_integration_read_only_setting"]:
        return report | {"status": "PARTIAL", "reason": "server_read_scope_unavailable"}
    php = base64.b64decode("ZGVjbGFyZShzdHJpY3RfdHlwZXM9MSk7CmluaV9zZXQoJ2Rpc3BsYXlfZXJyb3JzJywnMCcpOwppbmlfc2V0KCdsb2dfZXJyb3JzJywnMCcpOwpvYl9zdGFydCgpOwokb3V0PVsnc3RhdGUnPT4ndW5hdmFpbGFibGUnLCdzdGFnZSc9PidpbnB1dCddOwokcGRvPW51bGw7CnRyeSB7CiAgICAkcGFja2V0PWpzb25fZGVjb2RlKChzdHJpbmcpc3RyZWFtX2dldF9jb250ZW50cyhTVERJTiwzMjc2OCksdHJ1ZSwxNixKU09OX1RIUk9XX09OX0VSUk9SKTsKICAgICRjb2hvcnQ9JHBhY2tldFsndmlzaXRzJ10/P251bGw7CiAgICAkaWRzPVsnNzE2MjA4OTQzJywnNzE2MTgyNDM3J107CiAgICBpZighaXNfYXJyYXkoJGNvaG9ydCl8fGNvdW50KCRjb2hvcnQpIT09MTIpdGhyb3cgbmV3IFJ1bnRpbWVFeGNlcHRpb24oKTsKICAgICRhcHA9Jy92YXIvd3d3L2FueXRvb3VyL2RhdGEvd3d3L2FwcC5hbnl0b291ci5ydSc7CiAgICAkb3V0WydzdGFnZSddPSdib290c3RyYXAnOwogICAgaWYocmVhbHBhdGgoJGFwcCkhPT0kYXBwfHwhY2hkaXIoJGFwcCkpdGhyb3cgbmV3IFJ1bnRpbWVFeGNlcHRpb24oKTsKICAgIHJlcXVpcmVfb25jZSAkYXBwLicvY29uZmlnLnBocCc7CiAgICByZXF1aXJlX29uY2UgJGFwcC4nL3NlcnZpY2VzL1Byb2plY3RBY2Nlc3NTZXJ2aWNlLnBocCc7CiAgICByZXF1aXJlX29uY2UgJGFwcC4nL3NlcnZpY2VzL1Byb2plY3RGdW5uZWxFbnRyeS5waHAnOwogICAgcmVxdWlyZV9vbmNlICRhcHAuJy9pbnRlZ3JhdGlvbnMvQXBwbGVTZXJ2aWNlMzlDaGFubmVsVHJhbnNwb3J0LnBocCc7CiAgICByZXF1aXJlX29uY2UgJGFwcC4nL2ludGVncmF0aW9ucy9Qcm9qZWN0TWF4V2ViaG9va1NldHVwLnBocCc7CiAgICByZXF1aXJlX29uY2UgJGFwcC4nL3NlcnZpY2VzL0NvbnZlcnNhdGlvblJlY29yZENsb2NrLnBocCc7CiAgICBQcm9qZWN0QWNjZXNzU2VydmljZTo6aW5pdGlhbGl6ZVJlYWRPbmx5KCk7CiAgICAkcGRvPUNvbnZlcnNhdGlvbkRiOjpjb25uZWN0aW9uKCk7CiAgICAkcGRvLT5leGVjKCdTRVQgVFJBTlNBQ1RJT04gSVNPTEFUSU9OIExFVkVMIFJFUEVBVEFCTEUgUkVBRCcpOwogICAgJHBkby0+ZXhlYygnU0VUIFRSQU5TQUNUSU9OIFJFQUQgT05MWScpOwogICAgJHBkby0+YmVnaW5UcmFuc2FjdGlvbigpOwogICAgJHF1ZXJ5PXN0YXRpYyBmdW5jdGlvbihzdHJpbmcgJHNxbCxhcnJheSAkYXJncz1bXSl1c2UoJHBkbyk6YXJyYXl7CiAgICAgICAgJHN0YXRlbWVudD0kcGRvLT5wcmVwYXJlKCRzcWwpOyRzdGF0ZW1lbnQtPmV4ZWN1dGUoJGFyZ3MpOwogICAgICAgIHJldHVybiAkc3RhdGVtZW50LT5mZXRjaEFsbChQRE86OkZFVENIX0FTU09DKTsKICAgIH07CiAgICAkb3V0WydzdGFnZSddPSdjb2hvcnQnOwogICAgJHNjb3BlZD0kcXVlcnkoIlNFTEVDVCAvKisgTUFYX0VYRUNVVElPTl9USU1FKDE4MDApICovIHZpc2l0X2lkLHZpc2l0X2F0X3VuaXgsY2xpZW50X2lkLAogICAgICAgIGNhbXBhaWduX2lkLHBvc3RfcmVmLG9mZmVyX3JlZixjb250ZXh0X2pzb24gRlJPTSBhZHZlcnRpc2luZ192aXNpdF9vYnNlcnZhdGlvbnMKICAgICAgICBXSEVSRSBwcm9qZWN0X2tleT0nYXBwbGVzZXJ2aWNlMzknIEFORCBjb3VudGVyX2lkPSc0MjYxMTQ2OScgQU5EIHNvdXJjZV9rZXk9J21heC1taW5pYXBwJwogICAgICAgIEFORCBwbGF0Zm9ybT0nbWF4JyBBTkQgaWRlbnRpdHlfc3RhdHVzPSd2ZXJpZmllZCcgQU5EIGNhbXBhaWduX2lkIElOICg/LD8pCiAgICAgICAgQU5EIHZpc2l0X2F0X3VuaXg+PT8gQU5EIHZpc2l0X2F0X3VuaXg8PwogICAgICAgIE9SREVSIEJZIGlkIExJTUlUIDEwMSIsCiAgICAgICAgWy4uLiRpZHMsc3RydG90aW1lKCcyMDI2LTExLTMwVDIwOjMwOjAwWicpLHN0cnRvdGltZSgnMjAyNi0xMi0wN1QyMTozMDowMFonKV0pOwogICAgaWYoY291bnQoJHNjb3BlZCk+MTAwKXRocm93IG5ldyBSdW50aW1lRXhjZXB0aW9uKCk7CiAgICAkbWF0Y2hlcz1bXTsKICAgICRjYW1wYWlnbnM9YXJyYXlfZmlsbF9rZXlzKCRpZHMsWydwcm92aWRlcl92aXNpdHMnPT4wLCd1bmlxdWVfc2F2ZWRfbGF1bmNoJz0+MCwnYW1iaWd1b3VzX29yX21pc3NpbmcnPT4wLCdwb3N0cyc9PltdXSk7CiAgICBmb3JlYWNoKCRjb2hvcnQgYXMgJHZpc2l0KXsKICAgICAgICAkY2lkPSR2aXNpdFsnY2xpZW50X2lkJ10/P251bGw7JHN0YXJ0PSR2aXNpdFsnc3RhcnRlZF91bml4J10/P251bGw7JGNhbXBhaWduPShzdHJpbmcpKCR2aXNpdFsnY2FtcGFpZ25faWQnXT8/JycpOwogICAgICAgIGlmKCFpc19zdHJpbmcoJGNpZCl8fCFwcmVnX21hdGNoKCcvXEFbMS05XVswLTldezAsMjB9XHovRCcsJGNpZCl8fCFpc19pbnQoJHN0YXJ0KQogICAgICAgICAgICB8fCFpbl9hcnJheSgkY2FtcGFpZ24sJGlkcyx0cnVlKXx8KCR2aXNpdFsndW5pdHMnXT8/bnVsbCkhPT0xKXRocm93IG5ldyBSdW50aW1lRXhjZXB0aW9uKCk7CiAgICAgICAgJGNhbXBhaWduc1skY2FtcGFpZ25dWydwcm92aWRlcl92aXNpdHMnXSsrOwogICAgICAgICRyb3dzPVtdOwogICAgICAgIGZvcmVhY2goJHNjb3BlZCBhcyAkcm93KXsKICAgICAgICAgICAgaWYoJHJvd1snY2xpZW50X2lkJ109PT0kY2lkJiYoc3RyaW5nKSRyb3dbJ2NhbXBhaWduX2lkJ109PT0kY2FtcGFpZ24KICAgICAgICAgICAgICAgICYmKGludCkkcm93Wyd2aXNpdF9hdF91bml4J10+PSRzdGFydC0zMCYmKGludCkkcm93Wyd2aXNpdF9hdF91bml4J108PSRzdGFydCsxODAwKXsKICAgICAgICAgICAgICAgICRyb3dzWyRyb3dbJ3Zpc2l0X2lkJ11dPSRyb3c7CiAgICAgICAgICAgIH0KICAgICAgICB9CiAgICAgICAgaWYoY291bnQoJHJvd3MpIT09MSl7JGNhbXBhaWduc1skY2FtcGFpZ25dWydhbWJpZ3VvdXNfb3JfbWlzc2luZyddKys7Y29udGludWU7fQogICAgICAgICRyb3c9cmVzZXQoJHJvd3MpOyR0YWc9JHJvd1sncG9zdF9yZWYnXTsKICAgICAgICBpZighaXNfc3RyaW5nKCR0YWcpfHwhcHJlZ19tYXRjaCgnL1xBW2Etel1bYS16MC05Xy1dezAsNTV9XHovRCcsJHRhZykpdGhyb3cgbmV3IFJ1bnRpbWVFeGNlcHRpb24oKTsKICAgICAgICAkY2FtcGFpZ25zWyRjYW1wYWlnbl1bJ3VuaXF1ZV9zYXZlZF9sYXVuY2gnXSsrOwogICAgICAgICRjYW1wYWlnbnNbJGNhbXBhaWduXVsncG9zdHMnXVskdGFnXT0oJGNhbXBhaWduc1skY2FtcGFpZ25dWydwb3N0cyddWyR0YWddPz8wKSsxOwogICAgICAgICRtYXRjaGVzWyR0YWddWyRyb3dbJ3Zpc2l0X2lkJ11dPSRyb3c7CiAgICB9CiAgICAkb3V0WydjYW1wYWlnbnMnXT0kY2FtcGFpZ25zOwogICAgJG91dFsnZGlzdGluY3Rfc2lnbmVkX2xhdW5jaGVzJ109YXJyYXlfc3VtKGFycmF5X21hcCgnY291bnQnLCRtYXRjaGVzKSk7CiAgICAkb3V0WydzdGFnZSddPSdyZXNvbHZlX3Bvc3RzJzsKICAgICRjb25uPVByb2plY3RNYXhDb25uZWN0aW9uOjpyZXNvbHZlKCdhcHBsZXNlcnZpY2UzOScpOwogICAgaWYoJGNvbm49PT1udWxsfHwkY29ubi0+Ym90S2V5KCkhPT1Qcm9qZWN0TWF4V2ViaG9va1NldHVwOjpCT1QpdGhyb3cgbmV3IFJ1bnRpbWVFeGNlcHRpb24oKTsKICAgICRzZXR0aW5ncz1Qcm9qZWN0RnVubmVsU2V0dGluZ3M6OmxvYWQoJGNvbm4pOwogICAgaWYoJHNldHRpbmdzPT09bnVsbHx8JHNldHRpbmdzWydjaGFubmVsX2lkJ10hPT0nLTgwOTE3OTU0OTQ3NzI3Jyl0aHJvdyBuZXcgUnVudGltZUV4Y2VwdGlvbigpOwogICAgJGVudHJ5PW5ldyBQcm9qZWN0RnVubmVsRW50cnkoJHBkbywkY29ubiwkc2V0dGluZ3MpOwogICAgJHdvcms9W107CiAgICBmb3JlYWNoKCRtYXRjaGVzIGFzICR0YWc9PiR0YWdSb3dzKXsKICAgICAgICAkcm93PXJlc2V0KCR0YWdSb3dzKTskZXhwZWN0ZWQ9bnVsbDskbWlkPW51bGw7CiAgICAgICAgdHJ5ewogICAgICAgICAgICAkZXhwZWN0ZWQ9JGVudHJ5LT5kZXN0aW5hdGlvbigkdGFnLChzdHJpbmcpJHJvd1snb2ZmZXJfcmVmJ10pOwogICAgICAgICAgICAkc2FtZT10cnVlOwogICAgICAgICAgICBmb3JlYWNoKCR0YWdSb3dzIGFzICRvbGQpewogICAgICAgICAgICAgICAgJGNvbnRleHQ9anNvbl9kZWNvZGUoKHN0cmluZykkb2xkWydjb250ZXh0X2pzb24nXSx0cnVlKTsKICAgICAgICAgICAgICAgICRzYW1lPSRzYW1lJiYoJGNvbnRleHRbJ3Bvc3RfdXJsJ10/P251bGwpPT09JGV4cGVjdGVkWyd1cmwnXQogICAgICAgICAgICAgICAgICAgICYmJG9sZFsnb2ZmZXJfcmVmJ109PT0kZXhwZWN0ZWRbJ29mZmVyX2lkJ107CiAgICAgICAgICAgIH0KICAgICAgICAgICAgJG93bmVyPSRzZXR0aW5nc1sncG9zdHMnXVskdGFnXVsnb3duZXInXT8/Jyc7CiAgICAgICAgICAgIGlmKCRvd25lcj09PSdhcHBsZXNlcnZpY2UzOV9waWxvdCcpewogICAgICAgICAgICAgICAgJHJlZz0kcXVlcnkoIlNFTEVDVCBleHRlcm5hbF9tZXNzYWdlX2lkIEZST00gYXBwbGVzZXJ2aWNlMzlfcGlsb3Rfb3BlcmF0aW9ucwogICAgICAgICAgICAgICAgICAgIFdIRVJFIGNhbXBhaWduX2tleT0nYXBwbGVzZXJ2aWNlMzktcGlsb3QtdjEnIEFORCBwb3N0X2tleT0/IEFORCBvcGVyYXRpb249J2NyZWF0ZScKICAgICAgICAgICAgICAgICAgICBBTkQgc3RhdGU9J3ZlcmlmaWVkJyBBTkQgcHVibGljX3VybD0/IExJTUlUIDIiLFskdGFnLCRleHBlY3RlZFsndXJsJ11dKTsKICAgICAgICAgICAgICAgICRtaWQ9Y291bnQoJHJlZyk9PT0xPyRyZWdbMF1bJ2V4dGVybmFsX21lc3NhZ2VfaWQnXTpudWxsOwogICAgICAgICAgICB9ZWxzZXsKICAgICAgICAgICAgICAgICRyZWc9KG5ldyBDaGFubmVsUG9zdFJlZ2lzdHJ5U2VydmljZSgkcGRvKSktPnB1YmxpY2F0aW9uKCRzZXR0aW5nc1sncG9zdHMnXVskdGFnXVsncHVibGljYXRpb25faWQnXSk7CiAgICAgICAgICAgICAgICAkbWlkPSRyZWdbJ2V4dGVybmFsX21lc3NhZ2VfaWQnXT8/bnVsbDsKICAgICAgICAgICAgfQogICAgICAgICAgICBpZighaXNfc3RyaW5nKCRtaWQpfHwhcHJlZ19tYXRjaCgnL1xBW0EtWmEtejAtOV8uLV17MSwxOTF9XHovRCcsJG1pZCkpJG1pZD1udWxsOwogICAgICAgICAgICAkd29ya1skdGFnXT1bJ3VybCc9PiRleHBlY3RlZFsndXJsJ10sJ21pZCc9PiRtaWQsJ2hpc3RvcmljYWxfdXJsX21hdGNoZXMnPT4kc2FtZSwnb2ZmZXJfaWQnPT4kZXhwZWN0ZWRbJ29mZmVyX2lkJ11dOwogICAgICAgIH1jYXRjaChUaHJvd2FibGUgJGUpeyR3b3JrWyR0YWddPVsnc3RhdHVzJz0+J3B1YmxpY2F0aW9uX3VuYXZhaWxhYmxlJ107fQogICAgfQogICAgJG91dFsnc291cmNlX2VuZHBvaW50X2FjdGl2ZSddPVByb2plY3RNYXhXZWJob29rU2V0dXA6OmFjdGl2ZURpcmVjdG9yeSgkY29ubik7CiAgICAkZXZlbnRzPSRxdWVyeSgiU0VMRUNUIC8qKyBNQVhfRVhFQ1VUSU9OX1RJTUUoMTUwMCkgKi8gZS5wYXlsb2FkX2pzb24KICAgICAgICBGUk9NIGNvbnZlcnNhdGlvbnMgYyBKT0lOIGNvbnZlcnNhdGlvbl9ldmVudHMgZSBPTiBlLmNvbnZlcnNhdGlvbl9pZD1jLmlkIEFORCBlLmV2ZW50X3R5cGU9J2JvdF9zdGFydGVkJwogICAgICAgIFdIRVJFIGMucHJvamVjdF9rZXk9J2FwcGxlc2VydmljZTM5JyBBTkQgYy5jaGFubmVsPSdtYXgnIEFORCBjLmlzX3Rlc3Q9MAogICAgICAgIE9SREVSIEJZIGUuaWQgREVTQyBMSU1JVCA1MDEiKTsKICAgICRzYW1wbGU9Wydyb3dzX29ic2VydmVkJz0+Y291bnQoJGV2ZW50cyksJ2JvdW5kZWQnPT5jb3VudCgkZXZlbnRzKT41MDAsJ3ZlcmlmaWVkX2Nsb2NrX2luX3dlZWsnPT4wLCdyZWNvZ25pemVkX3BheWxvYWRfY2xhc3NfaW5fd2Vlayc9PjBdOwogICAgJGZyb209c3RydG90aW1lKCcyMDI2LTExLTMwVDIxOjAwOjAwWicpOyR1bnRpbD1zdHJ0b3RpbWUoJzIwMjYtMTItMDdUMjE6MDA6MDBaJyk7CiAgICBmb3JlYWNoKGFycmF5X3NsaWNlKCRldmVudHMsMCw1MDApYXMgJHgpewogICAgICAgICR3aGVuPUNvbnZlcnNhdGlvblJlY29yZENsb2NrOjpyZWFkKCR4WydwYXlsb2FkX2pzb24nXSk7CiAgICAgICAgaWYoJHdoZW49PT1udWxsfHwkd2hlbjwkZnJvbXx8JHdoZW4+PSR1bnRpbCljb250aW51ZTsKICAgICAgICAkc2FtcGxlWyd2ZXJpZmllZF9jbG9ja19pbl93ZWVrJ10rKzsKICAgICAgICAkZG9jPWpzb25fZGVjb2RlKChzdHJpbmcpJHhbJ3BheWxvYWRfanNvbiddLHRydWUpOwogICAgICAgIGlmKCgkZG9jWydyZXBhaXJfc3RhcnRfY2xhc3MnXT8/JycpPT09J3JlY29nbml6ZWQnKSRzYW1wbGVbJ3JlY29nbml6ZWRfcGF5bG9hZF9jbGFzc19pbl93ZWVrJ10rKzsKICAgIH0KICAgICRvdXRbJ290aGVyX25hdHVyYWxfYm90X3N0YXJ0cyddPSRzYW1wbGU7CiAgICAkcGRvLT5yb2xsQmFjaygpOwogICAgJG91dFsnc3RhZ2UnXT0nbmF0aXZlX3JlYWRiYWNrJzsKICAgICRhcGk9bmV3IEFwcGxlU2VydmljZTM5Q2hhbm5lbFRyYW5zcG9ydCgkY29ubiwkc2V0dGluZ3NbJ2NoYW5uZWxfaWQnXSk7CiAgICAkbWU9JGFwaS0+bWUoKTsKICAgICRvdXRbJ3Byb3ZpZGVyX2JvdF92ZXJpZmllZCddPUFwcGxlU2VydmljZTM5Q2hhbm5lbFRyYW5zcG9ydDo6YWNjZXB0ZWQoJG1lKQogICAgICAgICYmKCRtZVsnZGF0YSddWyd1c2VybmFtZSddPz9udWxsKT09PSRjb25uLT5ib3RLZXkoKSYmKCRtZVsnZGF0YSddWydpc19ib3QnXT8/bnVsbCk9PT10cnVlOwogICAgJG91dFsncG9zdHMnXT1bXTsKICAgIGZvcmVhY2goJHdvcmsgYXMgJHRhZz0+JGl0ZW0pewogICAgICAgIGlmKCFpc3NldCgkaXRlbVsndXJsJ10pfHwkaXRlbVsnbWlkJ109PT1udWxsKXskb3V0Wydwb3N0cyddWyR0YWddPVsnc3RhdHVzJz0+J25vX2V4YWN0X3B1YmxpY2F0aW9uX2JpbmRpbmcnXTtjb250aW51ZTt9CiAgICAgICAgJHJlc3BvbnNlPSRhcGktPm1lc3NhZ2UoJGl0ZW1bJ21pZCddKTsKICAgICAgICAkcG9zdD0kcmVzcG9uc2VbJ2RhdGEnXVsnbWVzc2FnZSddPz8kcmVzcG9uc2VbJ2RhdGEnXTsKICAgICAgICAkb2s9QXBwbGVTZXJ2aWNlMzlDaGFubmVsVHJhbnNwb3J0OjphY2NlcHRlZCgkcmVzcG9uc2UpCiAgICAgICAgICAgICYmKCRwb3N0Wydib2R5J11bJ21pZCddPz9udWxsKT09PSRpdGVtWydtaWQnXQogICAgICAgICAgICAmJihzdHJpbmcpKCRwb3N0WydyZWNpcGllbnQnXVsnY2hhdF9pZCddPz8nJyk9PT0kc2V0dGluZ3NbJ2NoYW5uZWxfaWQnXQogICAgICAgICAgICAmJigkcG9zdFsndXJsJ10/P251bGwpPT09JGl0ZW1bJ3VybCddOwogICAgICAgICRyZXN1bHQ9WydodHRwJz0+JHJlc3BvbnNlWydodHRwJ10/PzAsJ3N0YXR1cyc9PiRvaz8nb2JzZXJ2ZWQnOiduYXRpdmVfaWRlbnRpdHlfdW52ZXJpZmllZCcsCiAgICAgICAgICAgICdwb3N0X3VybCc9PiRpdGVtWyd1cmwnXSwncG9zdF9zbmFwc2hvdF9hZ3JlZXMnPT4kaXRlbVsnaGlzdG9yaWNhbF91cmxfbWF0Y2hlcyddLCdidXR0b25zJz0+W11dOwogICAgICAgIGlmKCRvaylmb3JlYWNoKCgkcG9zdFsnYm9keSddWydhdHRhY2htZW50cyddPz9bXSlhcyAkYXR0YWNobWVudCl7CiAgICAgICAgICAgIGlmKCgkYXR0YWNobWVudFsndHlwZSddPz8nJykhPT0naW5saW5lX2tleWJvYXJkJyljb250aW51ZTsKICAgICAgICAgICAgZm9yZWFjaCgoJGF0dGFjaG1lbnRbJ3BheWxvYWQnXVsnYnV0dG9ucyddPz9bXSlhcyAkcm93KWZvcmVhY2goJHJvdyBhcyAkYnV0dG9uKXsKICAgICAgICAgICAgICAgICRsaW5rPShzdHJpbmcpKCRidXR0b25bJ3VybCddPz8nJyk7JHBhcnRzPXBhcnNlX3VybCgkbGluayk7CiAgICAgICAgICAgICAgICBpZighaXNfYXJyYXkoJHBhcnRzKSkkcGFydHM9W107CiAgICAgICAgICAgICAgICAkZXhwZWN0ZWQ9J2h0dHBzOi8vbWF4LnJ1LycuJGNvbm4tPmJvdEtleSgpLic/c3RhcnQ9YXMzOV8nLiR0YWc7CiAgICAgICAgICAgICAgICAkdGFyZ2V0SG9zdD0kcGFydHNbJ2hvc3QnXT8/bnVsbDsKICAgICAgICAgICAgICAgICR0YXJnZXRCb3Q9JHRhcmdldEhvc3Q9PT0nbWF4LnJ1JyYmKCRwYXJ0c1sncGF0aCddPz9udWxsKT09PScvJy4kY29ubi0+Ym90S2V5KCk7CiAgICAgICAgICAgICAgICAkZm91bmQ9cHJlZ19tYXRjaCgnL1xBc3RhcnQ9KGFzMzlfW2EtejAtOV8tXSspXHovRCcsKHN0cmluZykoJHBhcnRzWydxdWVyeSddPz8nJyksJG0pPT09MTsKICAgICAgICAgICAgICAgICRwYXlsb2FkPSR0YXJnZXRCb3QmJiRmb3VuZD8kbVsxXTpudWxsOwogICAgICAgICAgICAgICAgJHBhcnNlZD0kcGF5bG9hZD09PW51bGw/bnVsbDpSZXBhaXJQcm9qZWN0U2V0dGluZ3M6OmVudHJ5KCRjb25uLCRwYXlsb2FkKTsKICAgICAgICAgICAgICAgICRyZXN1bHRbJ2J1dHRvbnMnXVtdPVsndHlwZSc9PiRidXR0b25bJ3R5cGUnXT8/bnVsbCwnbGFiZWwnPT4kYnV0dG9uWyd0ZXh0J10/P251bGwsCiAgICAgICAgICAgICAgICAgICAgJ3RhcmdldHNfYXBwbGVfYm90Jz0+JHRhcmdldEJvdCwnc3RhcnRfcGF5bG9hZF9tYXRjaGVzX3Bvc3QnPT4kbGluaz09PSRleHBlY3RlZCwKICAgICAgICAgICAgICAgICAgICAnaGFuZGxlcl9yZWNvZ25pemVzX3BheWxvYWQnPT4kcGFyc2VkIT09bnVsbCwndXJsJz0+JGxpbms9PT0kZXhwZWN0ZWQ/JGxpbms6bnVsbF07CiAgICAgICAgICAgIH0KICAgICAgICB9CiAgICAgICAgJG91dFsncG9zdHMnXVskdGFnXT0kcmVzdWx0OwogICAgfQogICAgJHN1Yj1NYXhUcmFuc3BvcnQ6OndlYmhvb2tSZXF1ZXN0KCRjb25uLT50b2tlbigpLCdHRVQnLCcvc3Vic2NyaXB0aW9ucycsW10sbnVsbCk7CiAgICAkaG9vaz1bJ2h0dHAnPT4kc3ViWydodHRwJ10/PzAsJ2V4cGVjdGVkJz0+MCwnYm90X3N0YXJ0ZWQnPT5mYWxzZSwnbWVzc2FnZV9jcmVhdGVkJz0+ZmFsc2UsJ290aGVyX3VybHMnPT4wXTsKICAgIGZvcmVhY2goJHN1YlsnZGF0YSddWydzdWJzY3JpcHRpb25zJ10/P1tdIGFzICRzdWJzY3JpcHRpb24pewogICAgICAgIGlmKCgkc3Vic2NyaXB0aW9uWyd1cmwnXT8/JycpIT09UHJvamVjdE1heFdlYmhvb2tTZXR1cDo6RVhQRUNURURfVVJMKXskaG9va1snb3RoZXJfdXJscyddKys7Y29udGludWU7fQogICAgICAgICRob29rWydleHBlY3RlZCddKys7CiAgICAgICAgJHR5cGVzPSRzdWJzY3JpcHRpb25bJ3VwZGF0ZV90eXBlcyddPz9bXTsKICAgICAgICAkaG9va1snYm90X3N0YXJ0ZWQnXT1pbl9hcnJheSgnYm90X3N0YXJ0ZWQnLCR0eXBlcyx0cnVlKTsKICAgICAgICAkaG9va1snbWVzc2FnZV9jcmVhdGVkJ109aW5fYXJyYXkoJ21lc3NhZ2VfY3JlYXRlZCcsJHR5cGVzLHRydWUpOwogICAgfQogICAgJG91dFsnd2ViaG9vayddPSRob29rOwogICAgJG91dFsnc3RhdGUnXT0nb2JzZXJ2ZWQnOyRvdXRbJ3N0YWdlJ109J2RvbmUnOwp9Y2F0Y2goVGhyb3dhYmxlICRlKXskb3V0WydlcnJvcl90eXBlJ109JGUgaW5zdGFuY2VvZiBQRE9FeGNlcHRpb24/J2RhdGFiYXNlJzooZ2V0X2NsYXNzKCRlKT09PSdUeXBlRXJyb3InPyd0eXBlJzoncnVudGltZScpO30KZmluYWxseXsKICAgIGlmKCRwZG8gaW5zdGFuY2VvZiBQRE8mJiRwZG8tPmluVHJhbnNhY3Rpb24oKSkkcGRvLT5yb2xsQmFjaygpOwogICAgb2JfZW5kX2NsZWFuKCk7Cn0KZWNobyBqc29uX2VuY29kZSgkb3V0LEpTT05fVEhST1dfT05fRVJST1J8SlNPTl9VTkVTQ0FQRURfVU5JQ09ERXxKU09OX1VORVNDQVBFRF9TTEFTSEVTKTsK").decode()
    php_args = ["/usr/bin/php", "-d", "display_errors=0", "-d", "log_errors=0", "-r", php]
    try:
        cohort, meta = export_visits(Sources(None), value)
        report["metrika"] = meta
    except Unavailable as e:
        report["metrika"] = {"status": "unavailable", "reason": str(e)}
        cohort = []
    except (ValueError, KeyError, TypeError, subprocess.SubprocessError):
        report["metrika"] = {"status": "unavailable", "reason": "cohort_response_invalid"}
        cohort = []
    result = subprocess.run(["/usr/bin/php", "-d", "display_errors=0", "-d", "log_errors=0",
                             "-r", php], input=json.dumps({"visits": cohort}), text=True,
                            capture_output=True, timeout=30)
    report["trace"] = json.loads(result.stdout) if result.returncode == 0 else {"database": "unavailable"}
    report["status"] = "COLLECTED" if report["trace"].get("state") == "observed" and cohort else "PARTIAL"
    return report


print(json.dumps(main(), ensure_ascii=False, allow_nan=False))
