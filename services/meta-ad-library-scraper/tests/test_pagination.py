import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "upstream"))

import ad_parser as ap
import page_flow


class Session:
    def __init__(self, status):
        self.status = status
        self.pagination_statuses = []

    async def page_height(self):
        return 2000

    async def scroll_to_bottom(self):
        if self.status is not None:
            self.pagination_statuses.append(self.status)

    async def wait(self, seconds):
        pass

    async def take_responses(self):
        return []


class PaginationTest(unittest.IsolatedAsyncioTestCase):
    async def test_denied_or_throttled_pagination_preserves_initial_ads(self):
        for status, reason in [(403, "pagination_denied"), (429, "pagination_rate_limited"), (None, "stalled")]:
            with self.subTest(status=status):
                collector = ap.Collector(region="ALL", limit=100)
                collector.rows = [object() for _ in range(29)]
                collector.has_next_page = True
                outcome = page_flow.SearchOutcome(url="https://www.facebook.com/ads/library/")

                await page_flow._scroll(object(), Session(status), collector, outcome)

                self.assertEqual(len(collector.rows), 29)
                self.assertEqual(outcome.stop, reason)
                self.assertEqual(outcome.failure, reason)
                self.assertEqual(outcome.pagination_statuses, [status] if status else [])
                self.assertEqual(outcome.scrolls, 1 if status else page_flow.STALL_ROUNDS)


if __name__ == "__main__":
    unittest.main()
