import asyncio
import os
import sys
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import AsyncMock, Mock, patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "upstream"))
import ad_parser as parser
import page_flow as flow
import playwright_scraper as browser


def ads(ids):
    return [{"ad_archive_id": str(ad_id), "page_name": "Fixture"} for ad_id in ids]


def payload(ids, more):
    return {"data": {"search_results_connection": {
        "edges": [{"node": {"collated_results": ads(ids)}}],
        "page_info": {"has_next_page": more},
    }}}


class PaginationTest(unittest.IsolatedAsyncioTestCase):
    async def test_denied_and_rate_limited_pagination_preserves_results(self):
        for status, reason in [(403, "pagination_denied"), (429, "pagination_rate_limited")]:
            with self.subTest(status=status):
                collector = parser.Collector(region="ALL", limit=100)
                collector.add([parser.Batch(ads=ads(range(1, 30)), has_next_page=True)], page=0)
                paginate = AsyncMock(return_value=([], "scroll", f"http_{status}", False, 0.1))
                outcome = flow.SearchOutcome(url="fixture")
                await flow._paginate(paginate, collector, outcome)
                self.assertEqual(29, len(collector.rows))
                self.assertEqual(reason, outcome.failure)
                paginate.assert_awaited_once()

    async def test_earlier_denial_is_not_overwritten_by_later_response(self):
        page = Mock()
        page.evaluate = AsyncMock(return_value="idle")
        session = browser._PlaywrightSession(page, Mock(), reuse_default=False)
        first, second = SimpleRequest(), SimpleRequest()
        session._on_request(first)
        session._on_request(second)
        session._pagination[first] = ("http_429", [])
        session._pagination[second] = ("response", [parser.Batch(ads=ads([2]))])
        batches, _, reason, _, _ = await session.paginate(end_reported=False)
        self.assertEqual("http_429", reason)
        self.assertEqual("2", batches[0].ads[0]["ad_archive_id"])

    async def test_explicit_final_batch_does_not_advance_again(self):
        collector = parser.Collector(region="ALL", limit=50)
        collector.add([parser.Batch(ads=ads([1]), has_next_page=True)], page=0)
        paginate = AsyncMock(return_value=([parser.Batch(ads=ads([2]), has_next_page=False)], "click", "response", False, 0.1))
        outcome = flow.SearchOutcome(url="fixture")
        await flow._paginate(paginate, collector, outcome)
        self.assertEqual("end", outcome.stop)
        paginate.assert_awaited_once()

    async def test_small_batches_continue_and_duplicates_do_not_count(self):
        collector = parser.Collector(region="ALL", limit=50)
        collector.add([parser.Batch(ads=ads(range(1, 30)))], page=0)
        steps = [
            ([parser.Batch(ads=ads([29, ad_id]), has_next_page=True)], "scroll", "response", False, 0.1)
            for ad_id in range(30, 51)
        ]
        paginate = AsyncMock(side_effect=steps)
        outcome = flow.SearchOutcome(url="fixture")
        await flow._paginate(paginate, collector, outcome)
        self.assertEqual([str(i) for i in range(1, 51)], [row.ad_id for row in collector.rows])
        self.assertEqual("limit", outcome.stop)

    async def test_timeout_preserves_partial_and_stops_advancing(self):
        collector = parser.Collector(region="ALL", limit=50)
        collector.add([parser.Batch(ads=ads(range(1, 30)))], page=0)
        paginate = AsyncMock(return_value=([], "click", "request_timeout", False, 15))
        outcome = flow.SearchOutcome(url="fixture")
        await flow._paginate(paginate, collector, outcome)
        self.assertEqual(29, len(collector.rows))
        self.assertEqual("stalled", outcome.failure)
        paginate.assert_awaited_once()

    async def test_late_response_from_retired_navigation_is_discarded(self):
        page = Mock()
        page.goto = AsyncMock(return_value=None)
        page.wait_for_timeout = AsyncMock()
        session = browser._PlaywrightSession(page, Mock(), reuse_default=False)
        old = SimpleRequest()
        session._on_request(old)
        await session.goto("https://fixture.test/")
        response = SimpleNamespace(request=old, text=AsyncMock(), status=200)
        session._on_response(response)
        response.text.assert_not_awaited()
        self.assertFalse(session._pagination)
        self.assertFalse(session._pending)

    async def test_responses_are_drained_in_request_order(self):
        page = Mock()
        page.evaluate = AsyncMock(return_value="idle")
        session = browser._PlaywrightSession(page, Mock(), reuse_default=False)
        first, second = SimpleRequest(), SimpleRequest()
        session._on_request(first)
        session._on_request(second)
        session._pagination[second] = ("response", [parser.Batch(ads=ads([2]), has_next_page=False)])

        async def complete_first(_):
            session._pagination[first] = ("response", [parser.Batch(ads=ads([1]), has_next_page=True)])

        session.wait = complete_first
        batches, *_ = await session.paginate(end_reported=False)
        self.assertEqual(["1", "2"], [batch.ads[0]["ad_archive_id"] for batch in batches])
        self.assertFalse(batches[-1].has_next_page)

    async def test_timeout_keeps_completed_batches_behind_a_pending_request(self):
        page = Mock()
        session = browser._PlaywrightSession(page, Mock(), reuse_default=False)
        first, second = SimpleRequest(), SimpleRequest()
        session._on_request(first)
        session._on_request(second)
        session._pagination[second] = ("response", [parser.Batch(ads=ads([2]))])
        with patch.object(browser, "PAGINATION_WAIT_S", 0):
            batches, _, reason, exhausted, _ = await session.paginate(end_reported=False)
        self.assertEqual(["2"], [ad["ad_archive_id"] for batch in batches for ad in batch.ads])
        self.assertEqual("request_timeout", reason)
        self.assertFalse(exhausted)
        self.assertNotIn(second, session._pagination)


class SimpleRequest:
    url = "https://fixture.test/api/graphql/"
    post_data = "fb_api_req_friendly_name=AdLibrarySearchPaginationQuery"


@unittest.skipUnless(os.environ.get("AD_LIBRARY_TEST_BROWSER"), "Set AD_LIBRARY_TEST_BROWSER to an installed Chromium channel")
class PlaywrightPaginationTest(unittest.IsolatedAsyncioTestCase):
    async def asyncSetUp(self):
        playwright = await browser.async_playwright().start()
        self.addAsyncCleanup(playwright.stop)
        chromium = await playwright.chromium.launch(channel=os.environ["AD_LIBRARY_TEST_BROWSER"])
        self.addAsyncCleanup(chromium.close)
        self.context = await chromium.new_context()
        self.page = await self.context.new_page()

    async def fixture(self, mode, returned_ids, more=False):
        cards = "".join(f"<article style='height:100px'>Library ID: {i}<button onclick='window.wrong++'>See more</button></article>"
                        for i in range(1, 30))
        fixture = """<!doctype html><main>CARDS</main>
<footer aria-label="Results pagination"><button id="more" style="width:100%">See more</button></footer>
<div role="progressbar" hidden>Loading</div>
<footer>System status</footer>
<script>
window.wrong = 0;
window.advances = 0;
const more = document.querySelector('#more');
const spinner = document.querySelector('[role=progressbar]');
const mode = MODE;
more.hidden = mode === 'scroll';
more.disabled = mode === 'disabled';
async function next() {
  window.advances++;
  more.disabled = true;
  spinner.hidden = false;
  await fetch('/api/graphql/', {method:'POST', body:'fb_api_req_friendly_name=AdLibrarySearchPaginationQuery'});
  spinner.hidden = true;
  more.hidden = true;
}
more.addEventListener('click', next);
if (mode === 'scroll') window.addEventListener('scroll', next, {once:true});
</script>""".replace("CARDS", cards).replace("MODE", repr(mode))

        async def respond(route):
            if route.request.url.endswith("/api/graphql/"):
                # Headers arrive after the idle wait has expired.
                await asyncio.sleep(0.35)
                await route.fulfill(json=payload(returned_ids, more))
            else:
                await route.fulfill(content_type="text/html", body=fixture)

        await self.page.route("https://fixture.test/**", respond)
        session = browser._PlaywrightSession(self.page, self.context, reuse_default=False)
        self.addAsyncCleanup(session.close)
        with patch.object(browser, "READINESS_WAIT_MS", 0):
            await session.goto("https://fixture.test/")
        collector = parser.Collector(region="ALL", limit=50)
        collector.add([parser.Batch(ads=ads(range(1, 30)), has_next_page=True)], page=0)
        outcome = flow.SearchOutcome(url="fixture")
        with patch.object(flow, "SCROLL_WAIT_S", 0.15), patch.object(browser, "PAGINATION_POLL_S", 0.025):
            await flow._scroll(SimpleNamespace(can_scroll=True), session, collector, outcome)
        return collector, outcome

    async def test_scroll_waits_for_headers_and_reaches_50(self):
        collector, outcome = await self.fixture("scroll", range(29, 51))
        self.assertEqual(50, len(collector.rows))
        self.assertEqual("limit", outcome.stop)
        self.assertEqual(1, await self.page.evaluate("window.advances"))

    async def test_footer_see_more_clicks_once_and_reaches_50(self):
        collector, outcome = await self.fixture("click", range(29, 51))
        self.assertEqual(50, len(collector.rows))
        self.assertEqual("limit", outcome.stop)
        self.assertEqual([1, 0], await self.page.evaluate("[window.advances, window.wrong]"))

    async def test_disabled_footer_does_not_click_ad_expansion(self):
        collector, outcome = await self.fixture("disabled", [])
        self.assertEqual(29, len(collector.rows))
        self.assertEqual("stalled", outcome.failure)
        self.assertEqual([0, 0], await self.page.evaluate("[window.advances, window.wrong]"))

    async def test_one_card_without_a_footer_does_not_expand_creative(self):
        await self.page.set_content("<div>Library ID: 1<button onclick='window.expanded=true'>See more</button></div>")
        action = await self.page.evaluate(browser.PAGINATION_ACTION_JS, {"advance": True, "endReported": False})
        self.assertEqual("scroll", action)
        self.assertFalse(await self.page.evaluate("Boolean(window.expanded)"))

    async def test_explicit_end_below_cap_is_complete(self):
        collector, outcome = await self.fixture("click", range(29, 33))
        self.assertEqual(32, len(collector.rows))
        self.assertEqual("end", outcome.stop)
        self.assertIsNone(outcome.failure)
