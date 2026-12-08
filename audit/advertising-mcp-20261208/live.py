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


def visits(sources, value, candidates):
    fields = ["ym:s:clientID", "ym:s:dateTime"]
    metric = "ym:s:goal681019917visits"
    filter_ = "ym:s:lastsignAdvEngine=='ya_direct'"
    if not candidates or len(candidates)>30:
        raise Unavailable("private_candidate_bound")
    filter_ += " AND (" + " OR ".join("ym:s:clientID=='" + item + "'" for item in candidates) + ")"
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
    return (groups if total == [observed] and observed <= 12 else []), meta


class ExistingReadPath(Sources):
    def __init__(self, value):
        super().__init__(None)
        self.value = value

    def direct_headers(self, login):
        return {"Authorization": f"Bearer {self.value}", "Client-Login": login,
                "Content-Type": "application/json; charset=utf-8", "Accept-Language": "en"}


def campaign_reports(value, candidate_ids):
    sources = ExistingReadPath(value)
    campaign = {"client_login": "anytour2024tp", "campaign_ids": [715826855]}
    outcome = {}
    try:
        queries, partial = sources.direct_report(campaign, "search_queries", START, END)
        stats, stats_partial = sources.direct_report(campaign, "campaigns", START, END)
        search_cost = sum((Decimal(item["Cost"]) for item in stats if item["AdNetworkType"] == "SEARCH"), Decimal(0))
        query_cost = sum((Decimal(row["Cost"]) for row in queries), Decimal(0))
        outcome["anytour_query"] = {"rows": len(queries), "partial": partial,
                                   "clicks": sum(int(row["Clicks"]) for row in queries),
                                   "query_cost": str(query_cost), "search_cost": str(search_cost),
                                   "search_cost_complete": not stats_partial}
    except (Unavailable, KeyError, ValueError, TypeError, ArithmeticError) as e:
        outcome["anytour_query"] = {"error": str(e) if isinstance(e, Unavailable) else "report_invalid"}
    if candidate_ids:
        try:
            rows, partial = sources.campaigns({"client_login": "anytour2024tp", "campaign_ids": candidate_ids})
            outcome["apple_candidates"] = {"present_in_checked_account": [
                {"id": row["Id"], "counter_bound": any(
                    42611469 in ((row.get(k) or {}).get("CounterIds") or {}).get("Items", [])
                    for k in ("TextCampaign", "UnifiedCampaign")
                )} for row in rows
            ], "response_partial": partial}
        except (Unavailable, KeyError, ValueError, TypeError) as e:
            outcome["apple_candidates"] = {"error": str(e) if isinstance(e, Unavailable) else "candidate_read_invalid"}
    return outcome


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
    php = base64.b64decode("ZGVjbGFyZShzdHJpY3RfdHlwZXM9MSk7CmluaV9zZXQoJ2Rpc3BsYXlfZXJyb3JzJywnMCcpOwppbmlfc2V0KCdsb2dfZXJyb3JzJywnMCcpOwokbGV2ZWw9b2JfZ2V0X2xldmVsKCk7Cm9iX3N0YXJ0KCk7CiRvdXQ9WydkYXRhYmFzZSc9Pid1bmF2YWlsYWJsZSddOwp0cnkgewogICAgJHBhY2tldD1qc29uX2RlY29kZSgoc3RyaW5nKXN0cmVhbV9nZXRfY29udGVudHMoU1RESU4sMzI3NjgpLHRydWUsMTYsSlNPTl9USFJPV19PTl9FUlJPUik7CiAgICAkY29ob3J0PSRwYWNrZXRbJ3Zpc2l0cyddPz9bXTsKICAgIGlmKCFpc19hcnJheSgkY29ob3J0KXx8Y291bnQoJGNvaG9ydCk+NDgpdGhyb3cgbmV3IFJ1bnRpbWVFeGNlcHRpb24oJ2ludmFsaWRfY29ob3J0Jyk7CiAgICAkYXBwPScvdmFyL3d3dy9hbnl0b291ci9kYXRhL3d3dy9hcHAuYW55dG9vdXIucnUnOwogICAgaWYocmVhbHBhdGgoJGFwcCkhPT0kYXBwfHwhY2hkaXIoJGFwcCkpdGhyb3cgbmV3IFJ1bnRpbWVFeGNlcHRpb24oJ2FwcF9wYXRoJyk7CiAgICByZXF1aXJlICRhcHAuJy9jb25maWcucGhwJzsKICAgIHJlcXVpcmVfb25jZSAkYXBwLicvc2VydmljZXMvUHJvamVjdEFjY2Vzc1NlcnZpY2UucGhwJzsKICAgIFByb2plY3RBY2Nlc3NTZXJ2aWNlOjppbml0aWFsaXplUmVhZE9ubHkoKTsKICAgICRwZG89Q29udmVyc2F0aW9uRGI6OmNvbm5lY3Rpb24oKTsKICAgICRwZG8tPmV4ZWMoJ1NFVCBUUkFOU0FDVElPTiBJU09MQVRJT04gTEVWRUwgUkVQRUFUQUJMRSBSRUFEJyk7CiAgICAkcGRvLT5leGVjKCdTRVQgVFJBTlNBQ1RJT04gUkVBRCBPTkxZJyk7CiAgICAkcGRvLT5iZWdpblRyYW5zYWN0aW9uKCk7CiAgICAkcm93cz1zdGF0aWMgZnVuY3Rpb24oc3RyaW5nICRzcWwsYXJyYXkgJGFyZ3MpdXNlKCRwZG8pOmFycmF5ewogICAgICAgICRxdWVyeT0kcGRvLT5wcmVwYXJlKCRzcWwpOwogICAgICAgICRxdWVyeS0+ZXhlY3V0ZSgkYXJncyk7CiAgICAgICAgcmV0dXJuICRxdWVyeS0+ZmV0Y2hBbGwoUERPOjpGRVRDSF9BU1NPQyk7CiAgICB9OwogICAgJHRyYWNrPSRyb3dzKCJTRUxFQ1QgLyorIE1BWF9FWEVDVVRJT05fVElNRSgxODAwKSAqLyB2aXNpdF9pZCx2aXNpdF9hdF91bml4LGNsaWVudF9pZCwKICAgICAgICBleHRlcm5hbF91c2VyX2lkLGlkZW50aXR5X3N0YXR1cyxwbGF0Zm9ybSxzb3VyY2Vfa2V5LGNhbXBhaWduX2lkLHBvc3RfcmVmLAogICAgICAgIENBU0UgV0hFTiB5Y2xpZCBJUyBOVUxMIE9SIHljbGlkPScnIFRIRU4gMCBFTFNFIDEgRU5EIEFTIHBhaWRfbWFyawogICAgICAgIEZST00gYWR2ZXJ0aXNpbmdfdmlzaXRfb2JzZXJ2YXRpb25zIFdIRVJFIHByb2plY3Rfa2V5PSdhcHBsZXNlcnZpY2UzOScKICAgICAgICBBTkQgY291bnRlcl9pZD0nNDI2MTE0NjknIEFORCAoKHNvdXJjZV9rZXk9J21heC1taW5pYXBwJyBBTkQgcGxhdGZvcm09J21heCcpCiAgICAgICAgT1IgKHNvdXJjZV9rZXk9J2FwcGxlLXRnLW1pbmlhcHAnIEFORCBwbGF0Zm9ybT0ndGVsZWdyYW0nKSkgQU5EIHZpc2l0X2F0X3VuaXg+PT8gQU5EIHZpc2l0X2F0X3VuaXg8PwogICAgICAgIE9SREVSIEJZIGlkIExJTUlUIDEwMDEiLFtzdHJ0b3RpbWUoJzIwMjYtMTEtMzBUMjA6MzA6MDBaJyksc3RydG90aW1lKCcyMDI2LTEyLTA3VDIxOjMwOjAwWicpXSk7CiAgICBpZihjb3VudCgkdHJhY2spPjEwMDApdGhyb3cgbmV3IFJ1bnRpbWVFeGNlcHRpb24oJ29ic2VydmF0aW9uc19saW1pdGVkJyk7CiAgICBpZigoJHBhY2tldFsnb3BlcmF0aW9uJ10/P251bGwpPT09J3ByaXZhdGVfY2FuZGlkYXRlcycpewogICAgICAgICRjbGllbnRzPWFycmF5X3ZhbHVlcyhhcnJheV91bmlxdWUoYXJyYXlfZmlsdGVyKGFycmF5X2NvbHVtbigkdHJhY2ssJ2NsaWVudF9pZCcpLHN0YXRpYyBmbigkaWQpPT5pc19zdHJpbmcoJGlkKSYmcHJlZ19tYXRjaCgnL1xBWzEtOV1bMC05XXswLDIwfVx6L0QnLCRpZCkpKSk7CiAgICAgICAgJHBkby0+cm9sbEJhY2soKTsKICAgICAgICB3aGlsZShvYl9nZXRfbGV2ZWwoKT4kbGV2ZWwpb2JfZW5kX2NsZWFuKCk7CiAgICAgICAgZWNobyBqc29uX2VuY29kZShbJ3ByaXZhdGVfY2xpZW50X2lkcyc9PiRjbGllbnRzXSxKU09OX1RIUk9XX09OX0VSUk9SKTsKICAgICAgICBleGl0OwogICAgfQogICAgJG9icz1bXTskY2FtcGFpZ25JZHM9W107CiAgICBmb3JlYWNoKCR0cmFjayBhcyAkcm93KXsKICAgICAgICAkcGxhdGZvcm09JHJvd1sncGxhdGZvcm0nXTsKICAgICAgICBpZigkcm93WydpZGVudGl0eV9zdGF0dXMnXT09PSd2ZXJpZmllZCcmJihpbnQpJHJvd1sncGFpZF9tYXJrJ109PT0xCiAgICAgICAgICAgICYmcHJlZ19tYXRjaCgnL1xBWzEtOV1bMC05XXswLDE1fVx6L0QnLChzdHJpbmcpJHJvd1snY2FtcGFpZ25faWQnXSkpJGNhbXBhaWduSWRzWyhzdHJpbmcpJHJvd1snY2FtcGFpZ25faWQnXV09dHJ1ZTsKICAgICAgICBpZighaXNzZXQoJG9ic1skcGxhdGZvcm1dKSkkb2JzWyRwbGF0Zm9ybV09Wydyb3dzJz0+MCwndmVyaWZpZWQnPT4wLCd3aXRoX2NsaWVudCc9PjAsJ3dpdGhfeWNsaWQnPT4wXTsKICAgICAgICAkb2JzWyRwbGF0Zm9ybV1bJ3Jvd3MnXSsrOwogICAgICAgICRvYnNbJHBsYXRmb3JtXVsndmVyaWZpZWQnXSs9KGludCkoJHJvd1snaWRlbnRpdHlfc3RhdHVzJ109PT0ndmVyaWZpZWQnKTsKICAgICAgICAkb2JzWyRwbGF0Zm9ybV1bJ3dpdGhfY2xpZW50J10rPShpbnQpKCRyb3dbJ2NsaWVudF9pZCddIT09JycmJiRyb3dbJ2NsaWVudF9pZCddIT09bnVsbCk7CiAgICAgICAgJG9ic1skcGxhdGZvcm1dWyd3aXRoX3ljbGlkJ10rPShpbnQpJHJvd1sncGFpZF9tYXJrJ107CiAgICB9CiAgICAkY291bnRzPWFycmF5X2ZpbGxfa2V5cyhbJ3Zpc2l0cycsJ3NhbWVfY2xpZW50X29ic2VydmVkJywndW5pcXVlX25lYXJieV9vYnNlcnZhdGlvbicsJ2FtYmlndW91c19vYnNlcnZhdGlvbicsCiAgICAgICAgJ3ZlcmlmaWVkX3VuaXF1ZV9vYnNlcnZhdGlvbicsJ29ic2VydmVkX21heCcsJ29ic2VydmVkX3RlbGVncmFtJywnbWF0Y2hpbmdfZGlhbG9ndWVfaWRlbnRpdHknLAogICAgICAgICduYXRpdmVfc3RhcnRfb25faWRlbnRpdHknLCdleGFjdF9mdW5uZWxfdmlzaXRfbGluaycsJ2xpbmtlZF9oYW5kb2ZmJywnbGlua2VkX21hbmFnZXJfcmVwbHknLCdsaW5rZWRfZm9yZWNhc3QnXSwwKTsKICAgICRkZXRhaWxzPVtdOwogICAgZm9yZWFjaCgkY29ob3J0IGFzICRpPT4kdmlzaXQpewogICAgICAgICRjbGllbnQ9JHZpc2l0WydjbGllbnRfaWQnXT8/bnVsbDskc3RhcnQ9JHZpc2l0WydzdGFydGVkX3VuaXgnXT8/bnVsbDsKICAgICAgICAkdW5pdHM9JHZpc2l0Wyd1bml0cyddPz9udWxsOwogICAgICAgIGlmKCFpc19zdHJpbmcoJGNsaWVudCl8fCFwcmVnX21hdGNoKCcvXEFbMS05XVswLTldezAsMjB9XHovRCcsJGNsaWVudCl8fCFpc19pbnQoJHN0YXJ0KQogICAgICAgICAgICB8fCFpc19pbnQoJHVuaXRzKXx8JHVuaXRzPDF8fCR1bml0cz40OCl0aHJvdyBuZXcgUnVudGltZUV4Y2VwdGlvbignaW52YWxpZF92aXNpdCcpOwogICAgICAgICRjb3VudHNbJ3Zpc2l0cyddKz0kdW5pdHM7CiAgICAgICAgJHNhbWU9YXJyYXlfdmFsdWVzKGFycmF5X2ZpbHRlcigkdHJhY2ssc3RhdGljIGZuKCRyKT0+JHJbJ2NsaWVudF9pZCddPT09JGNsaWVudCkpOwogICAgICAgIGlmKCRzYW1lKSRjb3VudHNbJ3NhbWVfY2xpZW50X29ic2VydmVkJ10rPSR1bml0czsKICAgICAgICAkY2FuZGlkYXRlcz1bXTsKICAgICAgICBmb3JlYWNoKCRzYW1lIGFzICRyb3cpewogICAgICAgICAgICBpZigoaW50KSRyb3dbJ3Zpc2l0X2F0X3VuaXgnXT49JHN0YXJ0LTMwJiYoaW50KSRyb3dbJ3Zpc2l0X2F0X3VuaXgnXTw9JHN0YXJ0KzE4MDApCiAgICAgICAgICAgICAgICAkY2FuZGlkYXRlc1skcm93WydwbGF0Zm9ybSddLic6Jy4kcm93Wyd2aXNpdF9pZCddXT0kcm93OwogICAgICAgIH0KICAgICAgICAkZGV0YWlsc1skaV09Wyd2aXNpdCc9PiRpKzEsJ3Zpc2l0c19pbl9ncm91cCc9PiR1bml0cywnc2FtZV9jbGllbnQnPT5jb3VudCgkc2FtZSk+MCwKICAgICAgICAgICAgICAgICAgICAgICAnbmVhcmJ5X3VuaXF1ZV9sYXVuY2hlcyc9PmNvdW50KCRjYW5kaWRhdGVzKSwncGxhdGZvcm0nPT5udWxsLCdzdGFnZSc9Pidub19uZWFyYnlfY2xpZW50X21hdGNoJ107CiAgICAgICAgaWYoY291bnQoJGNhbmRpZGF0ZXMpIT09MXx8JHVuaXRzIT09MSl7CiAgICAgICAgICAgIGlmKGNvdW50KCRjYW5kaWRhdGVzKT4xfHwkdW5pdHMhPT0xKXskY291bnRzWydhbWJpZ3VvdXNfb2JzZXJ2YXRpb24nXSs9JHVuaXRzOyRkZXRhaWxzWyRpXVsnc3RhZ2UnXT0nYW1iaWd1b3VzJzt9CiAgICAgICAgICAgIGNvbnRpbnVlOwogICAgICAgIH0KICAgICAgICAkY291bnRzWyd1bmlxdWVfbmVhcmJ5X29ic2VydmF0aW9uJ10rKzsKICAgICAgICAkcm93PXJlc2V0KCRjYW5kaWRhdGVzKTsKICAgICAgICAkcGxhdGZvcm09JHJvd1sncGxhdGZvcm0nXTsKICAgICAgICAkY291bnRzWydvYnNlcnZlZF8nLiRwbGF0Zm9ybV0rKzsKICAgICAgICAkZGV0YWlsc1skaV1bJ3BsYXRmb3JtJ109JHBsYXRmb3JtOwogICAgICAgICRkZXRhaWxzWyRpXVsnc3RhZ2UnXT0ndW5pcXVlX2NsaWVudF9vYnNlcnZhdGlvbic7CiAgICAgICAgaWYoJHJvd1snaWRlbnRpdHlfc3RhdHVzJ10hPT0ndmVyaWZpZWQnfHwkcm93WydleHRlcm5hbF91c2VyX2lkJ109PT0nJyljb250aW51ZTsKICAgICAgICAkY291bnRzWyd2ZXJpZmllZF91bmlxdWVfb2JzZXJ2YXRpb24nXSsrOwogICAgICAgICRvd25lcj0kcm93cygiU0VMRUNUIC8qKyBNQVhfRVhFQ1VUSU9OX1RJTUUoMTIwMCkgKi8gYy5pZAogICAgICAgICAgICBGUk9NIGN1c3RvbWVyX2NoYW5uZWxzIGNjIEpPSU4gY29udmVyc2F0aW9ucyBjIE9OIGNjLmlkPWMuY3VzdG9tZXJfY2hhbm5lbF9pZAogICAgICAgICAgICBBTkQgY2MuY3VzdG9tZXJfaWQ9Yy5jdXN0b21lcl9pZCBBTkQgY2MucHJvamVjdF9rZXk9Yy5wcm9qZWN0X2tleSBBTkQgY2MuY2hhbm5lbD1jLmNoYW5uZWwKICAgICAgICAgICAgQU5EIGNjLmV4dGVybmFsX2NoYXRfaWQ9Yy5leHRlcm5hbF9jaGF0X2lkCiAgICAgICAgICAgIFdIRVJFIGMucHJvamVjdF9rZXk9J2FwcGxlc2VydmljZTM5JyBBTkQgYy5jaGFubmVsPT8gQU5EIGNjLmV4dGVybmFsX3VzZXJfaWQ9PyBBTkQgYy5pc190ZXN0PTAKICAgICAgICAgICAgT1JERVIgQlkgYy5pZCBERVNDIExJTUlUIDMxIixbJHBsYXRmb3JtLCRyb3dbJ2V4dGVybmFsX3VzZXJfaWQnXV0pOwogICAgICAgIGlmKGNvdW50KCRvd25lcik+MzApeyRkZXRhaWxzWyRpXVsnc3RhZ2UnXT0nZGlhbG9ndWVfYm91bmQnO2NvbnRpbnVlO30KICAgICAgICBpZighJG93bmVyKXskZGV0YWlsc1skaV1bJ3N0YWdlJ109J25vX2RpYWxvZ3VlX2lkZW50aXR5Jztjb250aW51ZTt9CiAgICAgICAgJGNvdW50c1snbWF0Y2hpbmdfZGlhbG9ndWVfaWRlbnRpdHknXSsrOwogICAgICAgICRkZXRhaWxzWyRpXVsnc3RhZ2UnXT0nZGlhbG9ndWVfaWRlbnRpdHlfb25seSc7CiAgICAgICAgJGlkPW51bGw7JHN0YXJ0Rm91bmQ9ZmFsc2U7CiAgICAgICAgZm9yZWFjaCgkb3duZXIgYXMgJGNvbnZlcnNhdGlvbil7CiAgICAgICAgICAgICRldmVudHM9JHJvd3MoIlNFTEVDVCAvKisgTUFYX0VYRUNVVElPTl9USU1FKDEyMDApICovIGV2ZW50X3R5cGUscGF5bG9hZF9qc29uIEZST00gY29udmVyc2F0aW9uX2V2ZW50cwogICAgICAgICAgICAgICAgV0hFUkUgY29udmVyc2F0aW9uX2lkPT8gQU5EIGV2ZW50X3R5cGUgSU4gKCdib3Rfc3RhcnRlZCcsJ3Byb2plY3RfZnVubmVsX2VudHJ5JywnYXBwbGVfdGVsZWdyYW1fYWRfZW50cnknKQogICAgICAgICAgICAgICAgQU5EIExFTkdUSChwYXlsb2FkX2pzb24pPD0zMjc2OCBPUkRFUiBCWSBpZCBERVNDIExJTUlUIDEyMCIsWyRjb252ZXJzYXRpb25bJ2lkJ11dKTsKICAgICAgICAgICAgZm9yZWFjaCgkZXZlbnRzIGFzICRldmVudCl7CiAgICAgICAgICAgICAgICAkcGF5bG9hZD1qc29uX2RlY29kZSgoc3RyaW5nKSRldmVudFsncGF5bG9hZF9qc29uJ10sdHJ1ZSk7CiAgICAgICAgICAgICAgICBpZighaXNfYXJyYXkoJHBheWxvYWQpKWNvbnRpbnVlOwogICAgICAgICAgICAgICAgJGNsb2NrPSRwYXlsb2FkWydfcmVjb3JkZWRfY2xvY2snXVsncmVjb3JkZWRfYXRfdW5peCddPz8kcGF5bG9hZFsnX3JlY29yZGVkX2Nsb2NrJ11bJ3VuaXgnXT8/bnVsbDsKICAgICAgICAgICAgICAgIGlmKCRldmVudFsnZXZlbnRfdHlwZSddPT09J2JvdF9zdGFydGVkJyYmaXNfaW50KCRjbG9jaykmJiRjbG9jaz49KGludCkkcm93Wyd2aXNpdF9hdF91bml4J10mJiRjbG9jazw9KGludCkkcm93Wyd2aXNpdF9hdF91bml4J10rODY0MDApCiAgICAgICAgICAgICAgICAgICAgJHN0YXJ0Rm91bmQ9dHJ1ZTsKICAgICAgICAgICAgICAgICRpZHM9JGV2ZW50WydldmVudF90eXBlJ109PT0ncHJvamVjdF9mdW5uZWxfZW50cnknP2FycmF5X2NvbHVtbigkcGF5bG9hZFsnb2JzZXJ2YXRpb25zJ10/P1tdLCd2aXNpdF9pZCcpOihhcnJheSkoJHBheWxvYWRbJ3Zpc2l0X2lkJ10/P1tdKTsKICAgICAgICAgICAgICAgIGlmKGluX2FycmF5KCRyb3dbJ3Zpc2l0X2lkJ10sJGlkcyx0cnVlKSkkaWQ9JGNvbnZlcnNhdGlvblsnaWQnXTsKICAgICAgICAgICAgfQogICAgICAgIH0KICAgICAgICBpZigkc3RhcnRGb3VuZCkkY291bnRzWyduYXRpdmVfc3RhcnRfb25faWRlbnRpdHknXSsrOwogICAgICAgIGlmKCRpZD09PW51bGwpY29udGludWU7CiAgICAgICAgJGNvdW50c1snZXhhY3RfZnVubmVsX3Zpc2l0X2xpbmsnXSsrOwogICAgICAgICRkZXRhaWxzWyRpXVsnc3RhZ2UnXT0nZXhhY3RfZnVubmVsX3Zpc2l0X2xpbmsnOwogICAgICAgICRjb3VudHNbJ2xpbmtlZF9oYW5kb2ZmJ10rPShpbnQpKGJvb2wpJHJvd3MoIlNFTEVDVCAxIEZST00gY29udmVyc2F0aW9uX2V2ZW50cyBXSEVSRSBjb252ZXJzYXRpb25faWQ9PyBBTkQgZXZlbnRfdHlwZT0nd2FpdGluZ19tYW5hZ2VyJyBMSU1JVCAxIixbJGlkXSk7CiAgICAgICAgJGNvdW50c1snbGlua2VkX21hbmFnZXJfcmVwbHknXSs9KGludCkoYm9vbCkkcm93cygiU0VMRUNUIDEgRlJPTSBtZXNzYWdlcyBXSEVSRSBjb252ZXJzYXRpb25faWQ9PyBBTkQgZGlyZWN0aW9uPSdvdXRib3VuZCcgQU5EIHNlbmRlcl90eXBlPSdtYW5hZ2VyJyBMSU1JVCAxIixbJGlkXSk7CiAgICAgICAgJGNvdW50c1snbGlua2VkX2ZvcmVjYXN0J10rPShpbnQpKGJvb2wpJHJvd3MoIlNFTEVDVCAxIEZST00gbWF4X2NoYW5uZWxfY29udmVyc2lvbl9vdXRib3ggV0hFUkUgY29udmVyc2F0aW9uX2lkPT8gQU5EIHByb2plY3Rfa2V5PSdhcHBsZXNlcnZpY2UzOScgQU5EIHRhcmdldD0nZnVubmVsX3ByZWRpY3RpdmVfdmFsdWUnIExJTUlUIDEiLFskaWRdKTsKICAgIH0KICAgICRvdXQ9WydkYXRhYmFzZSc9PidvaycsJ29ic2VydmF0aW9uX3Blcl9wbGF0Zm9ybSc9PiRvYnMsJ2NhbmRpZGF0ZV9jYW1wYWlnbl9pZHMnPT5hcnJheV9rZXlzKCRjYW1wYWlnbklkcyksJ2NvaG9ydCc9PiRjb3VudHMsJ3Jvd3MnPT4kZGV0YWlsc107Cn0gY2F0Y2goVGhyb3dhYmxlICRlKSB7CiAgICAkb3V0PVsnZGF0YWJhc2UnPT4ndW5hdmFpbGFibGUnLCdzdGFnZSc9Pmlzc2V0KCRwZG8pPyhpc3NldCgkdHJhY2spPydhZnRlcl9vYnNlcnZhdGlvbnMnOidvYnNlcnZhdGlvbl9yZWFkJyk6J2Jvb3RzdHJhcCcsCiAgICAgICAgICAnZXJyb3JfZmFtaWx5Jz0+JGUgaW5zdGFuY2VvZiBQRE9FeGNlcHRpb24/J2RhdGFiYXNlX2Vycm9yJzooJGUgaW5zdGFuY2VvZiBSdW50aW1lRXhjZXB0aW9uPydydW50aW1lX2Vycm9yJzonaW52YWxpZF9kYXRhJyldOwp9IGZpbmFsbHkgewogICAgaWYoaXNzZXQoJHBkbykmJiRwZG8tPmluVHJhbnNhY3Rpb24oKSkkcGRvLT5yb2xsQmFjaygpOwogICAgd2hpbGUob2JfZ2V0X2xldmVsKCk+JGxldmVsKW9iX2VuZF9jbGVhbigpOwp9CmVjaG8ganNvbl9lbmNvZGUoJG91dCxKU09OX1RIUk9XX09OX0VSUk9SKTsK").decode()
    php_args = ["/usr/bin/php", "-d", "display_errors=0", "-d", "log_errors=0", "-r", php]
    try:
        private = subprocess.run(php_args, input='{"operation":"private_candidates"}', text=True,
                                 capture_output=True, timeout=25, check=True)
        candidates = json.loads(private.stdout).get("private_client_ids", [])
        if any(not isinstance(item, str) or not item.isdecimal() or len(item)>21 for item in candidates):
            raise Unavailable("invalid_private_candidate")
        cohort, meta = visits(Sources(None), value, candidates)
        meta["private_candidates_checked"] = len(candidates)
        report["metrika"] = {"status": "identified" if cohort else "unverified_cohort", **meta}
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
    report["ad_reports"] = campaign_reports(value, report["trace"].get("candidate_campaign_ids") or [])
    report["status"] = "COLLECTED" if report["trace"].get("database") == "ok" and cohort else "PARTIAL"
    return report


print(json.dumps(main(), ensure_ascii=False, allow_nan=False))
