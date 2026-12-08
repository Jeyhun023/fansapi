# OnlyFans profile refresh service

Fetches full public OnlyFans profiles with plain HTTP requests from queue workers. Built with Laravel 13, Horizon, Scout, Redis and PostgreSQL.

- **Live result:** `madison420ivy`, 617,029 likes on 8 December 2026, all 88 fields stored. One request of about 4 KB and 0.36s, with 36.5 MB peak memory in the worker. No browser and no login.
- **Incident result:** on the same workload the broken handler refreshed 10 of 60 profiles correctly and wiped 50 to zero. The fixed one refreshed all 60.

**Contents:** [Setup](#setup) · [How the live fetch works](#how-the-live-fetch-works) · [The incident](#the-incident) · [The fix](#the-fix) · [Before and after](#before-and-after) · [Remaining limits](#remaining-limits) · [Scaling to 50 million jobs a day](#scaling-to-50-million-jobs-a-day) · [Production plan](#production-plan) · [Time spent](#time-spent)

## Setup

Docker is the only requirement, and port 8000 must be free. `make` is optional.

```sh
make up      # or: docker compose up -d --build --wait
make fetch   # fetch madison420ivy from the live site and print it
```

The first build downloads images and packages, so it can take a few minutes. The app is then at http://localhost:8000, with search and every stored field, and Horizon at http://localhost:8000/horizon.

| Command | What it does | Without `make` |
|---|---|---|
| `make` | List all commands | |
| `make fetch` | Fetch a live profile now and print it. Add `username=...` for another one | `docker compose exec app php artisan profile:fetch madison420ivy --sync` |
| `make refresh` | Fetch it through Redis and Horizon | `docker compose exec app php artisan profile:fetch madison420ivy` |
| `make logs` | Follow the worker logs (JSON) | `docker compose logs -f horizon` |
| `make test` | Run all tests | `docker compose exec app php artisan test` |
| `make reproduce` | Reproduce the incident: 4 tests fail | `docker compose exec -e HANDLER=broken app php artisan test --filter=DataProtectionTest` |
| `make workload` | Compare both handlers, about a minute | `docker compose run --rm workload` |
| `make crash` | Kill a real worker, about 95 seconds | `docker compose run --rm workload php artisan workload:crash` |
| `make down` | Stop everything and keep the data | `docker compose --profile workload down` |

The tests and the workload use their own databases and a fake or mock upstream. They never contact OnlyFans.

## How the live fetch works

The profile page loads its data from one JSON endpoint, `/api2/v2/users/{username}`. It works without a login, but rejects requests that are not signed with HTTP 400.

The signature is a SHA-1 of a static key, the time, the path and the user id (`0` when logged out), plus a checksum over 32 characters of that hash. `RequestSigner` builds it. The values are in `config/onlyfans.php` and come from the public web client. [docs/signing.md](docs/signing.md) explains how to update them.

This is an undocumented API, and the OnlyFans terms do not allow automated data collection. The service therefore only reads public profile data. Real production use would need permission or an approved data source.

## The incident

The upstream moved `likes` into a `profile` object. The handler read `likes` from the top level, turned a missing value into zero, and marked every response as a successful refresh. The bug was always there, so no deployment was needed to trigger it.

Every case starts with a valid profile: 120,000 likes at revision 10, or 121,000 at revision 11 for the last one.

| Response | Broken handler stores | Counted as success | Correct |
|---|---|---|---|
| Old format, 120,000 | 120,000 | Yes | 120,000, success |
| New format, 121,000 | **0** | Yes | 121,000, success |
| HTTP 429 | **0** | **Yes** | Keep 120,000, failure |
| HTTP 500, empty body | **0** | **Yes** | Keep 120,000, failure |
| Revision 10 arriving after 11 | **120,000** | **Yes** | Keep 121,000, ignored |

Nothing throws an exception, so Horizon shows these jobs as completed. A completed job does not prove that a profile was refreshed.

The broken handler is kept in `app/Jobs/BrokenRefreshProfile.php` to reproduce this. Evidence: [failing tests](docs/evidence/1-broken-handler.txt), [the same tests and the rest of the suite passing](docs/evidence/2-fixed-handler.txt).

## The fix

### Protecting the data

- **Validate first.** `ProfileData` accepts the live, old and new formats, and can only be created from a valid response. Zero likes is valid. Missing, negative, fractional or text values are rejected.
- **Let the database decide.** Data is saved with one `UPDATE ... WHERE revision < new revision`. Late, duplicate and concurrent responses are safe without row locks. The same revision again changes no profile data, but counts as a success because it confirms the stored data is current.
- **Keep facts apart.** Last attempt, last success, and last failure with its reason are separate columns. A failure never touches the profile data.
- **No duplicates.** Usernames are unique in the database.
- **Schedule.** Above 100,000 likes every 24 hours, all others every 72. Only one job per profile can be pending. That lock only saves work; correctness comes from the database.

### Keeping the queue moving

| Failure | Reaction |
|---|---|
| HTTP 429 | Pause the whole account for a random 15 to 30 seconds, doubling with each 429 in a row, at most 15 minutes. `Retry-After` is used if present |
| Timeout | Retry only this job, after a random 30 to 60 seconds and then twice that. Give up after 3 calls, because every timeout holds a worker for 10 seconds |
| 5xx, 408, failed connection | Retry only this job, after a random 5 to 10 seconds, doubling each time. Give up after 5 calls |
| Malformed response, other 4xx | Fail at once and try the profile again after an hour |

All retries end after 2 hours, and a 429 also counts towards the limit of 5 calls. While an account is paused, its other jobs go back to the queue without calling the upstream. One account can use at most 2 of the 4 workers for upstream calls.

**Timeouts.** HTTP request (10s) < job (30s) < worker (60s) < Redis `retry_after` (90s). Redis hands a job to another worker once `retry_after` has passed, whether or not the first one is still running. Each limit must therefore stop the work before the next one is reached. This is how two workers are kept from processing the same attempt, and a test checks the order. If it happened anyway, the conditional update would keep the data correct.

**Worker crash.** A worker that dies after saving but before confirming the job leaves it in Redis, and it is delivered again after 90 seconds. A test replays this with a real Redis queue, and `workload:crash` does it with a real Horizon worker and SIGKILL. In both cases the second run changed no profile data ([output](docs/evidence/4-worker-crash.txt)). This proves that redelivery is safe. It does not cover losing Redis, PostgreSQL or a whole server.

**Following a failure.** Every log line of a job carries its account, profile, job and attempt. In Horizon, jobs are tagged with their account and profile. Every upstream call also has a row in `refresh_attempts`, written before the request, so a row without an outcome means the job stopped before it could record one. Request headers and signing values are never logged.

```
21:12:33.099 Account paused                          queue_attempt=1
21:12:33.100 Profile refresh failed                  queue_attempt=1 call=1 reason=HTTP 429 retry_in=5
21:12:38.435 Profile refresh waiting: account paused queue_attempt=2 retry_in=5
21:12:43.835 Profile refresh waiting: account paused queue_attempt=3 retry_in=17
21:13:00.275 Profile refresh finished                queue_attempt=4 call=2 outcome=updated likes=121000
```

## Before and after

40 jobs for a "busy" account, then 20 jobs for a "healthy" account, on 4 workers. For the first 10 seconds the busy account gets HTTP 429 without `Retry-After`, or an empty HTTP 500 for every fifth profile. Those answers take 0.5s and valid ones 0.1s. Retry delays are shortened for the run: the first pause after a 429 is 2 to 4 seconds and the first retry after a 500 is 1 second, both doubling, plus up to 5 random seconds after a pause. The ranges are from three runs ([full output](docs/evidence/3-workload-before-after.txt)).

| | Broken | Fixed |
|---|---|---|
| Reported as refreshed | 60 | 60 |
| **Refreshed with correct data** | **10** | **60** |
| Likes wiped to 0 | 50 | 0 |
| Upstream calls per correct refresh | 6.00 | 1.07 to 1.10 |
| Oldest waiting job, healthy account | 6.6 to 6.7s | 2.5 to 2.6s |
| Healthy account finished after | 6.8 to 6.9s | 2.9s |
| Oldest waiting job, busy account | 5.6 to 6.1s | 16.7 to 30.4s |

The busy account's jobs wait longer after the fix because they wait for the rate limit to clear and then store correct data. The broken handler emptied the queue quickly by saving zeros. Queue age has to be read together with the stored data.

## Remaining limits

- **The signing values can change at any time.** Every live request then fails with HTTP 400 until `config/onlyfans.php` is updated. Stored data stays intact. The failure reason says so, but updating the values is [manual](docs/signing.md).
- **Live responses have no revision.** They are ordered by request start time, which depends on the workers' clocks agreeing.
- **Likes sent as text are rejected**, even if the text is a number. The old data is kept and the failure is recorded.
- **Waiting jobs cost work.** Jobs of a paused account keep returning to the queue until the pause ends. That is cheap for hundreds of jobs, but not for hundreds of thousands.
- **No alerts and no login.** Failures are logged, but nobody is notified. The page has no login and is meant for local use.

## Scaling to 50 million jobs a day

That is 579 jobs per second on average. The figures below are calculated from small local measurements. They are planning numbers, not proof of capacity.

| What I would measure | Why, and what is known so far |
|---|---|
| Peak arrivals | The scheduler queues everything that is due at once, so the peak can be far above 579 per second |
| Job duration and concurrency | At 0.36s per live call (one sample), the average load already needs about 210 requests in flight. At 36.5 MB per worker that is about 7.5 GB of memory |
| Retry amplification | Upstream calls per correct refresh: 1.07 to 1.10 in the workload. At 2.0 the load doubles |
| PostgreSQL | 7 queries per refresh, 4 of them writes: about 2,300 writes per second on average |
| Redis | Horizon keeps about 3 KB per finished job for an hour: about 6 GB. Redis is set to refuse writes when its memory is full, which would stop the queue |
| Upstream limits | Unknown, and possibly the real ceiling. I would measure 429s per account and per IP address |
| Largest accounts | An account limited to 2 calls at a time can do about 5 refreshes per second, or 480,000 a day |

**Likely bottleneck: PostgreSQL writes.** Two of the four writes per refresh go to `refresh_attempts`, which would grow by at least 50 million rows a day.

**Evidence I would collect:** `pg_stat_statements`, commit latency, WAL volume, dead rows and the growth of that table, while raising the load in steps against the mock upstream until the age of the oldest waiting job starts to climb.

**First change:** count calls in Redis and send attempts to the log pipeline instead of PostgreSQL, and write `last_attempt_at` together with the result. That leaves one write per refresh instead of four. At the same time I would cut Horizon's history from an hour to a few minutes, which is only a setting.

**After that:** spread due times to flatten the peak, and give very large accounts their own queues, so that paused jobs stop circulating.

## Production plan

**First 15 minutes**

1. Compare reported refreshes with the data: how many profiles have dropped to zero likes since the problem started, and for which accounts?
2. Look at one raw upstream response and at the status codes per account. This shows the format change and the 429s.
3. Stop the damage: `php artisan horizon:pause`. Old data is better than wrong data, and the jobs stay in Redis.
4. Save the list of affected profiles and tell the people who use the data.

**Roll out**

1. Add the real response as a fixture and make the failing test pass.
2. Clear the queue instead of draining it through the broken handler. The scheduler queues whatever is due again.
3. Start with one worker and one small account. Check the stored data, not the job status. Then add accounts and workers in steps.
4. Repair the affected profiles by clearing both `revision` and `next_refresh_at`. They are then due at once, and the next valid response is accepted. Clearing `next_refresh_at` alone is not enough: if the upstream still sends the stored revision, the response counts as unchanged and the zero stays. A test covers this.

**Roll back** if correct refreshes do not rise, if any profile drops to zero without the upstream saying so, if calls per correct refresh stay above 2, or if the healthy accounts' oldest waiting job keeps getting older. Rolling back means pausing the workers, never returning to the broken handler.

**Recovery is verified when**

- a sample of profiles matches the upstream
- no profile is left with a zero that the upstream did not send
- the oldest waiting job is getting younger for every account that is not paused
- `last_success_at` is within 24 or 72 hours for every profile, apart from known failures

## Time spent

2 hours 30 minutes, including setup. About 30 minutes of that was lost to slow Docker builds.

How AI was used is described in [AI.md](AI.md).
