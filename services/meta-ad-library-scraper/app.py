from __future__ import annotations

import asyncio
import hmac
import json
import logging
import os
import re
import signal
import sys
import tempfile
import time
from pathlib import Path
from typing import Literal

from fastapi import Depends, FastAPI, Header, HTTPException
from pydantic import BaseModel, Field, model_validator

SCHEMA_VERSION = 1
MAX_RESPONSE_BYTES = 25 * 1024 * 1024
SCRAPE_TIMEOUT_SECONDS = 720
UPSTREAM = Path(__file__).parent / "upstream"
SCRAPER = UPSTREAM / "playwright_scraper.py"
TOKEN = os.environ.get("SCRAPER_SERVICE_TOKEN", "")
_lock = asyncio.Lock()
_log = logging.getLogger("meta-ad-library-scraper")


class ScrapeRequest(BaseModel):
    request_id: str = Field(min_length=1, max_length=100, pattern=r"^[A-Za-z0-9._:-]+$")
    search_mode: Literal["keyword", "advertiser"]
    query: str | None = Field(default=None, min_length=1, max_length=255)
    advertiser_page_id: str | None = Field(default=None, pattern=r"^\d+$", max_length=64)
    region: str = Field(default="ALL", pattern=r"^(ALL|[A-Z]{2})$")
    active_status: Literal["active", "inactive", "all"] = "active"
    ad_type: Literal["all", "political_and_issue_ads"] = "all"
    exact_phrase: bool = False
    details: bool = False
    max_results: int = Field(default=100, ge=1, le=500)
    deadline_at: float | None = Field(default=None, gt=0, allow_inf_nan=False)
    recovery_allowed: bool = True

    @model_validator(mode="after")
    def validate_search(self):
        if self.search_mode == "keyword" and not self.query:
            raise ValueError("query is required for keyword searches")
        if self.search_mode == "advertiser" and not self.advertiser_page_id:
            raise ValueError("advertiser_page_id is required for advertiser searches")
        if self.search_mode == "advertiser" and self.exact_phrase:
            raise ValueError("exact_phrase applies only to keyword searches")
        if self.details and self.max_results > 50:
            raise ValueError("detailed searches are limited to 50 ads")
        return self


def authenticate(authorization: str | None = Header(default=None)) -> None:
    if not TOKEN:
        raise HTTPException(status_code=503, detail="Service token is not configured")
    if not authorization or not hmac.compare_digest(authorization, f"Bearer {TOKEN}"):
        raise HTTPException(status_code=401, detail="Unauthorized")


app = FastAPI(title="Meta Ad Library Scraper", version="1.0.0", docs_url=None, redoc_url=None)


@app.get("/health/live")
async def live():
    return {"status": "ok"}


@app.get("/health/ready")
async def ready():
    if not TOKEN or not SCRAPER.is_file():
        raise HTTPException(status_code=503, detail="Service is not configured")
    return {"status": "ready", "upstream_commit": "0f3c0df0bb5c282b0827430886a7e36bda9a8374"}


@app.post("/v1/scrapes", dependencies=[Depends(authenticate)])
async def scrape(request: ScrapeRequest):
    if _lock.locked():
        raise HTTPException(status_code=429, detail="A scrape is already running", headers={"Retry-After": "60"})

    async with _lock:
        result = await run_scraper(request)
        encoded = json.dumps(result, separators=(",", ":")).encode("utf-8")
        if len(encoded) > MAX_RESPONSE_BYTES:
            raise HTTPException(status_code=502, detail="Scraper response exceeded 25 MB")
        return result


async def run_scraper(request: ScrapeRequest) -> dict:
    started = time.time()
    deadline = min(request.deadline_at or started + SCRAPE_TIMEOUT_SECONDS, started + SCRAPE_TIMEOUT_SECONDS)
    if deadline <= started:
        return response(request.request_id, "failed", "timeout", [], error="The total 12-minute scrape budget expired.")
    with tempfile.TemporaryDirectory(prefix="ad-library-") as temp_dir:
        output = Path(temp_dir) / "ads.json"
        command = build_command(request, output)

        process = await asyncio.create_subprocess_exec(
            *command,
            cwd=temp_dir,
            stdout=asyncio.subprocess.PIPE,
            stderr=asyncio.subprocess.PIPE,
            start_new_session=True,
            env={**os.environ, "AD_LIBRARY_DEADLINE_AT": str(deadline), "AD_LIBRARY_RECOVERY_ALLOWED": "1" if request.recovery_allowed else "0"},
        )
        communication = asyncio.create_task(process.communicate())
        timed_out = False
        try:
            _stdout, stderr = await asyncio.wait_for(asyncio.shield(communication), timeout=max(0.01, deadline - time.time()))
        except asyncio.TimeoutError:
            timed_out = True
            stderr = b""
        finally:
            if process.returncode is None or os.name == "posix":
                terminate_process_group(process)
            # Reap before releasing admission, including cancellation/shutdown.
            await asyncio.shield(communication)

        ads = read_json(output, None)
        checkpoint = read_json(Path(f"{output}.checkpoint.json"), None)
        checkpoint_metadata = checkpoint if isinstance(checkpoint, dict) else {}
        if checkpoint_metadata:
            checkpoint = checkpoint_metadata.get("ads")
        used_checkpoint = not isinstance(ads, list)
        if used_checkpoint:
            ads = checkpoint if isinstance(checkpoint, list) else []
        metadata = read_json(Path(f"{output}.meta.json"), {})
        if not metadata:
            metadata = read_json(Path(f"{output}.latest_attempt.meta.json"), {})
        if not isinstance(metadata, dict):
            metadata = {}

        upstream_status = metadata.get("status")
        status = {
            "complete": "complete",
            "partial": "partial",
            "empty": "empty",
            "blocked": "blocked",
        }.get(upstream_status, "failed")
        reason = metadata.get("stop_reason") or "browser_error"
        if reason == "failed_pages":
            reason = next((item.get("reason") for item in metadata.get("failed_urls", []) if isinstance(item, dict) and item.get("reason")), reason)
        if timed_out or (used_checkpoint and time.time() >= deadline - 4):
            reason = "timeout"
            status = "partial" if ads else "failed"
        elif (used_checkpoint and status != "blocked") or status == "failed" or (status == "blocked" and ads):
            status = "partial" if ads else "failed"
        if status in {"complete", "empty"} and not metadata:
            status = "partial" if ads else "failed"

        details_status = next((item.get("details") for item in metadata.get("searches", []) if isinstance(item, dict)), None)
        if request.details and ads and status == "complete" and details_status != "done":
            status, reason = "partial", "details_incomplete"

        error = None
        recovery_attempts = max(checkpoint_metadata.get("recovery_attempts", 0), sum(item.get("recovery_attempts", 0) for item in metadata.get("searches", []) if isinstance(item, dict)))
        if status in {"failed", "blocked", "partial"}:
            descriptions = {"stalled": "Pagination stopped responding", "pagination_denied": "Meta denied the next page of results", "pagination_rate_limited": "Meta rate-limited the next page of results", "timeout": "The total 12-minute scrape budget expired", "blocked": "Meta did not allow this search", "parse_error": "Meta returned data the scraper could not read", "not_painted": "Meta results did not finish loading", "details_incomplete": "Ads were collected but optional details could not be completed"}
            error = descriptions.get(reason, "The scraper did not finish collecting results") + f". {len(ads)} ads saved"
            if recovery_attempts:
                error += " after one recovery attempt"
            error += "."
            diagnostic = stderr.decode("utf-8", errors="replace")
            pagination = [line for line in diagnostic.splitlines() if "[WARNING] Pagination advance=" in line]
            recent = "\n".join(pagination[-3:]) if pagination else diagnostic[-4000:]
            _log.warning("Scrape outcome request_id=%s reason=%s recovery_attempts=%s ads=%s duration_ms=%s diagnostic=%s", request.request_id, reason, recovery_attempts, len(ads), int((time.time() - started) * 1000), sanitize_log(recent))

        safe_metadata = {key: value for key, value in metadata.items() if key not in {"url", "urls", "searches", "output_sha256"}}
        safe_metadata["pagination"] = [
            {key: search.get(key) for key in ("rows", "total_results", "has_next_page", "scrolls", "stop", "pagination_statuses")}
            for search in metadata.get("searches", []) if isinstance(search, dict)
        ]
        safe_metadata.update({"recovery_attempts": recovery_attempts, "details_status": details_status, "duration_ms": int((time.time() - started) * 1000)})
        return response(
            request.request_id,
            status,
            reason,
            ads if isinstance(ads, list) else [],
            reported_total=metadata.get("total_results", checkpoint_metadata.get("total_results")),
            capped=bool(metadata.get("capped", False)),
            metadata=safe_metadata,
            error=error,
        )


def build_command(request: ScrapeRequest, output: Path) -> list[str]:
    command = [
        sys.executable, str(SCRAPER),
        "--region", request.region,
        "--active-status", request.active_status,
        "--ad-type", request.ad_type,
        "--max-results", str(request.max_results),
        "--format", "json",
        "--out", str(output),
        "--allow-empty",
    ]
    if request.search_mode == "keyword":
        command.extend(["--query", request.query or ""])
        if request.exact_phrase:
            command.append("--exact-phrase")
    else:
        command.extend(["--page-id", request.advertiser_page_id or ""])
    if request.details:
        command.append("--details")
    return command


def terminate_process_group(process) -> None:
    try:
        os.killpg(process.pid, signal.SIGKILL)
    except (AttributeError, ProcessLookupError, PermissionError):
        if process.returncode is None:
            try:
                process.kill()
            except ProcessLookupError:
                pass


def response(request_id: str, status: str, stop_reason: str, ads: list, *, reported_total=None, capped=False, metadata=None, error=None) -> dict:
    return {
        "schema_version": SCHEMA_VERSION,
        "request_id": request_id,
        "status": status,
        "stop_reason": stop_reason,
        "reported_total": reported_total,
        "capped": capped,
        "ads": ads,
        "metadata": metadata or {},
        "error": error,
    }


def read_json(path: Path, default):
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError):
        return default


def sanitize_log(value: str) -> str:
    value = re.sub(r"(?i)(https?://)([^\s/@:]+):([^\s/@]+)@", r"\1[redacted]@", value)
    value = re.sub(r"(?i)(bearer|token|key|password)[=: ]+\S+", r"\1=[redacted]", value)
    return value.strip()[:1000]
