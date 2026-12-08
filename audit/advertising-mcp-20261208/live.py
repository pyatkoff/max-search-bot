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
            groups.append({"client_id": cid, "started_unix": int(stamp.timestamp()), "units": 1})
    status = "cohort_identified" if counts["direct_goal_visits"] == 12 else "export_cohort_differs"
    return (groups if status == "cohort_identified" else []), {"status": status, "export_id": request_id,
             **counts, "goal_visits_by_campaign": campaigns, "scanned_visit_rows": len(visited)}


class ExistingReadPath(Sources):
    def __init__(self, value):
        super().__init__(None)
        self.value = value

    def direct_headers(self, login):
        return {"Authorization": f"Bearer {self.value}", "Client-Login": login,
                "Content-Type": "application/json; charset=utf-8", "Accept-Language": "en"}


def live_anytour_bindings(value):
    sources = ExistingReadPath(value)
    criteria = {"SelectionCriteria": {"States": ["ON"]}, "FieldNames": ["Id", "State"],
                "TextCampaignFieldNames": ["CounterIds"],
                "UnifiedCampaignFieldNames": ["CounterIds"], "Page": {"Limit": 100}}
    rows, partial = sources.direct_get({"client_login": "anytour2024tp"}, "campaigns", criteria, "Campaigns")
    ids = []
    for row in rows:
        mode = row.get("TextCampaign") or row.get("UnifiedCampaign") or {}
        if 98615635 in (mode.get("CounterIds") or {}).get("Items", []):
            ids.append(row["Id"])
    return {"read_active": len(rows), "matched_counter": len(ids),
            "complete": not partial and len(rows)<100, "campaign_ids": sorted(ids)}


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
    php = base64.b64decode("ZGVjbGFyZShzdHJpY3RfdHlwZXM9MSk7CmluaV9zZXQoJ2Rpc3BsYXlfZXJyb3JzJywnMCcpOwppbmlfc2V0KCdsb2dfZXJyb3JzJywnMCcpOwokbGV2ZWw9b2JfZ2V0X2xldmVsKCk7Cm9iX3N0YXJ0KCk7CiRvdXQ9WydkYXRhYmFzZSc9Pid1bmF2YWlsYWJsZSddOwp0cnkgewogICAgJHBhY2tldD1qc29uX2RlY29kZSgoc3RyaW5nKXN0cmVhbV9nZXRfY29udGVudHMoU1RESU4sMzI3NjgpLHRydWUsMTYsSlNPTl9USFJPV19PTl9FUlJPUik7CiAgICAkY29ob3J0PSRwYWNrZXRbJ3Zpc2l0cyddPz9bXTsKICAgIGlmKCFpc19hcnJheSgkY29ob3J0KXx8Y291bnQoJGNvaG9ydCk+NDgpdGhyb3cgbmV3IFJ1bnRpbWVFeGNlcHRpb24oJ2ludmFsaWRfY29ob3J0Jyk7CiAgICAkYXBwPScvdmFyL3d3dy9hbnl0b291ci9kYXRhL3d3dy9hcHAuYW55dG9vdXIucnUnOwogICAgaWYocmVhbHBhdGgoJGFwcCkhPT0kYXBwfHwhY2hkaXIoJGFwcCkpdGhyb3cgbmV3IFJ1bnRpbWVFeGNlcHRpb24oJ2FwcF9wYXRoJyk7CiAgICByZXF1aXJlICRhcHAuJy9jb25maWcucGhwJzsKICAgIHJlcXVpcmVfb25jZSAkYXBwLicvc2VydmljZXMvUHJvamVjdEFjY2Vzc1NlcnZpY2UucGhwJzsKICAgIFByb2plY3RBY2Nlc3NTZXJ2aWNlOjppbml0aWFsaXplUmVhZE9ubHkoKTsKICAgICRwZG89Q29udmVyc2F0aW9uRGI6OmNvbm5lY3Rpb24oKTsKICAgICRwZG8tPmV4ZWMoJ1NFVCBUUkFOU0FDVElPTiBJU09MQVRJT04gTEVWRUwgUkVQRUFUQUJMRSBSRUFEJyk7CiAgICAkcGRvLT5leGVjKCdTRVQgVFJBTlNBQ1RJT04gUkVBRCBPTkxZJyk7CiAgICAkcGRvLT5iZWdpblRyYW5zYWN0aW9uKCk7CiAgICAkcm93cz1zdGF0aWMgZnVuY3Rpb24oc3RyaW5nICRzcWwsYXJyYXkgJGFyZ3MpdXNlKCRwZG8pOmFycmF5ewogICAgICAgICRxdWVyeT0kcGRvLT5wcmVwYXJlKCRzcWwpOwogICAgICAgICRxdWVyeS0+ZXhlY3V0ZSgkYXJncyk7CiAgICAgICAgcmV0dXJuICRxdWVyeS0+ZmV0Y2hBbGwoUERPOjpGRVRDSF9BU1NPQyk7CiAgICB9OwogICAgJHRyYWNrPSRyb3dzKCJTRUxFQ1QgLyorIE1BWF9FWEVDVVRJT05fVElNRSgxODAwKSAqLyB2aXNpdF9pZCx2aXNpdF9hdF91bml4LGNsaWVudF9pZCwKICAgICAgICBleHRlcm5hbF91c2VyX2lkLGlkZW50aXR5X3N0YXR1cyxwbGF0Zm9ybSxzb3VyY2Vfa2V5LGNhbXBhaWduX2lkLHBvc3RfcmVmLAogICAgICAgIENBU0UgV0hFTiB5Y2xpZCBJUyBOVUxMIE9SIHljbGlkPScnIFRIRU4gMCBFTFNFIDEgRU5EIEFTIHBhaWRfbWFyawogICAgICAgIEZST00gYWR2ZXJ0aXNpbmdfdmlzaXRfb2JzZXJ2YXRpb25zIFdIRVJFIHByb2plY3Rfa2V5PSdhcHBsZXNlcnZpY2UzOScKICAgICAgICBBTkQgY291bnRlcl9pZD0nNDI2MTE0NjknIEFORCAoKHNvdXJjZV9rZXk9J21heC1taW5pYXBwJyBBTkQgcGxhdGZvcm09J21heCcpCiAgICAgICAgT1IgKHNvdXJjZV9rZXk9J2FwcGxlLXRnLW1pbmlhcHAnIEFORCBwbGF0Zm9ybT0ndGVsZWdyYW0nKSkgQU5EIHZpc2l0X2F0X3VuaXg+PT8gQU5EIHZpc2l0X2F0X3VuaXg8PwogICAgICAgIE9SREVSIEJZIGlkIExJTUlUIDEwMDEiLFtzdHJ0b3RpbWUoJzIwMjYtMTEtMzBUMjA6MzA6MDBaJyksc3RydG90aW1lKCcyMDI2LTEyLTA3VDIxOjMwOjAwWicpXSk7CiAgICBpZihjb3VudCgkdHJhY2spPjEwMDApdGhyb3cgbmV3IFJ1bnRpbWVFeGNlcHRpb24oJ29ic2VydmF0aW9uc19saW1pdGVkJyk7CiAgICBpZigoJHBhY2tldFsnb3BlcmF0aW9uJ10/P251bGwpPT09J3ByaXZhdGVfY2FuZGlkYXRlcycpewogICAgICAgICRjbGllbnRzPWFycmF5X3ZhbHVlcyhhcnJheV91bmlxdWUoYXJyYXlfZmlsdGVyKGFycmF5X2NvbHVtbigkdHJhY2ssJ2NsaWVudF9pZCcpLHN0YXRpYyBmbigkaWQpPT5pc19zdHJpbmcoJGlkKSYmcHJlZ19tYXRjaCgnL1xBWzEtOV1bMC05XXswLDIwfVx6L0QnLCRpZCkpKSk7CiAgICAgICAgJHBkby0+cm9sbEJhY2soKTsKICAgICAgICB3aGlsZShvYl9nZXRfbGV2ZWwoKT4kbGV2ZWwpb2JfZW5kX2NsZWFuKCk7CiAgICAgICAgZWNobyBqc29uX2VuY29kZShbJ3ByaXZhdGVfY2xpZW50X2lkcyc9PiRjbGllbnRzXSxKU09OX1RIUk9XX09OX0VSUk9SKTsKICAgICAgICBleGl0OwogICAgfQogICAgJG9icz1bXTskY2FtcGFpZ25JZHM9W107CiAgICBmb3JlYWNoKCR0cmFjayBhcyAkcm93KXsKICAgICAgICAkcGxhdGZvcm09JHJvd1sncGxhdGZvcm0nXTsKICAgICAgICBpZigkcm93WydpZGVudGl0eV9zdGF0dXMnXT09PSd2ZXJpZmllZCcmJihpbnQpJHJvd1sncGFpZF9tYXJrJ109PT0xCiAgICAgICAgICAgICYmcHJlZ19tYXRjaCgnL1xBWzEtOV1bMC05XXswLDE1fVx6L0QnLChzdHJpbmcpJHJvd1snY2FtcGFpZ25faWQnXSkpJGNhbXBhaWduSWRzWyhzdHJpbmcpJHJvd1snY2FtcGFpZ25faWQnXV09dHJ1ZTsKICAgICAgICBpZighaXNzZXQoJG9ic1skcGxhdGZvcm1dKSkkb2JzWyRwbGF0Zm9ybV09Wydyb3dzJz0+MCwndmVyaWZpZWQnPT4wLCd3aXRoX2NsaWVudCc9PjAsJ3dpdGhfeWNsaWQnPT4wXTsKICAgICAgICAkb2JzWyRwbGF0Zm9ybV1bJ3Jvd3MnXSsrOwogICAgICAgICRvYnNbJHBsYXRmb3JtXVsndmVyaWZpZWQnXSs9KGludCkoJHJvd1snaWRlbnRpdHlfc3RhdHVzJ109PT0ndmVyaWZpZWQnKTsKICAgICAgICAkb2JzWyRwbGF0Zm9ybV1bJ3dpdGhfY2xpZW50J10rPShpbnQpKCRyb3dbJ2NsaWVudF9pZCddIT09JycmJiRyb3dbJ2NsaWVudF9pZCddIT09bnVsbCk7CiAgICAgICAgJG9ic1skcGxhdGZvcm1dWyd3aXRoX3ljbGlkJ10rPShpbnQpJHJvd1sncGFpZF9tYXJrJ107CiAgICB9CiAgICAkY291bnRzPWFycmF5X2ZpbGxfa2V5cyhbJ3Zpc2l0cycsJ3NhbWVfY2xpZW50X29ic2VydmVkJywndW5pcXVlX25lYXJieV9vYnNlcnZhdGlvbicsJ2FtYmlndW91c19vYnNlcnZhdGlvbicsCiAgICAgICAgJ3ZlcmlmaWVkX3VuaXF1ZV9vYnNlcnZhdGlvbicsJ29ic2VydmVkX21heCcsJ29ic2VydmVkX3RlbGVncmFtJywnbWF0Y2hpbmdfZGlhbG9ndWVfaWRlbnRpdHknLCdzYW1lX3Byb2plY3RfbmF0aXZlX2NoYXRfcm93JywKICAgICAgICAnbmF0aXZlX3N0YXJ0X29uX2lkZW50aXR5JywnZXhhY3RfZnVubmVsX3Zpc2l0X2xpbmsnLCdsaW5rZWRfaGFuZG9mZicsJ2xpbmtlZF9tYW5hZ2VyX3JlcGx5JywnbGlua2VkX2ZvcmVjYXN0J10sMCk7CiAgICAkZGV0YWlscz1bXTsKICAgIGZvcmVhY2goJGNvaG9ydCBhcyAkaT0+JHZpc2l0KXsKICAgICAgICAkY2xpZW50PSR2aXNpdFsnY2xpZW50X2lkJ10/P251bGw7JHN0YXJ0PSR2aXNpdFsnc3RhcnRlZF91bml4J10/P251bGw7CiAgICAgICAgJHVuaXRzPSR2aXNpdFsndW5pdHMnXT8/bnVsbDsKICAgICAgICBpZighaXNfc3RyaW5nKCRjbGllbnQpfHwhcHJlZ19tYXRjaCgnL1xBWzEtOV1bMC05XXswLDIwfVx6L0QnLCRjbGllbnQpfHwhaXNfaW50KCRzdGFydCkKICAgICAgICAgICAgfHwhaXNfaW50KCR1bml0cyl8fCR1bml0czwxfHwkdW5pdHM+NDgpdGhyb3cgbmV3IFJ1bnRpbWVFeGNlcHRpb24oJ2ludmFsaWRfdmlzaXQnKTsKICAgICAgICAkY291bnRzWyd2aXNpdHMnXSs9JHVuaXRzOwogICAgICAgICRzYW1lPWFycmF5X3ZhbHVlcyhhcnJheV9maWx0ZXIoJHRyYWNrLHN0YXRpYyBmbigkcik9PiRyWydjbGllbnRfaWQnXT09PSRjbGllbnQpKTsKICAgICAgICBpZigkc2FtZSkkY291bnRzWydzYW1lX2NsaWVudF9vYnNlcnZlZCddKz0kdW5pdHM7CiAgICAgICAgJGNhbmRpZGF0ZXM9W107CiAgICAgICAgZm9yZWFjaCgkc2FtZSBhcyAkcm93KXsKICAgICAgICAgICAgaWYoKGludCkkcm93Wyd2aXNpdF9hdF91bml4J10+PSRzdGFydC0zMCYmKGludCkkcm93Wyd2aXNpdF9hdF91bml4J108PSRzdGFydCsxODAwKQogICAgICAgICAgICAgICAgJGNhbmRpZGF0ZXNbJHJvd1sncGxhdGZvcm0nXS4nOicuJHJvd1sndmlzaXRfaWQnXV09JHJvdzsKICAgICAgICB9CiAgICAgICAgJGRldGFpbHNbJGldPVsndmlzaXQnPT4kaSsxLCd2aXNpdHNfaW5fZ3JvdXAnPT4kdW5pdHMsJ3NhbWVfY2xpZW50Jz0+Y291bnQoJHNhbWUpPjAsCiAgICAgICAgICAgICAgICAgICAgICAgJ25lYXJieV91bmlxdWVfbGF1bmNoZXMnPT5jb3VudCgkY2FuZGlkYXRlcyksJ3BsYXRmb3JtJz0+bnVsbCwnc3RhZ2UnPT4nbm9fbmVhcmJ5X2NsaWVudF9tYXRjaCddOwogICAgICAgIGlmKGNvdW50KCRjYW5kaWRhdGVzKSE9PTF8fCR1bml0cyE9PTEpewogICAgICAgICAgICBpZihjb3VudCgkY2FuZGlkYXRlcyk+MXx8JHVuaXRzIT09MSl7JGNvdW50c1snYW1iaWd1b3VzX29ic2VydmF0aW9uJ10rPSR1bml0czskZGV0YWlsc1skaV1bJ3N0YWdlJ109J2FtYmlndW91cyc7fQogICAgICAgICAgICBjb250aW51ZTsKICAgICAgICB9CiAgICAgICAgJGNvdW50c1sndW5pcXVlX25lYXJieV9vYnNlcnZhdGlvbiddKys7CiAgICAgICAgJHJvdz1yZXNldCgkY2FuZGlkYXRlcyk7CiAgICAgICAgJHBsYXRmb3JtPSRyb3dbJ3BsYXRmb3JtJ107CiAgICAgICAgJGNvdW50c1snb2JzZXJ2ZWRfJy4kcGxhdGZvcm1dKys7CiAgICAgICAgJGRldGFpbHNbJGldWydwbGF0Zm9ybSddPSRwbGF0Zm9ybTsKICAgICAgICAkZGV0YWlsc1skaV1bJ3N0YWdlJ109J3VuaXF1ZV9jbGllbnRfb2JzZXJ2YXRpb24nOwogICAgICAgIGlmKCRyb3dbJ2lkZW50aXR5X3N0YXR1cyddIT09J3ZlcmlmaWVkJ3x8JHJvd1snZXh0ZXJuYWxfdXNlcl9pZCddPT09JycpY29udGludWU7CiAgICAgICAgJGNvdW50c1sndmVyaWZpZWRfdW5pcXVlX29ic2VydmF0aW9uJ10rKzsKICAgICAgICAkb3duZXI9JHJvd3MoIlNFTEVDVCAvKisgTUFYX0VYRUNVVElPTl9USU1FKDEyMDApICovIGMuaWQKICAgICAgICAgICAgRlJPTSBjdXN0b21lcl9jaGFubmVscyBjYyBKT0lOIGNvbnZlcnNhdGlvbnMgYyBPTiBjYy5pZD1jLmN1c3RvbWVyX2NoYW5uZWxfaWQKICAgICAgICAgICAgQU5EIGNjLmN1c3RvbWVyX2lkPWMuY3VzdG9tZXJfaWQgQU5EIGNjLnByb2plY3Rfa2V5PWMucHJvamVjdF9rZXkgQU5EIGNjLmNoYW5uZWw9Yy5jaGFubmVsCiAgICAgICAgICAgIEFORCBjYy5leHRlcm5hbF9jaGF0X2lkPWMuZXh0ZXJuYWxfY2hhdF9pZAogICAgICAgICAgICBXSEVSRSBjLnByb2plY3Rfa2V5PSdhcHBsZXNlcnZpY2UzOScgQU5EIGMuY2hhbm5lbD0/IEFORCBjYy5leHRlcm5hbF91c2VyX2lkPT8gQU5EIGMuaXNfdGVzdD0wCiAgICAgICAgICAgIE9SREVSIEJZIGMuaWQgREVTQyBMSU1JVCAzMSIsWyRwbGF0Zm9ybSwkcm93WydleHRlcm5hbF91c2VyX2lkJ11dKTsKICAgICAgICBpZihjb3VudCgkb3duZXIpPjMwKXskZGV0YWlsc1skaV1bJ3N0YWdlJ109J2RpYWxvZ3VlX2JvdW5kJztjb250aW51ZTt9CiAgICAgICAgJG5hdGl2ZUNoYXQ9JHBsYXRmb3JtPT09J21heCc/Jy0nLiRyb3dbJ2V4dGVybmFsX3VzZXJfaWQnXTokcm93WydleHRlcm5hbF91c2VyX2lkJ107CiAgICAgICAgJG5hdGl2ZVJvd3M9JHJvd3MoIlNFTEVDVCAvKisgTUFYX0VYRUNVVElPTl9USU1FKDEwMDApICovIGlkIEZST00gY29udmVyc2F0aW9ucwogICAgICAgICAgICBXSEVSRSBwcm9qZWN0X2tleT0nYXBwbGVzZXJ2aWNlMzknIEFORCBjaGFubmVsPT8gQU5EIGV4dGVybmFsX2NoYXRfaWQ9PyBBTkQgaXNfdGVzdD0wIExJTUlUIDIiLFskcGxhdGZvcm0sJG5hdGl2ZUNoYXRdKTsKICAgICAgICBpZigkbmF0aXZlUm93cykkY291bnRzWydzYW1lX3Byb2plY3RfbmF0aXZlX2NoYXRfcm93J10rKzsKICAgICAgICBpZighJG93bmVyKXskZGV0YWlsc1skaV1bJ3N0YWdlJ109JG5hdGl2ZVJvd3M/J25hdGl2ZV9jaGF0X3dpdGhvdXRfY2Fub25pY2FsX2lkZW50aXR5Jzonbm9fZGlhbG9ndWVfaWRlbnRpdHknO2NvbnRpbnVlO30KICAgICAgICAkY291bnRzWydtYXRjaGluZ19kaWFsb2d1ZV9pZGVudGl0eSddKys7CiAgICAgICAgJGRldGFpbHNbJGldWydzdGFnZSddPSdkaWFsb2d1ZV9pZGVudGl0eV9vbmx5JzsKICAgICAgICAkaWQ9bnVsbDskc3RhcnRGb3VuZD1mYWxzZTsKICAgICAgICBmb3JlYWNoKCRvd25lciBhcyAkY29udmVyc2F0aW9uKXsKICAgICAgICAgICAgJGV2ZW50cz0kcm93cygiU0VMRUNUIC8qKyBNQVhfRVhFQ1VUSU9OX1RJTUUoMTIwMCkgKi8gZXZlbnRfdHlwZSxwYXlsb2FkX2pzb24gRlJPTSBjb252ZXJzYXRpb25fZXZlbnRzCiAgICAgICAgICAgICAgICBXSEVSRSBjb252ZXJzYXRpb25faWQ9PyBBTkQgZXZlbnRfdHlwZSBJTiAoJ2JvdF9zdGFydGVkJywncHJvamVjdF9mdW5uZWxfZW50cnknLCdhcHBsZV90ZWxlZ3JhbV9hZF9lbnRyeScpCiAgICAgICAgICAgICAgICBBTkQgTEVOR1RIKHBheWxvYWRfanNvbik8PTMyNzY4IE9SREVSIEJZIGlkIERFU0MgTElNSVQgMTIwIixbJGNvbnZlcnNhdGlvblsnaWQnXV0pOwogICAgICAgICAgICBmb3JlYWNoKCRldmVudHMgYXMgJGV2ZW50KXsKICAgICAgICAgICAgICAgICRwYXlsb2FkPWpzb25fZGVjb2RlKChzdHJpbmcpJGV2ZW50WydwYXlsb2FkX2pzb24nXSx0cnVlKTsKICAgICAgICAgICAgICAgIGlmKCFpc19hcnJheSgkcGF5bG9hZCkpY29udGludWU7CiAgICAgICAgICAgICAgICAkY2xvY2s9JHBheWxvYWRbJ19yZWNvcmRlZF9jbG9jayddWydyZWNvcmRlZF9hdF91bml4J10/PyRwYXlsb2FkWydfcmVjb3JkZWRfY2xvY2snXVsndW5peCddPz9udWxsOwogICAgICAgICAgICAgICAgaWYoJGV2ZW50WydldmVudF90eXBlJ109PT0nYm90X3N0YXJ0ZWQnJiZpc19pbnQoJGNsb2NrKSYmJGNsb2NrPj0oaW50KSRyb3dbJ3Zpc2l0X2F0X3VuaXgnXSYmJGNsb2NrPD0oaW50KSRyb3dbJ3Zpc2l0X2F0X3VuaXgnXSs4NjQwMCkKICAgICAgICAgICAgICAgICAgICAkc3RhcnRGb3VuZD10cnVlOwogICAgICAgICAgICAgICAgJGlkcz0kZXZlbnRbJ2V2ZW50X3R5cGUnXT09PSdwcm9qZWN0X2Z1bm5lbF9lbnRyeSc/YXJyYXlfY29sdW1uKCRwYXlsb2FkWydvYnNlcnZhdGlvbnMnXT8/W10sJ3Zpc2l0X2lkJyk6KGFycmF5KSgkcGF5bG9hZFsndmlzaXRfaWQnXT8/W10pOwogICAgICAgICAgICAgICAgaWYoaW5fYXJyYXkoJHJvd1sndmlzaXRfaWQnXSwkaWRzLHRydWUpKSRpZD0kY29udmVyc2F0aW9uWydpZCddOwogICAgICAgICAgICB9CiAgICAgICAgfQogICAgICAgIGlmKCRzdGFydEZvdW5kKSRjb3VudHNbJ25hdGl2ZV9zdGFydF9vbl9pZGVudGl0eSddKys7CiAgICAgICAgaWYoJGlkPT09bnVsbCljb250aW51ZTsKICAgICAgICAkY291bnRzWydleGFjdF9mdW5uZWxfdmlzaXRfbGluayddKys7CiAgICAgICAgJGRldGFpbHNbJGldWydzdGFnZSddPSdleGFjdF9mdW5uZWxfdmlzaXRfbGluayc7CiAgICAgICAgJGNvdW50c1snbGlua2VkX2hhbmRvZmYnXSs9KGludCkoYm9vbCkkcm93cygiU0VMRUNUIDEgRlJPTSBjb252ZXJzYXRpb25fZXZlbnRzIFdIRVJFIGNvbnZlcnNhdGlvbl9pZD0/IEFORCBldmVudF90eXBlPSd3YWl0aW5nX21hbmFnZXInIExJTUlUIDEiLFskaWRdKTsKICAgICAgICAkY291bnRzWydsaW5rZWRfbWFuYWdlcl9yZXBseSddKz0oaW50KShib29sKSRyb3dzKCJTRUxFQ1QgMSBGUk9NIG1lc3NhZ2VzIFdIRVJFIGNvbnZlcnNhdGlvbl9pZD0/IEFORCBkaXJlY3Rpb249J291dGJvdW5kJyBBTkQgc2VuZGVyX3R5cGU9J21hbmFnZXInIExJTUlUIDEiLFskaWRdKTsKICAgICAgICAkY291bnRzWydsaW5rZWRfZm9yZWNhc3QnXSs9KGludCkoYm9vbCkkcm93cygiU0VMRUNUIDEgRlJPTSBtYXhfY2hhbm5lbF9jb252ZXJzaW9uX291dGJveCBXSEVSRSBjb252ZXJzYXRpb25faWQ9PyBBTkQgcHJvamVjdF9rZXk9J2FwcGxlc2VydmljZTM5JyBBTkQgdGFyZ2V0PSdmdW5uZWxfcHJlZGljdGl2ZV92YWx1ZScgTElNSVQgMSIsWyRpZF0pOwogICAgfQogICAgJG91dD1bJ2RhdGFiYXNlJz0+J29rJywnb2JzZXJ2YXRpb25fcGVyX3BsYXRmb3JtJz0+JG9icywnY2FuZGlkYXRlX2NhbXBhaWduX2lkcyc9PmFycmF5X2tleXMoJGNhbXBhaWduSWRzKSwnY29ob3J0Jz0+JGNvdW50cywncm93cyc9PiRkZXRhaWxzXTsKfSBjYXRjaChUaHJvd2FibGUgJGUpIHsKICAgICRvdXQ9WydkYXRhYmFzZSc9Pid1bmF2YWlsYWJsZScsJ3N0YWdlJz0+aXNzZXQoJHBkbyk/KGlzc2V0KCR0cmFjayk/J2FmdGVyX29ic2VydmF0aW9ucyc6J29ic2VydmF0aW9uX3JlYWQnKTonYm9vdHN0cmFwJywKICAgICAgICAgICdlcnJvcl9mYW1pbHknPT4kZSBpbnN0YW5jZW9mIFBET0V4Y2VwdGlvbj8nZGF0YWJhc2VfZXJyb3InOigkZSBpbnN0YW5jZW9mIFJ1bnRpbWVFeGNlcHRpb24/J3J1bnRpbWVfZXJyb3InOidpbnZhbGlkX2RhdGEnKV07Cn0gZmluYWxseSB7CiAgICBpZihpc3NldCgkcGRvKSYmJHBkby0+aW5UcmFuc2FjdGlvbigpKSRwZG8tPnJvbGxCYWNrKCk7CiAgICB3aGlsZShvYl9nZXRfbGV2ZWwoKT4kbGV2ZWwpb2JfZW5kX2NsZWFuKCk7Cn0KZWNobyBqc29uX2VuY29kZSgkb3V0LEpTT05fVEhST1dfT05fRVJST1IpOwo=").decode()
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
    try:
        report["anytour_campaign_bindings"] = live_anytour_bindings(value)
    except (Unavailable, KeyError, ValueError, TypeError):
        report["anytour_campaign_bindings"] = {"status": "unavailable"}
    ledger = subprocess.run(["/usr/bin/php", "-d", "display_errors=0", "-d", "log_errors=0", "-r",
    """
        ob_start();$code='unavailable';
        try{
            $root='/var/www/anytoour/data/www/app.anytoour.ru';
            chdir($root);
            require $root.'/config.php';
            require_once $root.'/services/ProjectAccessService.php';
            require_once $root.'/services/ModeledConversionDeliveryRegistry.php';
            ProjectAccessService::initializeReadOnly();
            $pdo=ConversationDb::connection();
            $pdo->exec('SET TRANSACTION READ ONLY');$pdo->beginTransaction();
            try{
                $source=ModeledConversionDeliveryRegistry::sourceSql(true);
                $statement=$pdo->query('SELECT /*+ MAX_EXECUTION_TIME(2000) */ COUNT(*) FROM (SELECT o.id '.$source.' LIMIT 4097) admitted');
                $code=(string)$statement->fetchColumn();
            }finally{$pdo->rollBack();}
        }catch(Throwable $e){}
        ob_end_clean();echo $code;
    """], text=True, capture_output=True, timeout=20)
    report["anytour_visit_ledger_count_with_4097_sentinel"] = int(ledger.stdout) if ledger.stdout.isdecimal() else None
    report["status"] = "COLLECTED" if report["trace"].get("database") == "ok" and cohort else "PARTIAL"
    return report


print(json.dumps(main(), ensure_ascii=False, allow_nan=False))
