"""Collect bounded advertising reports on the server using fixed read operations."""
import argparse
import csv
from datetime import datetime, timedelta, timezone
from decimal import Decimal
import hashlib
import io
import json
import os
from pathlib import Path
import re
import tempfile
import time
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode
from urllib.request import (HTTPRedirectHandler, ProxyHandler, Request, build_opener)

from reader import MAX_SNAPSHOT, MAX_SNAPSHOT_ROWS, PROJECTS, day, scope, strict_json

DIRECT = "https://api.direct.yandex.com"
METRIKA = "https://api-metrika.yandex.net"
MAX_ROWS = 1000
MAX_BODY = 4_000_000
ID = re.compile(r"[1-9][0-9]{0,17}")
LOGIN = re.compile(r"[A-Za-z0-9_.@-]{1,120}")
TOKEN = re.compile(r"[A-Za-z0-9_.~-]{10,1024}")
PRIVATE_QUERY = re.compile(r"@|(?:\d[\s()+.-]*){7,}|https?://", re.IGNORECASE)
DIRECT_ENGINE = "ym:s:lastsignAdvEngine=='ya_direct'"
ACCOUNT_FIELDS = ["Id", "Type", "State", "Status", "StartDate", "DailyBudget", "NegativeKeywords", "ExcludedSites"]
DIRECT_REPORTS = {
    "campaigns": ("CAMPAIGN_PERFORMANCE_REPORT",
                  ["CampaignId", "AdNetworkType", "Impressions", "Clicks", "Cost"]),
    "search_queries": ("SEARCH_QUERY_PERFORMANCE_REPORT",
                        ["CampaignId", "AdGroupId", "Query", "Impressions", "Clicks", "Cost", "AvgEffectiveBid"]),
    "network_placements": ("CUSTOM_REPORT",
                           ["CampaignId", "Placement", "AdNetworkType", "Impressions", "Clicks", "Cost"]),
}
COLLECTED_REPORTS = (*DIRECT_REPORTS, "bid_settings", "goals", "metrika")


class Unavailable(Exception):
    pass


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def ids(value, maximum):
    if (not isinstance(value, list) or not 1 <= len(value) <= maximum
            or any(type(x) is not int or not ID.fullmatch(str(x)) for x in value)
            or len(set(value)) != len(value)):
        raise ValueError("invalid_config_ids")
    return value


def token(directory, filename):
    value = (directory / filename).read_text(encoding="ascii").strip()
    if not TOKEN.fullmatch(value):
        raise ValueError("invalid_credential")
    return value


def request(opener, method, url, headers, body=None, queued=False):
    for attempt in range(5 if queued else 1):
        try:
            with opener.open(Request(url, data=body, headers=headers, method=method), timeout=12) as response:
                status = response.status
                if status == 200:
                    raw = response.read(MAX_BODY + 1)
                    if len(raw) > MAX_BODY:
                        raise Unavailable("response_too_large")
                    return raw
                if not queued or status not in (201, 202):
                    raise Unavailable(f"http_{status}")
                retry = response.headers.get("retryIn", "")
        except HTTPError as exc:
            with exc:
                raise Unavailable(f"http_{exc.code}") from None
        except (TimeoutError, URLError):
            raise Unavailable("transport_unavailable") from None
        if attempt < 4:
            time.sleep(int(retry) if retry.isdecimal() and 1 <= int(retry) <= 8 else 4)
    raise Unavailable("direct_report_queued")


class Sources:
    def __init__(self, credentials):
        self.credentials = credentials
        self.opener = build_opener(ProxyHandler({}), NoRedirect())

    def direct_headers(self, login):
        if not isinstance(login, str) or not LOGIN.fullmatch(login):
            raise ValueError("invalid_direct_login")
        return {"Authorization": f"Bearer {token(self.credentials, 'direct.token')}",
                "Client-Login": login, "Content-Type": "application/json; charset=utf-8",
                "Accept-Language": "en"}

    def campaigns(self, project):
        params = {"SelectionCriteria": {"Ids": ids(project["campaign_ids"], 50)},
                  "FieldNames": ACCOUNT_FIELDS,
                  "TextCampaignFieldNames": ["CounterIds", "PriorityGoals", "AttributionModel", "BiddingStrategy"],
                  "UnifiedCampaignFieldNames": ["CounterIds", "PriorityGoals", "AttributionModel", "BiddingStrategy"]}
        return self.direct_get(project, "campaigns", params, "Campaigns")

    def bids(self, project):
        params = {"SelectionCriteria": {"CampaignIds": ids(project["campaign_ids"], 50)},
                  "FieldNames": ["KeywordId", "AdGroupId", "CampaignId", "ServingStatus"],
                  "SearchFieldNames": ["Bid"], "NetworkFieldNames": ["Bid"],
                  "Page": {"Limit": MAX_ROWS}}
        rows, partial = self.direct_get(project, "keywordbids", params, "KeywordBids")
        for row in rows:
            for field in ("Search", "Network"):
                if isinstance(row.get(field), dict) and type(row[field].get("Bid")) is int:
                    row[f"{field}_bid_rub"] = str(Decimal(row[field]["Bid"]) / 1_000_000)
        return rows, partial

    def direct_get(self, project, service, params, key):
        if (service, key) not in {("campaigns", "Campaigns"), ("keywordbids", "KeywordBids")}:
            raise ValueError("invalid_service")
        request_data = json.dumps({"method": "get", "params": params}).encode()
        version = "v501" if service == "campaigns" else "v5"
        raw = request(self.opener, "POST", f"{DIRECT}/json/{version}/{service}",
                      self.direct_headers(project["client_login"]), request_data)
        data = strict_json(raw)
        if "error" in data:
            raise Unavailable("direct_api_rejected")
        result = data["result"]
        return result[key], "LimitedBy" in result or len(result[key]) >= MAX_ROWS

    def direct_report(self, project, kind, start, end):
        report_type, columns = DIRECT_REPORTS[kind]
        selected = ids(project["campaign_ids"], 50)
        filters = [{"Field": "CampaignId", "Operator": "IN", "Values": list(map(str, selected))}]
        if kind == "network_placements":
            filters += [{"Field": "AdNetworkType", "Operator": "EQUALS", "Values": ["AD_NETWORK"]}]
        params = {
            "SelectionCriteria": {"DateFrom": start, "DateTo": end, "Filter": filters},
            "Page": {"Limit": MAX_ROWS}, "FieldNames": columns,
            "ReportType": report_type, "DateRangeType": "CUSTOM_DATE",
            "Format": "TSV", "IncludeVAT": "YES",
        }
        if kind != "search_queries":
            return self.report_page(project, params, columns, selected)
        params["OrderBy"] = [
            {"Field": field, "SortOrder": order}
            for field, order in (("Cost", "DESCENDING"), ("CampaignId", "ASCENDING"),
                                 ("AdGroupId", "ASCENDING"), ("Query", "ASCENDING"))
        ]
        rows, seen = [], set()
        for offset in range(0, MAX_SNAPSHOT_ROWS, MAX_ROWS):
            params["Page"] = {"Limit": MAX_ROWS, "Offset": offset}
            try:
                page, full = self.report_page(project, params, columns, selected)
                keys = {(row["CampaignId"], row["AdGroupId"], row["Query"]) for row in page}
                if len(keys) != len(page) or seen.intersection(keys):
                    raise Unavailable("direct_query_duplicate_or_drift")
            except Unavailable:
                if not rows:
                    raise
                return rows, True
            seen.update(keys)
            for row in page:
                if PRIVATE_QUERY.search(row["Query"]):
                    row["Query"] = "[скрыто]"
            rows.extend(page)
            if not full:
                return rows, False
        return rows, True

    def report_page(self, project, params, columns, selected):
        request_sha = hashlib.sha256(json.dumps(params, sort_keys=True).encode()).hexdigest()
        body = {"params": {**params, "ReportName": "analytics_" + request_sha}}
        headers = self.direct_headers(project["client_login"])
        headers.update({"processingMode": "auto", "returnMoneyInMicros": "false",
                        "skipReportHeader": "true", "skipReportSummary": "true"})
        raw = request(self.opener, "POST", DIRECT + "/json/v5/reports",
                      headers, json.dumps(body).encode(), queued=True)
        parser = csv.DictReader(io.StringIO(raw.decode("utf-8-sig")), delimiter="\t")
        if parser.fieldnames != columns:
            raise Unavailable("direct_report_header_mismatch")
        rows = list(parser)
        selected_strings = set(map(str, selected))
        if len(rows) > MAX_ROWS or any(
            row.get("CampaignId") not in selected_strings or None in row or None in row.values()
            for row in rows
        ):
            raise Unavailable("direct_report_scope_mismatch")
        return rows, len(rows) == MAX_ROWS

    def _metrika_get(self, path, params=None):
        if path != "/stat/v1/data" and not re.fullmatch(
            r"/management/v1/counter/[1-9][0-9]{0,17}/goals", path
        ):
            raise ValueError("invalid_metrika_path")
        headers = {"Authorization": f"OAuth {token(self.credentials, 'metrika.token')}"}
        return strict_json(request(self.opener, "GET", METRIKA + path +
                                   ("?" + urlencode(params) if params else ""), headers))

    def goal_list(self, project):
        counter, = ids([project["counter_id"]], 1)
        data = self._metrika_get(f"/management/v1/counter/{counter}/goals")
        return [{key: row.get(key) for key in ("id", "name", "type", "is_retargeting")}
                for row in data["goals"]]

    def metrics(self, project, start, end):
        counter, = ids([project["counter_id"]], 1)
        wanted = ids(project["goal_ids"], 8)
        available = {row["id"] for row in self.goal_list(project)}
        goals = [goal for goal in wanted if goal in available]
        missing = [goal for goal in wanted if goal not in available]
        metrics = ["ym:s:visits"]
        for goal in goals:
            metrics += [f"ym:s:goal{goal}reaches", f"ym:s:goal{goal}visits"]
        params = {"ids": counter, "date1": start, "date2": end, "accuracy": "full",
                  "metrics": ",".join(metrics), "limit": MAX_ROWS}
        results = []
        partial = bool(missing)
        for label in ("all", "ya_direct_lastsign"):
            if label != "all":
                params["filters"] = DIRECT_ENGINE
            data = self._metrika_get("/stat/v1/data", params)
            totals = data.get("totals")
            if not isinstance(totals, list) or len(totals) != len(metrics):
                raise Unavailable("metrika_totals_missing")
            if any(type(x) not in (int, float) or not 0 <= x < 10**15 for x in totals):
                raise Unavailable("metrika_totals_invalid")
            partial |= data.get("sampled") is not False
            results.append({"traffic_scope": label, "sampled": data.get("sampled"),
                            "sample_share": data.get("sample_share"), "data_lag": data.get("data_lag"),
                            "totals": dict(zip(metrics, totals))})
        return results, partial, missing


def collect(sources, config, project, kind, start, end):
    rows = []
    summary = {"timezone": "Europe/Moscow"}
    if day(end) >= (datetime.now(timezone.utc) + timedelta(hours=3)).date():
        raise ValueError("completed_days_only")
    coverage = "unavailable"
    limit = MAX_ROWS
    try:
        if kind in DIRECT_REPORTS:
            rows, partial = sources.direct_report(config, kind, start, end)
            summary.update({"source": "Direct Reports API", "cost_includes_vat": True,
                            "conversion_metrics": "use_campaign_specific_goal_and_attribution"})
            if kind == "campaigns":
                settings, settings_partial = sources.campaigns(config)
                by_id = {row["Id"]: row for row in settings}
                bound = set(config["campaign_ids"])
                if not by_id.keys() <= bound or len(by_id) != len(settings):
                    raise Unavailable("direct_inventory_scope_mismatch")
                partial |= settings_partial or by_id.keys() != bound
                summary.update({"settings_observed_now": True,
                                "allowed_campaigns": len(bound), "settings_confirmed": len(by_id)})
                rows = [{"row_type": "statistics", **row} for row in rows]
                rows += [{"row_type": "configuration", **row} for row in settings]
        elif kind == "bid_settings":
            rows, partial = sources.bids(config)
            if any(row.get("CampaignId") not in config["campaign_ids"] for row in rows):
                raise Unavailable("direct_bid_scope_mismatch")
            summary.update({"source": "Direct KeywordBids.get", "settings_observed_now": True})
        elif kind == "goals":
            rows = sources.goal_list(config)
            partial = False
            summary.update({"source": "Metrika Management API", "settings_observed_now": True})
        else:
            rows, partial, missing = sources.metrics(config, start, end)
            summary.update({"source": "Metrika Stat API", "missing_goals": missing,
                            "counter_level_not_campaign_goal": True})
        limit = MAX_SNAPSHOT_ROWS if kind == "search_queries" else MAX_ROWS
        coverage = "partial" if partial or len(rows) > limit else "complete"
    except Unavailable as exc:
        summary["reason"] = str(exc)
    except (OSError, KeyError, TypeError, ValueError, ArithmeticError):
        summary["reason"] = "configuration_or_response_invalid"
    return {"schema": 1, "project": project, "report": kind, "start": start, "end": end,
            "collected_at": datetime.now(timezone.utc).isoformat(),
            "coverage": coverage, "summary": summary,
            "rows": [] if coverage == "unavailable" else rows[:limit]}


def save(directory, report):
    name = scope(*(report[key] for key in ("project", "report", "start", "end")))
    content = json.dumps(report, ensure_ascii=False, allow_nan=False).encode()
    if len(content) > MAX_SNAPSHOT:
        report.update({"coverage": "unavailable", "rows": []})
        report["summary"]["reason"] = "snapshot_too_large"
        content = json.dumps(report, ensure_ascii=False, allow_nan=False).encode()
    with tempfile.NamedTemporaryFile(dir=directory, delete=False) as handle:
        temporary = Path(handle.name)
        try:
            handle.write(content)
            handle.flush()
            os.fchmod(handle.fileno(), 0o640)
            os.fsync(handle.fileno())
            temporary.replace(directory / name)
        finally:
            temporary.unlink(missing_ok=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--config", type=Path, required=True)
    parser.add_argument("--credentials", type=Path, required=True)
    parser.add_argument("--snapshots", type=Path, required=True)
    parser.add_argument("--project", choices=PROJECTS, required=True)
    parser.add_argument("--report", choices=COLLECTED_REPORTS, required=True)
    parser.add_argument("--start", required=True)
    parser.add_argument("--end", required=True)
    args = parser.parse_args()
    scope(args.project, args.report, args.start, args.end)
    config = strict_json(args.config.read_bytes())[args.project]
    sources = Sources(args.credentials / args.project)
    report = collect(sources, config, args.project, args.report, args.start, args.end)
    save(args.snapshots, report)
    print(json.dumps({key: report[key] for key in
                      ("project", "report", "start", "end", "coverage", "collected_at")}
                     | {"reason": report["summary"].get("reason")}))
    return 0 if report["coverage"] == "complete" else 1


if __name__ == "__main__":
    raise SystemExit(main())
