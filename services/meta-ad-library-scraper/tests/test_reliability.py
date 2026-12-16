import asyncio
import json
import os
import sys
import time
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import AsyncMock, patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "upstream"))
import page_flow as flow
import ad_parser as parser
import app as service


class BrowserRecoveryTest(unittest.IsolatedAsyncioTestCase):
    async def test_content_read_retries_only_navigation_race(self):
        session = SimpleNamespace(content=AsyncMock(side_effect=[RuntimeError("Unable to retrieve content because the page is navigating"), "html"]), wait=AsyncMock())
        self.assertEqual("html", await flow._content(session))
        self.assertEqual(2, session.content.await_count)
        session.content = AsyncMock(side_effect=RuntimeError("browser closed"))
        with self.assertRaisesRegex(RuntimeError, "closed"):
            await flow._content(session)
        self.assertEqual(1, session.content.await_count)

    async def test_navigation_race_has_bounded_attempts(self):
        session = SimpleNamespace(content=AsyncMock(side_effect=RuntimeError("page is navigating")), wait=AsyncMock())
        with self.assertRaises(RuntimeError):
            await flow._content(session)
        self.assertEqual(3, session.content.await_count)

    async def test_stall_recovers_once_and_keeps_same_collector(self):
        session = SimpleNamespace(goto=AsyncMock(return_value=200), take_responses=AsyncMock(return_value=[]), close=AsyncMock())
        engine = SimpleNamespace(open=AsyncMock(return_value=session), name="test", can_scroll=True)
        args = SimpleNamespace(retries=0, retry_delay=0, max_results=50, dump_html=False, details=False, out="unused")
        collector_ids = []

        async def stalled(_engine, _session, collector, outcome):
            collector_ids.append(id(collector))
            if not collector.rows:
                collector.rows.append(SimpleNamespace(ad_id="kept"))
            outcome.stop = outcome.failure = "stalled"

        with patch.object(flow, "_wait_for_paint", AsyncMock(return_value=("content", "html"))), patch.object(parser, "page_batches", return_value=[]), patch.object(flow, "_scroll", stalled):
            outcome = await flow.fetch_search(engine, args, "https://www.facebook.com/ads/library/?q=shoes", 1, None)
        self.assertEqual(1, outcome.recovery_attempts)
        self.assertEqual(2, session.goto.await_count)
        self.assertEqual(2, len(collector_ids))
        self.assertEqual(collector_ids[0], collector_ids[1])
        self.assertEqual("kept", outcome.rows[0].ad_id)
        self.assertEqual("stalled", outcome.failure)

    async def test_recovery_can_finish_without_duplicates(self):
        session = SimpleNamespace(goto=AsyncMock(return_value=200), take_responses=AsyncMock(return_value=[]), close=AsyncMock())
        engine = SimpleNamespace(open=AsyncMock(return_value=session), name="test", can_scroll=True)
        args = SimpleNamespace(retries=0, retry_delay=0, max_results=50, dump_html=False, details=False, out="unused")

        async def scroll(_engine, _session, collector, outcome):
            if not collector.rows:
                collector.rows.append(SimpleNamespace(ad_id="kept"))
                outcome.stop = outcome.failure = "stalled"
            else:
                collector.rows.append(SimpleNamespace(ad_id="new"))
                outcome.stop, outcome.failure = "end", None

        with patch.object(flow, "_wait_for_paint", AsyncMock(return_value=("content", "html"))), patch.object(parser, "page_batches", return_value=[]), patch.object(flow, "_scroll", scroll):
            outcome = await flow.fetch_search(engine, args, "https://www.facebook.com/ads/library/?q=shoes", 1, None)
        self.assertEqual(["kept", "new"], [row.ad_id for row in outcome.rows])
        self.assertEqual(1, outcome.recovery_attempts)
        self.assertIsNone(outcome.failure)
        self.assertEqual("end", outcome.stop)


class ServiceLifetimeTest(unittest.IsolatedAsyncioTestCase):
    def setUp(self):
        # Fake process IDs must never reach the host's process-group API.
        cleanup = patch.object(service, "terminate_process_group")
        cleanup.start()
        self.addCleanup(cleanup.stop)

    def request(self, **kwargs):
        return service.ScrapeRequest(request_id="fixture", search_mode="keyword", query="shoes", **kwargs)

    async def test_timeout_returns_checkpoint_and_reaps_process(self):
        process = SimpleNamespace(pid=123, returncode=None)
        killed = asyncio.Event()

        async def spawn(*command, **kwargs):
            output = Path(command[command.index("--out") + 1])
            Path(f"{output}.checkpoint.json").write_text(json.dumps([{"ad_id": "kept"}]))
            return process

        async def communicate():
            await killed.wait()
            process.returncode = -9
            return b"", b""

        process.communicate = communicate
        with patch.object(service.asyncio, "create_subprocess_exec", side_effect=spawn), patch.object(service, "terminate_process_group", side_effect=lambda _: killed.set()):
            result = await service.run_scraper(self.request(deadline_at=time.time() + 0.05))
        self.assertEqual("partial", result["status"])
        self.assertEqual("timeout", result["stop_reason"])
        self.assertEqual("kept", result["ads"][0]["ad_id"])
        self.assertEqual(-9, process.returncode)

    async def test_partial_output_has_a_clear_reason_and_recovery_count(self):
        async def spawn(*command, **kwargs):
            output = Path(command[command.index("--out") + 1])
            output.write_text(json.dumps([{"ad_id": "kept"}]))
            Path(f"{output}.meta.json").write_text(json.dumps({"status": "partial", "stop_reason": "stalled", "searches": [{"recovery_attempts": 1}]}))
            self.assertEqual("0", kwargs["env"]["AD_LIBRARY_RECOVERY_ALLOWED"])
            return SimpleNamespace(pid=123, returncode=0, communicate=AsyncMock(return_value=(b"", b"private diagnostic")))

        with patch.object(service.asyncio, "create_subprocess_exec", side_effect=spawn):
            result = await service.run_scraper(self.request(recovery_allowed=False))
        self.assertEqual("partial", result["status"])
        self.assertEqual(1, result["metadata"]["recovery_attempts"])
        self.assertIn("after one recovery attempt", result["error"])
        self.assertNotIn("private diagnostic", result["error"])

    async def test_cancellation_reaps_process(self):
        process = SimpleNamespace(pid=123, returncode=None)
        started, killed = asyncio.Event(), asyncio.Event()

        async def communicate():
            started.set()
            await killed.wait()
            process.returncode = -9
            return b"", b""

        process.communicate = communicate
        with patch.object(service.asyncio, "create_subprocess_exec", AsyncMock(return_value=process)), patch.object(service, "terminate_process_group", side_effect=lambda _: killed.set()):
            task = asyncio.create_task(service.run_scraper(self.request()))
            await started.wait()
            task.cancel()
            with self.assertRaises(asyncio.CancelledError):
                await task
        self.assertEqual(-9, process.returncode)

    async def test_missing_optional_details_cannot_appear_complete(self):
        async def spawn(*command, **kwargs):
            output = Path(command[command.index("--out") + 1])
            output.write_text(json.dumps([{"ad_id": "kept"}]))
            Path(f"{output}.meta.json").write_text(json.dumps({"status": "complete", "stop_reason": "complete", "searches": [{"details": "no_request"}]}))
            return SimpleNamespace(pid=123, returncode=0, communicate=AsyncMock(return_value=(b"", b"")))
        with patch.object(service.asyncio, "create_subprocess_exec", side_effect=spawn):
            result = await service.run_scraper(self.request(details=True, max_results=50))
        self.assertEqual("partial", result["status"])
        self.assertEqual("details_incomplete", result["stop_reason"])
        self.assertEqual(1, len(result["ads"]))

    async def test_health_is_available_and_busy_scrape_rejected(self):
        lock = asyncio.Lock()
        with patch.object(service, "_lock", lock):
            async with lock:
                self.assertEqual({"status": "ok"}, await service.live())
                with self.assertRaises(service.HTTPException) as error:
                    await service.scrape(self.request())
                self.assertEqual(429, error.exception.status_code)

    async def test_expired_deadline_never_starts_browser(self):
        with patch.object(service.asyncio, "create_subprocess_exec", AsyncMock()) as spawn:
            result = await service.run_scraper(self.request(deadline_at=time.time() - 1))
        spawn.assert_not_called()
        self.assertEqual("timeout", result["stop_reason"])

    async def test_missing_output_is_failure_not_empty_success(self):
        process = SimpleNamespace(pid=123, returncode=0, communicate=AsyncMock(return_value=(b"", b"")))
        with patch.object(service.asyncio, "create_subprocess_exec", AsyncMock(return_value=process)):
            result = await service.run_scraper(self.request())
        self.assertEqual("failed", result["status"])

