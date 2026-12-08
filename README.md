# OnlyFans profile refresh service

A small Laravel 13 app that fetches full OnlyFans profiles with Horizon workers and keeps the stored data safe when the upstream has problems.

Each refresh is one signed HTTP request, with no browser and no login. For `madison420ivy` it stores all 88 fields. The request took 0.36 seconds and the worker peaked at 36.5 MB of memory.

## Setup

You need Docker and a free port 8000.

```sh
make up          # build and start everything
make fetch       # fetch madison420ivy from the live site and print it
make refresh     # do the same through Horizon
make test        # run all tests
make reproduce   # show the incident: 4 tests fail on the broken handler
make workload    # compare the broken and fixed handlers, about 1 minute
make crash       # kill a real worker and watch the job recover, about 95 seconds
```

Without `make`, start with `docker compose up -d --build --wait` and copy the other commands from the `Makefile`. The first build can take a few minutes.

The app runs at http://localhost:8000 and Horizon at http://localhost:8000/horizon. Tests and workloads never contact OnlyFans.

## How the fetch works

The profile page gets its data from a JSON endpoint that only accepts signed requests. I worked out the signature from the site's own script and build it in `RequestSigner`. If OnlyFans changes it, [docs/signing.md](docs/signing.md) explains how to update the values.

## What went wrong

The upstream moved `likes` into a `profile` object. The old handler looked for it at the top level, saved 0 when it was missing, and marked every response as a success. The bug was already there, so it needed no deployment to show up.

| Response | Should store | Broken handler stored |
|---|---|---|
| Old format | 120,000 | 120,000 |
| New format | 121,000 | 0 |
| HTTP 429 | keep 120,000 | 0 |
| HTTP 500, empty body | keep 120,000 | 0 |
| Older revision arriving late | keep 121,000 | 120,000 |

All five counted as successful, and Horizon showed the jobs as completed. A completed job does not mean the profile was refreshed.

Evidence: [tests failing on the broken handler](docs/evidence/1-broken-handler.txt) and [passing after the fix](docs/evidence/2-fixed-handler.txt).

## How I fixed it

**Data**

- Every response is validated before anything is saved. Zero likes is valid. Missing, negative or non-numeric likes are not.
- The database only accepts a newer revision, in a single `UPDATE`. Late, duplicate and concurrent jobs cannot damage the data.
- Last attempt, last success and last failure are stored separately. A failure never touches the profile data.
- Profiles above 100,000 likes refresh every 24 hours, all others every 72. Each profile can have only one pending job.

**Queue**

| Problem | What happens |
|---|---|
| HTTP 429 | The whole account pauses for a random time, longer after each 429 in a row |
| Timeout | The job retries after 30 to 60 seconds, then later. At most 3 calls |
| Server error | The job retries after 5 to 10 seconds, then later. At most 5 calls |
| Bad response or other 4xx | The job fails, and the profile is tried again after an hour |

Jobs of a paused account go back to the queue without calling the upstream. One account can use at most 2 of the 4 workers, so the others keep moving.

**Timeouts.** The HTTP request stops after 10 seconds, the job after 30 and the worker after 60. Redis gives a job to another worker after 90 (`retry_after`). A job is always stopped before Redis hands it out again, so two workers do not process the same attempt.

**Worker crash.** If a worker dies after saving but before confirming the job, Redis delivers the job again and the second run leaves the profile data unchanged. I tested this with a replay and by [killing a real worker](docs/evidence/4-worker-crash.txt). It does not prove what happens if Redis, PostgreSQL or the whole server goes down.

**Logs.** Every log line of a job has its account, profile, job and attempt. Each upstream call is also saved in `refresh_attempts`. Signing values are never logged.

## Before and after

The workload has 40 jobs for a busy account, then 20 for a healthy one, on 4 workers. The busy account gets 429s and some empty 500s for the first 10 seconds. Errors take 0.5 seconds and valid responses 0.1. To keep the run short, the first pause is 2 to 4 seconds and the first retry 1 second. I ran it three times ([full output](docs/evidence/3-workload-before-after.txt)).

| | Broken | Fixed |
|---|---|---|
| Reported as refreshed | 60 | 60 |
| **Refreshed with correct data** | **10** | **60** |
| Calls per correct refresh | 6.00 | 1.07 to 1.10 |
| Oldest waiting job, healthy account | 6.6 to 6.7s | 2.5 to 2.6s |
| Oldest waiting job, busy account | 5.6 to 6.1s | 16.7 to 30.4s |

The busy account waits longer after the fix because its jobs wait for the rate limit to clear and then save correct data. The broken handler was only faster because it saved zeros.

## Remaining limits

- OnlyFans can change the signing values at any time. Live fetches then fail with HTTP 400 until they are updated by hand. The stored data stays safe.
- The live API has no revision, so I order responses by when their request started. This relies on the workers' clocks agreeing.
- Jobs of a paused account keep going back to the queue. That is fine for hundreds of jobs, but not for hundreds of thousands.
- Failures are logged, but there are no alerts yet.
- The API is undocumented and the OnlyFans terms do not allow automated collection. Real production use would need permission.

## Scaling to 50 million jobs a day

That is about 579 jobs per second on average. These are estimates from small local measurements, not proof that the app can handle it. I would measure:

- **Peak arrivals:** all due profiles are queued at once, so peaks can be much higher than the average.
- **Job duration and concurrent work:** at 0.36 seconds per call, about 210 requests run at the same time.
- **Retries:** at 2 calls per correct refresh, the upstream load doubles.
- **PostgreSQL:** 4 writes per refresh is about 2,300 writes per second.
- **Redis:** one hour of Horizon history would take about 6 GB.
- **Upstream limits:** unknown, and maybe the real ceiling.
- **Largest accounts:** with 2 calls at a time, one account can do about 480,000 refreshes a day.

I expect PostgreSQL writes to be the first bottleneck, mostly because of `refresh_attempts`. To confirm it, I would raise the load step by step and watch query times, commit latency and table growth. My first change would be to count attempts in Redis and send their details to the logs, which leaves one or two writes per refresh instead of four.

## Production plan

**First 15 minutes**

1. Check the stored data, not the job status. How many profiles dropped to 0, and in which accounts?
2. Look at a raw upstream response and the status codes per account.
3. Pause the workers with `php artisan horizon:pause`. Old data is better than wrong data.
4. Save the list of affected profiles and tell the people who use the data.

**Roll out**

1. Clear the queue, so no job runs through the broken handler. The scheduler adds due profiles again.
2. Start with one worker and one small account, check the stored data, then add more step by step.
3. Repair affected profiles by clearing `revision` and `next_refresh_at`, so the next valid response is accepted.

**Roll back** if profiles drop to 0 again, correct refreshes do not go up, or healthy accounts wait longer and longer. Rolling back means pausing the workers, not bringing back the broken handler.

**Recovery is done** when a sample of profiles matches the upstream, no wrong zeros are left, the oldest waiting job is getting younger, and profiles are refreshed within their 24 or 72 hours again.

## Time spent

2 hours 30 minutes, including setup. About 30 minutes went on slow Docker builds.

[AI.md](AI.md) explains how I used AI.
