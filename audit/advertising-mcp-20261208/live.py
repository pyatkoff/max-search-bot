"""One fixed read on the established AnyTour server and a bounded MCP smoke."""
import contextlib
import csv
from datetime import datetime, timezone
from decimal import Decimal
import io
import json
from pathlib import Path
import tempfile
import subprocess

from dotenv import dotenv_values
from collect import DIRECT, PROJECTS, Sources, Unavailable, request
from reader import dispatch, save_report

START, END = "2026-12-01", "2026-12-07"
ROOT = Path("/var/www/anytoour/data/www/d.anytoour.ru")
COUNTERS = {
    "anytour": {"counter_id": 98615635, "goal_ids": [678187097, 687941321, 687931224, 696194739]},
    "appleservice39": {"counter_id": 42611469, "goal_ids": [680570232, 681019917]},
}


class ExistingReadPath(Sources):
    def __init__(self, value):
        super().__init__(None)
        self.value = value

    def direct_headers(self, login):
        return {"Authorization": f"Bearer {self.value}", "Client-Login": login,
                "Content-Type": "application/json; charset=utf-8", "Accept-Language": "en"}

    def _metrika_get(self, path, params=None):
        from collect import METRIKA
        from urllib.parse import urlencode
        if path not in ("/stat/v1/data", *[
            f"/management/v1/counter/{p['counter_id']}/goals" for p in COUNTERS.values()
        ]):
            raise Unavailable("invalid_metrika_path")
        raw = request(self.opener, "GET", METRIKA + path +
                      ("?" + urlencode(params) if params else ""),
                      {"Authorization": f"OAuth {self.value}"})
        return json.loads(raw)


def direct_account(client):
    fields = ["AdNetworkType", "Impressions", "Clicks", "Cost"]
    body = {"params": {"SelectionCriteria": {"DateFrom": START, "DateTo": END},
                       "FieldNames": fields, "ReportName": "account_readonly_20261208_week",
                       "ReportType": "ACCOUNT_PERFORMANCE_REPORT",
                       "DateRangeType": "CUSTOM_DATE", "Format": "TSV", "IncludeVAT": "YES"}}
    headers = client.direct_headers("anytour2024tp")
    headers.update({"processingMode": "auto", "returnMoneyInMicros": "false",
                    "skipReportHeader": "true", "skipReportSummary": "true"})
    raw = request(client.opener, "POST", DIRECT + "/json/v5/reports",
                  headers, json.dumps(body).encode(), queued=True)
    parsed = csv.DictReader(io.StringIO(raw.decode("utf-8-sig")), delimiter="\t")
    if parsed.fieldnames != fields:
        raise Unavailable("direct_report_header_mismatch")
    rows = []
    for row in parsed:
        if len(rows) >= 10 or row["AdNetworkType"] not in {"SEARCH", "AD_NETWORK"}:
            raise Unavailable("direct_report_scope_mismatch")
        rows.append({"segment": row["AdNetworkType"], "impressions": int(row["Impressions"]),
                     "clicks": int(row["Clicks"]), "cost_including_vat_rub": str(Decimal(row["Cost"]))})
    return {"scope": "account_not_project", "rows": rows}


def invoke(method, **params):
    return {"jsonrpc": "2.0", "id": 1, "method": method, "params": params}


def probe():
    result = {"status": "PARTIAL", "start": START, "end": END,
              "as_of": datetime.now(timezone.utc).isoformat(), "projects": {}}
    if Path.cwd().resolve() != ROOT or ROOT.resolve() != ROOT:
        result["reason"] = "server_root_mismatch"
        return result
    origin = subprocess.run(['git', '--no-optional-locks', 'config', '--get', 'remote.origin.url'],
                            capture_output=True, text=True, timeout=5)
    if origin.returncode or origin.stdout.strip() not in (
        'git@github.com:pyatkoff/yandex-direct-autopilot.git',
        'https://github.com/pyatkoff/yandex-direct-autopilot.git',
        'https://github.com/pyatkoff/yandex-direct-autopilot',
    ):
        result['reason'] = 'server_repo_unverified'
        return result
    env = ROOT / ".env"
    if env.is_symlink() or not env.is_file() or env.stat().st_size > 65536:
        result["reason"] = "server_config_unavailable"
        return result
    config = dotenv_values(env, interpolate=False)
    if str(config.get("READ_ONLY")).lower() != "true" or not config.get("YANDEX_OAUTH_TOKEN"):
        result["reason"] = "server_read_scope_unavailable"
        return result
    if config.get("YANDEX_DIRECT_CLIENT_LOGIN") not in (None, "", "anytour2024tp"):
        result["reason"] = "configured_account_changed"
        return result
    sources = ExistingReadPath(config["YANDEX_OAUTH_TOKEN"])
    try:
        result["direct_account"] = direct_account(sources)
    except Unavailable as exc:
        result["direct_account"] = {"error": str(exc)}
    except (ValueError, KeyError, TypeError, ArithmeticError):
        result["direct_account"] = {"error": "response_invalid"}
    with tempfile.TemporaryDirectory(prefix="advertising-mcp-smoke-") as work:
        directory = Path(work)
        for key in COUNTERS:
            entry = {"project": key, "report": "metrika", "start": START, "end": END}
            try:
                rows, partial, missing = sources.metrics(COUNTERS[key], START, END)
                snapshot = {**entry, "schema": 1, "coverage": "partial" if partial else "complete",
                            "collected_at": result["as_of"], "summary": {"missing_goals": missing},
                            "rows": rows}
            except Unavailable as exc:
                result["projects"][key] = {"error": str(exc)}
                continue
            except (ValueError, KeyError, TypeError, ArithmeticError):
                result["projects"][key] = {"error": "response_invalid"}
                continue
            save_report(directory, snapshot)
            read = dispatch(invoke("tools/call", name="read_advertising_report",
                                   arguments=entry), directory)
            result["projects"][key] = read.get("result", {}).get("structuredContent", {"error": "mcp_invalid"})
        result["tool_list"] = [t["name"] for t in
                               dispatch(invoke("tools/list"), directory)["result"]["tools"]]
        result["write_call_rejected"] = dispatch(
            invoke("tools/call", name="set_bids"), directory
        )["error"]["code"] == -32602
    if all(v.get("status") == "complete" for v in result["projects"].values()) and "error" not in result["direct_account"]:
        result["status"] = "COLLECTED"
    return result


result = probe()
print(json.dumps(result, ensure_ascii=False, allow_nan=False))
