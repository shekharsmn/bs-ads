# Meta Ad Library scraper service

Internal, single-concurrency HTTP wrapper around the pinned Playwright scraper.

```bash
docker compose -f compose.ad-library.yml up --build -d
curl http://127.0.0.1:8090/health/ready
```

Set the same non-empty secret in `SCRAPER_SERVICE_TOKEN` and Laravel's
`AD_LIBRARY_SCRAPER_TOKEN`. The service must remain on a private network.

An optional standard HTTP forward proxy can be configured using
`AD_LIBRARY_SCRAPER_PROXY` in `backend/.env` for production deployments, or in
the environment used by the local Compose command. Use a proxy server URL
supported by Playwright (for example `http://proxy.example.com:8080`).
For authenticated proxies use the scraper's supported `http://login:password@host:port`
format. The deployment passes this setting to the scraper container.
A URL-fetching CORS proxy is unsuitable for
this browser session because pagination depends on Facebook's own origin and
cookies.

For incomplete runs, inspect the run JSON's `metadata.pagination` for scroll
counts, the next-page flag and pagination HTTP statuses. `pagination_denied`
indicates HTTP 401 or 403, `pagination_rate_limited` indicates HTTP 429, and
`stalled` means additional batches did not arrive.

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
