import base64
from datetime import datetime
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


def visits(sources, value):
    fields = ["ym:s:clientID", "ym:s:dateTime"]
    metric = "ym:s:goal681019917visits"
    filter_ = "ym:s:lastsignAdvEngine=='ya_direct'"
    params = {"ids": 42611469, "date1": START, "date2": END, "accuracy": "full",
              "dimensions": ",".join(fields), "metrics": metric, "filters": filter_, "sort": "-" + metric, "limit": 49}
    response = request(sources.opener, "GET", METRIKA + "/stat/v1/data?" + urlencode(params),
                       {"Authorization": f"OAuth {value}"})
    body = json.loads(response)
    query = body.get("query", {})
    if not isinstance(query, dict) or body.get("sampled") is not False:
        raise Unavailable("cohort_sampled_or_unverified")
    if query.get("dimensions") != fields or query.get("metrics") != [metric] or str(query.get("filters", "")).strip() != filter_:
        raise Unavailable("cohort_filter_unverified")
    groups = []
    for row in body["data"]:
        units, = row["metrics"]
        if not isinstance(units, (int, float)) or units < 0 or units != int(units):
            raise Unavailable("cohort_units_invalid")
        if units == 0:
            continue
        cid, stamp = [d["name"] for d in row["dimensions"]]
        parsed = datetime.fromisoformat(stamp).replace(tzinfo=datetime.fromisoformat("2026-12-01T00:00:00+03:00").tzinfo)
        groups.append({"client_id": cid, "started_unix": int(parsed.timestamp()), "units": int(units)})
    total = body.get("totals")
    observed = sum(row["units"] for row in groups)
    meta = {"visible_goal_visits": observed, "total_metric": total, "reported_rows": body.get("total_rows"),
            "returned_rows": len(body["data"]), "goal_groups": len(groups)}
    return (groups if total == [observed] and observed == 12 else []), meta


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
    try:
        cohort, meta = visits(Sources(None), value)
        report["metrika"] = {"status": "identified" if cohort else "unverified_cohort", **meta}
    except Unavailable as e:
        report["metrika"] = {"status": "unavailable", "reason": str(e)}
        cohort = []
    except (ValueError, KeyError, TypeError):
        report["metrika"] = {"status": "unavailable", "reason": "cohort_response_invalid"}
        cohort = []
    php = base64.b64decode("ZGVjbGFyZShzdHJpY3RfdHlwZXM9MSk7CmluaV9zZXQoJ2Rpc3BsYXlfZXJyb3JzJywnMCcpOwppbmlfc2V0KCdsb2dfZXJyb3JzJywnMCcpOwokbGV2ZWw9b2JfZ2V0X2xldmVsKCk7Cm9iX3N0YXJ0KCk7CiRvdXQ9WydkYXRhYmFzZSc9Pid1bmF2YWlsYWJsZSddOwp0cnkgewogICAgJHBhY2tldD1qc29uX2RlY29kZSgoc3RyaW5nKXN0cmVhbV9nZXRfY29udGVudHMoU1RESU4sMzI3NjgpLHRydWUsMTYsSlNPTl9USFJPV19PTl9FUlJPUik7CiAgICAkY29ob3J0PSRwYWNrZXRbJ3Zpc2l0cyddPz9bXTsKICAgIGlmKCFpc19hcnJheSgkY29ob3J0KXx8Y291bnQoJGNvaG9ydCk+NDgpdGhyb3cgbmV3IFJ1bnRpbWVFeGNlcHRpb24oJ2ludmFsaWRfY29ob3J0Jyk7CiAgICAkYXBwPScvdmFyL3d3dy9hbnl0b291ci9kYXRhL3d3dy9hcHAuYW55dG9vdXIucnUnOwogICAgaWYocmVhbHBhdGgoJGFwcCkhPT0kYXBwfHwhY2hkaXIoJGFwcCkpdGhyb3cgbmV3IFJ1bnRpbWVFeGNlcHRpb24oJ2FwcF9wYXRoJyk7CiAgICByZXF1aXJlICRhcHAuJy9jb25maWcucGhwJzsKICAgIHJlcXVpcmVfb25jZSAkYXBwLicvc2VydmljZXMvUHJvamVjdEFjY2Vzc1NlcnZpY2UucGhwJzsKICAgIFByb2plY3RBY2Nlc3NTZXJ2aWNlOjppbml0aWFsaXplUmVhZE9ubHkoKTsKICAgICRwZG89Q29udmVyc2F0aW9uRGI6OmNvbm5lY3Rpb24oKTsKICAgICRwZG8tPmV4ZWMoJ1NFVCBUUkFOU0FDVElPTiBJU09MQVRJT04gTEVWRUwgUkVQRUFUQUJMRSBSRUFEJyk7CiAgICAkcGRvLT5leGVjKCdTRVQgVFJBTlNBQ1RJT04gUkVBRCBPTkxZJyk7CiAgICAkcGRvLT5iZWdpblRyYW5zYWN0aW9uKCk7CiAgICAkcm93cz1zdGF0aWMgZnVuY3Rpb24oc3RyaW5nICRzcWwsYXJyYXkgJGFyZ3MpdXNlKCRwZG8pOmFycmF5ewogICAgICAgICRxdWVyeT0kcGRvLT5wcmVwYXJlKCRzcWwpOwogICAgICAgICRxdWVyeS0+ZXhlY3V0ZSgkYXJncyk7CiAgICAgICAgcmV0dXJuICRxdWVyeS0+ZmV0Y2hBbGwoUERPOjpGRVRDSF9BU1NPQyk7CiAgICB9OwogICAgJHRyYWNrPSRyb3dzKCJTRUxFQ1QgLyorIE1BWF9FWEVDVVRJT05fVElNRSgxODAwKSAqLyB2aXNpdF9pZCx2aXNpdF9hdF91bml4LGNsaWVudF9pZCwKICAgICAgICBleHRlcm5hbF91c2VyX2lkLGlkZW50aXR5X3N0YXR1cyxwbGF0Zm9ybSxzb3VyY2Vfa2V5LGNhbXBhaWduX2lkLHBvc3RfcmVmLAogICAgICAgIENBU0UgV0hFTiB5Y2xpZCBJUyBOVUxMIE9SIHljbGlkPScnIFRIRU4gMCBFTFNFIDEgRU5EIEFTIHBhaWRfbWFyawogICAgICAgIEZST00gYWR2ZXJ0aXNpbmdfdmlzaXRfb2JzZXJ2YXRpb25zIFdIRVJFIHByb2plY3Rfa2V5PSdhcHBsZXNlcnZpY2UzOScKICAgICAgICBBTkQgY291bnRlcl9pZD0nNDI2MTE0NjknIEFORCAoKHNvdXJjZV9rZXk9J21heC1taW5pYXBwJyBBTkQgcGxhdGZvcm09J21heCcpCiAgICAgICAgT1IgKHNvdXJjZV9rZXk9J2FwcGxlLXRnLW1pbmlhcHAnIEFORCBwbGF0Zm9ybT0ndGVsZWdyYW0nKSkgQU5EIHZpc2l0X2F0X3VuaXg+PT8gQU5EIHZpc2l0X2F0X3VuaXg8PwogICAgICAgIE9SREVSIEJZIGlkIExJTUlUIDEwMDEiLFtzdHJ0b3RpbWUoJzIwMjYtMTEtMzBUMjA6MzA6MDBaJyksc3RydG90aW1lKCcyMDI2LTEyLTA3VDIxOjMwOjAwWicpXSk7CiAgICBpZihjb3VudCgkdHJhY2spPjEwMDApdGhyb3cgbmV3IFJ1bnRpbWVFeGNlcHRpb24oJ29ic2VydmF0aW9uc19saW1pdGVkJyk7CiAgICAkb2JzPVtdOwogICAgZm9yZWFjaCgkdHJhY2sgYXMgJHJvdyl7CiAgICAgICAgJHBsYXRmb3JtPSRyb3dbJ3BsYXRmb3JtJ107CiAgICAgICAgaWYoIWlzc2V0KCRvYnNbJHBsYXRmb3JtXSkpJG9ic1skcGxhdGZvcm1dPVsncm93cyc9PjAsJ3ZlcmlmaWVkJz0+MCwnd2l0aF9jbGllbnQnPT4wLCd3aXRoX3ljbGlkJz0+MF07CiAgICAgICAgJG9ic1skcGxhdGZvcm1dWydyb3dzJ10rKzsKICAgICAgICAkb2JzWyRwbGF0Zm9ybV1bJ3ZlcmlmaWVkJ10rPShpbnQpKCRyb3dbJ2lkZW50aXR5X3N0YXR1cyddPT09J3ZlcmlmaWVkJyk7CiAgICAgICAgJG9ic1skcGxhdGZvcm1dWyd3aXRoX2NsaWVudCddKz0oaW50KSgkcm93WydjbGllbnRfaWQnXSE9PScnJiYkcm93WydjbGllbnRfaWQnXSE9PW51bGwpOwogICAgICAgICRvYnNbJHBsYXRmb3JtXVsnd2l0aF95Y2xpZCddKz0oaW50KSRyb3dbJ3BhaWRfbWFyayddOwogICAgfQogICAgJGNvdW50cz1hcnJheV9maWxsX2tleXMoWyd2aXNpdHMnLCdzYW1lX2NsaWVudF9vYnNlcnZlZCcsJ3VuaXF1ZV9uZWFyYnlfb2JzZXJ2YXRpb24nLCdhbWJpZ3VvdXNfb2JzZXJ2YXRpb24nLAogICAgICAgICd2ZXJpZmllZF91bmlxdWVfb2JzZXJ2YXRpb24nLCdvYnNlcnZlZF9tYXgnLCdvYnNlcnZlZF90ZWxlZ3JhbScsJ21hdGNoaW5nX2RpYWxvZ3VlX2lkZW50aXR5JywKICAgICAgICAnbmF0aXZlX3N0YXJ0X29uX2lkZW50aXR5JywnZXhhY3RfZnVubmVsX3Zpc2l0X2xpbmsnLCdsaW5rZWRfaGFuZG9mZicsJ2xpbmtlZF9tYW5hZ2VyX3JlcGx5JywnbGlua2VkX2ZvcmVjYXN0J10sMCk7CiAgICAkZGV0YWlscz1bXTsKICAgIGZvcmVhY2goJGNvaG9ydCBhcyAkaT0+JHZpc2l0KXsKICAgICAgICAkY2xpZW50PSR2aXNpdFsnY2xpZW50X2lkJ10/P251bGw7JHN0YXJ0PSR2aXNpdFsnc3RhcnRlZF91bml4J10/P251bGw7CiAgICAgICAgJHVuaXRzPSR2aXNpdFsndW5pdHMnXT8/bnVsbDsKICAgICAgICBpZighaXNfc3RyaW5nKCRjbGllbnQpfHwhcHJlZ19tYXRjaCgnL1xBWzEtOV1bMC05XXswLDIwfVx6L0QnLCRjbGllbnQpfHwhaXNfaW50KCRzdGFydCkKICAgICAgICAgICAgfHwhaXNfaW50KCR1bml0cyl8fCR1bml0czwxfHwkdW5pdHM+NDgpdGhyb3cgbmV3IFJ1bnRpbWVFeGNlcHRpb24oJ2ludmFsaWRfdmlzaXQnKTsKICAgICAgICAkY291bnRzWyd2aXNpdHMnXSs9JHVuaXRzOwogICAgICAgICRzYW1lPWFycmF5X3ZhbHVlcyhhcnJheV9maWx0ZXIoJHRyYWNrLHN0YXRpYyBmbigkcik9PiRyWydjbGllbnRfaWQnXT09PSRjbGllbnQpKTsKICAgICAgICBpZigkc2FtZSkkY291bnRzWydzYW1lX2NsaWVudF9vYnNlcnZlZCddKz0kdW5pdHM7CiAgICAgICAgJGNhbmRpZGF0ZXM9W107CiAgICAgICAgZm9yZWFjaCgkc2FtZSBhcyAkcm93KXsKICAgICAgICAgICAgaWYoKGludCkkcm93Wyd2aXNpdF9hdF91bml4J10+PSRzdGFydC0zMCYmKGludCkkcm93Wyd2aXNpdF9hdF91bml4J108PSRzdGFydCsxODAwKQogICAgICAgICAgICAgICAgJGNhbmRpZGF0ZXNbJHJvd1sncGxhdGZvcm0nXS4nOicuJHJvd1sndmlzaXRfaWQnXV09JHJvdzsKICAgICAgICB9CiAgICAgICAgJGRldGFpbHNbJGldPVsndmlzaXQnPT4kaSsxLCd2aXNpdHNfaW5fZ3JvdXAnPT4kdW5pdHMsJ3NhbWVfY2xpZW50Jz0+Y291bnQoJHNhbWUpPjAsCiAgICAgICAgICAgICAgICAgICAgICAgJ25lYXJieV91bmlxdWVfbGF1bmNoZXMnPT5jb3VudCgkY2FuZGlkYXRlcyksJ3BsYXRmb3JtJz0+bnVsbCwnc3RhZ2UnPT4nbm9fbmVhcmJ5X2NsaWVudF9tYXRjaCddOwogICAgICAgIGlmKGNvdW50KCRjYW5kaWRhdGVzKSE9PTF8fCR1bml0cyE9PTEpewogICAgICAgICAgICBpZihjb3VudCgkY2FuZGlkYXRlcyk+MXx8JHVuaXRzIT09MSl7JGNvdW50c1snYW1iaWd1b3VzX29ic2VydmF0aW9uJ10rPSR1bml0czskZGV0YWlsc1skaV1bJ3N0YWdlJ109J2FtYmlndW91cyc7fQogICAgICAgICAgICBjb250aW51ZTsKICAgICAgICB9CiAgICAgICAgJGNvdW50c1sndW5pcXVlX25lYXJieV9vYnNlcnZhdGlvbiddKys7CiAgICAgICAgJHJvdz1yZXNldCgkY2FuZGlkYXRlcyk7CiAgICAgICAgJHBsYXRmb3JtPSRyb3dbJ3BsYXRmb3JtJ107CiAgICAgICAgJGNvdW50c1snb2JzZXJ2ZWRfJy4kcGxhdGZvcm1dKys7CiAgICAgICAgJGRldGFpbHNbJGldWydwbGF0Zm9ybSddPSRwbGF0Zm9ybTsKICAgICAgICAkZGV0YWlsc1skaV1bJ3N0YWdlJ109J3VuaXF1ZV9jbGllbnRfb2JzZXJ2YXRpb24nOwogICAgICAgIGlmKCRyb3dbJ2lkZW50aXR5X3N0YXR1cyddIT09J3ZlcmlmaWVkJ3x8JHJvd1snZXh0ZXJuYWxfdXNlcl9pZCddPT09JycpY29udGludWU7CiAgICAgICAgJGNvdW50c1sndmVyaWZpZWRfdW5pcXVlX29ic2VydmF0aW9uJ10rKzsKICAgICAgICAkb3duZXI9JHJvd3MoIlNFTEVDVCAvKisgTUFYX0VYRUNVVElPTl9USU1FKDEyMDApICovIGMuaWQKICAgICAgICAgICAgRlJPTSBjdXN0b21lcl9jaGFubmVscyBjYyBKT0lOIGNvbnZlcnNhdGlvbnMgYyBPTiBjYy5pZD1jLmN1c3RvbWVyX2NoYW5uZWxfaWQKICAgICAgICAgICAgQU5EIGNjLmN1c3RvbWVyX2lkPWMuY3VzdG9tZXJfaWQgQU5EIGNjLnByb2plY3Rfa2V5PWMucHJvamVjdF9rZXkgQU5EIGNjLmNoYW5uZWw9Yy5jaGFubmVsCiAgICAgICAgICAgIEFORCBjYy5leHRlcm5hbF9jaGF0X2lkPWMuZXh0ZXJuYWxfY2hhdF9pZAogICAgICAgICAgICBXSEVSRSBjLnByb2plY3Rfa2V5PSdhcHBsZXNlcnZpY2UzOScgQU5EIGMuY2hhbm5lbD0/IEFORCBjYy5leHRlcm5hbF91c2VyX2lkPT8gQU5EIGMuaXNfdGVzdD0wCiAgICAgICAgICAgIE9SREVSIEJZIGMuaWQgREVTQyBMSU1JVCAzMSIsWyRwbGF0Zm9ybSwkcm93WydleHRlcm5hbF91c2VyX2lkJ11dKTsKICAgICAgICBpZihjb3VudCgkb3duZXIpPjMwKXskZGV0YWlsc1skaV1bJ3N0YWdlJ109J2RpYWxvZ3VlX2JvdW5kJztjb250aW51ZTt9CiAgICAgICAgaWYoISRvd25lcil7JGRldGFpbHNbJGldWydzdGFnZSddPSdub19kaWFsb2d1ZV9pZGVudGl0eSc7Y29udGludWU7fQogICAgICAgICRjb3VudHNbJ21hdGNoaW5nX2RpYWxvZ3VlX2lkZW50aXR5J10rKzsKICAgICAgICAkZGV0YWlsc1skaV1bJ3N0YWdlJ109J2RpYWxvZ3VlX2lkZW50aXR5X29ubHknOwogICAgICAgICRpZD1udWxsOyRzdGFydEZvdW5kPWZhbHNlOwogICAgICAgIGZvcmVhY2goJG93bmVyIGFzICRjb252ZXJzYXRpb24pewogICAgICAgICAgICAkZXZlbnRzPSRyb3dzKCJTRUxFQ1QgLyorIE1BWF9FWEVDVVRJT05fVElNRSgxMjAwKSAqLyBldmVudF90eXBlLHBheWxvYWRfanNvbiBGUk9NIGNvbnZlcnNhdGlvbl9ldmVudHMKICAgICAgICAgICAgICAgIFdIRVJFIGNvbnZlcnNhdGlvbl9pZD0/IEFORCBldmVudF90eXBlIElOICgnYm90X3N0YXJ0ZWQnLCdwcm9qZWN0X2Z1bm5lbF9lbnRyeScsJ2FwcGxlX3RlbGVncmFtX2FkX2VudHJ5JykKICAgICAgICAgICAgICAgIEFORCBMRU5HVEgocGF5bG9hZF9qc29uKTw9MzI3NjggT1JERVIgQlkgaWQgREVTQyBMSU1JVCAxMjAiLFskY29udmVyc2F0aW9uWydpZCddXSk7CiAgICAgICAgICAgIGZvcmVhY2goJGV2ZW50cyBhcyAkZXZlbnQpewogICAgICAgICAgICAgICAgJHBheWxvYWQ9anNvbl9kZWNvZGUoKHN0cmluZykkZXZlbnRbJ3BheWxvYWRfanNvbiddLHRydWUpOwogICAgICAgICAgICAgICAgaWYoIWlzX2FycmF5KCRwYXlsb2FkKSljb250aW51ZTsKICAgICAgICAgICAgICAgICRjbG9jaz0kcGF5bG9hZFsnX3JlY29yZGVkX2Nsb2NrJ11bJ3JlY29yZGVkX2F0X3VuaXgnXT8/JHBheWxvYWRbJ19yZWNvcmRlZF9jbG9jayddWyd1bml4J10/P251bGw7CiAgICAgICAgICAgICAgICBpZigkZXZlbnRbJ2V2ZW50X3R5cGUnXT09PSdib3Rfc3RhcnRlZCcmJmlzX2ludCgkY2xvY2spJiYkY2xvY2s+PShpbnQpJHJvd1sndmlzaXRfYXRfdW5peCddJiYkY2xvY2s8PShpbnQpJHJvd1sndmlzaXRfYXRfdW5peCddKzg2NDAwKQogICAgICAgICAgICAgICAgICAgICRzdGFydEZvdW5kPXRydWU7CiAgICAgICAgICAgICAgICAkaWRzPSRldmVudFsnZXZlbnRfdHlwZSddPT09J3Byb2plY3RfZnVubmVsX2VudHJ5Jz9hcnJheV9jb2x1bW4oJHBheWxvYWRbJ29ic2VydmF0aW9ucyddPz9bXSwndmlzaXRfaWQnKTooYXJyYXkpKCRwYXlsb2FkWyd2aXNpdF9pZCddPz9bXSk7CiAgICAgICAgICAgICAgICBpZihpbl9hcnJheSgkcm93Wyd2aXNpdF9pZCddLCRpZHMsdHJ1ZSkpJGlkPSRjb252ZXJzYXRpb25bJ2lkJ107CiAgICAgICAgICAgIH0KICAgICAgICB9CiAgICAgICAgaWYoJHN0YXJ0Rm91bmQpJGNvdW50c1snbmF0aXZlX3N0YXJ0X29uX2lkZW50aXR5J10rKzsKICAgICAgICBpZigkaWQ9PT1udWxsKWNvbnRpbnVlOwogICAgICAgICRjb3VudHNbJ2V4YWN0X2Z1bm5lbF92aXNpdF9saW5rJ10rKzsKICAgICAgICAkZGV0YWlsc1skaV1bJ3N0YWdlJ109J2V4YWN0X2Z1bm5lbF92aXNpdF9saW5rJzsKICAgICAgICAkY291bnRzWydsaW5rZWRfaGFuZG9mZiddKz0oaW50KShib29sKSRyb3dzKCJTRUxFQ1QgMSBGUk9NIGNvbnZlcnNhdGlvbl9ldmVudHMgV0hFUkUgY29udmVyc2F0aW9uX2lkPT8gQU5EIGV2ZW50X3R5cGU9J3dhaXRpbmdfbWFuYWdlcicgTElNSVQgMSIsWyRpZF0pOwogICAgICAgICRjb3VudHNbJ2xpbmtlZF9tYW5hZ2VyX3JlcGx5J10rPShpbnQpKGJvb2wpJHJvd3MoIlNFTEVDVCAxIEZST00gbWVzc2FnZXMgV0hFUkUgY29udmVyc2F0aW9uX2lkPT8gQU5EIGRpcmVjdGlvbj0nb3V0Ym91bmQnIEFORCBzZW5kZXJfdHlwZT0nbWFuYWdlcicgTElNSVQgMSIsWyRpZF0pOwogICAgICAgICRjb3VudHNbJ2xpbmtlZF9mb3JlY2FzdCddKz0oaW50KShib29sKSRyb3dzKCJTRUxFQ1QgMSBGUk9NIG1heF9jaGFubmVsX2NvbnZlcnNpb25fb3V0Ym94IFdIRVJFIGNvbnZlcnNhdGlvbl9pZD0/IEFORCBwcm9qZWN0X2tleT0nYXBwbGVzZXJ2aWNlMzknIEFORCB0YXJnZXQ9J2Z1bm5lbF9wcmVkaWN0aXZlX3ZhbHVlJyBMSU1JVCAxIixbJGlkXSk7CiAgICB9CiAgICAkb3V0PVsnZGF0YWJhc2UnPT4nb2snLCdvYnNlcnZhdGlvbl9wZXJfcGxhdGZvcm0nPT4kb2JzLCdjb2hvcnQnPT4kY291bnRzLCdyb3dzJz0+JGRldGFpbHNdOwp9IGNhdGNoKFRocm93YWJsZSAkZSkgewogICAgJG91dD1bJ2RhdGFiYXNlJz0+J3VuYXZhaWxhYmxlJywnc3RhZ2UnPT5pc3NldCgkcGRvKT8oaXNzZXQoJHRyYWNrKT8nYWZ0ZXJfb2JzZXJ2YXRpb25zJzonb2JzZXJ2YXRpb25fcmVhZCcpOidib290c3RyYXAnLAogICAgICAgICAgJ2Vycm9yX2ZhbWlseSc9PiRlIGluc3RhbmNlb2YgUERPRXhjZXB0aW9uPydkYXRhYmFzZV9lcnJvcic6KCRlIGluc3RhbmNlb2YgUnVudGltZUV4Y2VwdGlvbj8ncnVudGltZV9lcnJvcic6J2ludmFsaWRfZGF0YScpXTsKfSBmaW5hbGx5IHsKICAgIGlmKGlzc2V0KCRwZG8pJiYkcGRvLT5pblRyYW5zYWN0aW9uKCkpJHBkby0+cm9sbEJhY2soKTsKICAgIHdoaWxlKG9iX2dldF9sZXZlbCgpPiRsZXZlbClvYl9lbmRfY2xlYW4oKTsKfQplY2hvIGpzb25fZW5jb2RlKCRvdXQsSlNPTl9USFJPV19PTl9FUlJPUik7Cg==").decode()
    result = subprocess.run(["/usr/bin/php", "-d", "display_errors=0", "-d", "log_errors=0",
                             "-r", php], input=json.dumps({"visits": cohort}), text=True,
                            capture_output=True, timeout=30)
    report["trace"] = json.loads(result.stdout) if result.returncode == 0 else {"database": "unavailable"}
    draft = subprocess.run(["/usr/bin/php", "-d", "display_errors=0", "-d", "log_errors=0", "-r",
    """
        ob_start();$code='unknown';
        try{
            $root='/var/www/anytoour/data/www/app.anytoour.ru';
            chdir($root);
            require $root.'/config.php';
            require_once $root.'/services/ProjectAccessService.php';
            require_once $root.'/services/ModeledConversionVisitProof.php';
            ProjectAccessService::initializeReadOnly();
            $pdo=ConversationDb::connection();
            $pdo->exec('SET TRANSACTION READ ONLY');$pdo->beginTransaction();
            try{
                require_once $root.'/services/ModeledConversionDeliveryRegistry.php';
                $rows=ModeledConversionVisitProof::ledger($pdo);
                $code='ledger_rows_'.count($rows);
            }finally{$pdo->rollBack();}
        }catch(Throwable $e){
            $code=$e->getMessage()==='verification_ledger_bound'?'verification_ledger_bound':'other';
        }
        ob_end_clean();echo $code;
    """], text=True, capture_output=True, timeout=20)
    import re
    report["anytour_visit_proof"] = draft.stdout if re.fullmatch(r"verification_ledger_bound|ledger_rows_[0-9]{1,4}|other", draft.stdout) else "unavailable"
    report["status"] = "COLLECTED" if report["trace"].get("database") == "ok" and cohort else "PARTIAL"
    return report


print(json.dumps(main(), ensure_ascii=False, allow_nan=False))
