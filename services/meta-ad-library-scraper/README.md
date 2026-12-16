# Meta Ad Library scraper service

Internal, single-concurrency HTTP wrapper around the pinned Playwright scraper.

```bash
docker compose -f compose.ad-library.yml up --build -d
curl http://127.0.0.1:8090/health/ready
```

Set the same non-empty secret in `SCRAPER_SERVICE_TOKEN` and Laravel's
`AD_LIBRARY_SCRAPER_TOKEN`. The service must remain on a private network.

Scrapes share a total 720-second deadline across navigation, pagination,
optional details and one automatic pagination recovery. Recovery retains ads
by Library ID. Atomic checkpoints let the service return partial results when
the deadline expires; partial and failed outcomes include a safe explanation.
Laravel retries only transport/busy failures and retains the original request
and deadline. A transport retry cannot grant another pagination recovery.

Saved results update existing rows so IDs and favourites survive retries.
Each run has one execution owner, and the service admits only one browser
workload while keeping health checks available.

Run service tests without a browser or live requests:

```bash
python -m pip install -r requirements.txt
python -m unittest discover -s tests
```

Deploy the backend, frontend and scraper image together using the existing
production deploy script. No database schema change is required. After deployment,
check an existing run's saved ads and JSON export before a controlled live scrape.

Live canary requests are intentionally not part of CI. Review Meta's current
terms and obtain the required compliance approval before enabling production use.
