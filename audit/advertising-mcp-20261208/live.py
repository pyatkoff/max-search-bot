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


def pilot_campaign(sources):
    campaign = {"client_login": "anytour2024tp", "campaign_ids": [714260445]}
    sections = {}
    try:
        settings, incomplete = sources.campaigns(campaign)
        if incomplete or len(settings) != 1 or settings[0].get("Id") != 714260445:
            raise Unavailable("pilot_campaign_scope_unverified")
        account_row = settings[0]
        specific = account_row.get("TextCampaign") or account_row.get("UnifiedCampaign") or {}
        if 98615635 not in specific.get("CounterIds", {}).get("Items", []):
            raise Unavailable("pilot_counter_binding_unverified")
        sections["settings"] = {
            "id": account_row["Id"], "state": account_row.get("State"),
            "attribution": specific.get("AttributionModel"),
            "priority_goals": [it.get("GoalId") for it in
                               (specific.get("PriorityGoals") or {}).get("Items", [])],
            "campaign_negatives": len((account_row.get("NegativeKeywords") or {}).get("Items", [])),
            "excluded_sites": len((account_row.get("ExcludedSites") or {}).get("Items", [])),
        }
    except (Unavailable, ValueError, KeyError, TypeError, ArithmeticError, AttributeError) as exc:
        return {"error": str(exc) if isinstance(exc, Unavailable) else "pilot_configuration_invalid"}
    for kind in ("search_queries", "network_placements"):
        try:
            rows, partial = sources.direct_report(campaign, kind, START, END)
            grouped = {}
            dimension = "Query" if kind == "search_queries" else "Placement"
            for row in rows:
                value = row[dimension][:180]
                clicks, cost = grouped.get(value, (0, Decimal(0)))
                grouped[value] = clicks + int(row["Clicks"]), cost + Decimal(row["Cost"])
            rank = sorted(grouped.items(), key=lambda item: (-item[1][1], item[0]))[:5]
            sections[kind] = {"partial": partial, "rows": len(rows),
                              "clicks": sum(c for c, _ in grouped.values()),
                              "cost_rub_vat": str(sum((v for _, v in grouped.values()), Decimal(0))),
                              "top": [{"name": value, "clicks": clicks, "cost_rub_vat": str(cost)}
                                      for value, (clicks, cost) in rank]}
        except (Unavailable, ValueError, KeyError, TypeError, ArithmeticError) as exc:
            sections[kind] = {"error": str(exc) if isinstance(exc, Unavailable) else "pilot_report_invalid"}
    return sections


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
    result["pilot"] = pilot_campaign(sources)
    result["status"] = "PARTIAL" if "error" in result["pilot"] else "COLLECTED"
    return result


result = probe()
print(json.dumps(result, ensure_ascii=False, allow_nan=False))
