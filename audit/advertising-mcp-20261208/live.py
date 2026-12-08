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


def active_campaigns(sources):
    account = {"client_login": "anytour2024tp"}
    criteria = {"SelectionCriteria": {"States": ["ON"]}, "FieldNames": ["Id", "State", "Name"],
                "TextCampaignFieldNames": ["CounterIds"],
                "UnifiedCampaignFieldNames": ["CounterIds"], "Page": {"Limit": 100}}
    records, partial = sources.direct_get(account, "campaigns", criteria, "Campaigns")
    if partial or len(records) >= 100:
        raise Unavailable("active_campaign_inventory_partial")
    verified = {}
    for row in records:
        branch = row.get("TextCampaign") or row.get("UnifiedCampaign") or {}
        if 98615635 in (branch.get("CounterIds") or {}).get("Items", []):
            verified[row["Id"]] = row.get("Name", "")[:120]
    stats, partial = sources.direct_report(
        {**account, "campaign_ids": sorted(verified)}, "campaigns", START, END)
    if partial:
        raise Unavailable("campaign_spend_report_partial")
    candidates = {}
    for row in stats:
        cost = Decimal(row["Cost"])
        segment = row["AdNetworkType"]
        previous = candidates.get(segment)
        if cost > 0 and (previous is None or cost > previous[0]):
            candidates[segment] = (cost, int(row["CampaignId"]))
    result = {"active_returned": len(records), "counter_matched": len(verified), "segments": {}}
    for segment in ("SEARCH", "AD_NETWORK"):
        if segment not in candidates:
            continue
        cost, campaign_id = candidates[segment]
        result["segments"][segment] = {
            "id": campaign_id, "name": verified[campaign_id], "segment_cost_including_vat_rub": str(cost),
            "report": pilot_campaign(sources, campaign_id,
                                     "search_queries" if segment == "SEARCH" else "network_placements"),
        }
    return result


def pilot_campaign(sources, campaign_id=714260445, only=None):
    campaign = {"client_login": "anytour2024tp", "campaign_ids": [campaign_id]}
    sections = {}
    try:
        settings, incomplete = sources.campaigns(campaign)
        if incomplete or len(settings) != 1 or settings[0].get("Id") != campaign_id:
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
    for kind in (only,) if only else ("search_queries", "network_placements"):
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
    try:
        result["active_campaigns"] = active_campaigns(sources)
    except Unavailable as exc:
        result["active_campaigns"] = {"error": str(exc)}
    except (ValueError, KeyError, TypeError, ArithmeticError, AttributeError):
        result["active_campaigns"] = {"error": "campaign_discovery_invalid"}
    result["status"] = "PARTIAL" if "error" in result["active_campaigns"] else "COLLECTED"
    return result


result = probe()
print(json.dumps(result, ensure_ascii=False, allow_nan=False))
