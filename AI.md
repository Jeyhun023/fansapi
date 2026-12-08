# AI use

## Tools

I used Claude Code (Claude Opus 5.5) for the analysis, most of the code, the tests and the documentation. I chose the approach (direct signed HTTP requests, full Docker Compose setup) and approved the plan and each step before work on it started. A Playwright browser was used during development to inspect the public profile page. The application itself does not use a browser.

## What was checked

- **Live retrieval:** `madison420ivy` was fetched from the real site, directly and through Horizon, and all 88 fields were stored. Six other public profiles, free and paid, also worked through Horizon. Six usernames that do not exist returned HTTP 404, and a browser showed the same for the two I compared. The signing code reproduced all 8 signatures captured from the real web client. Three of them are test cases.
- **The incident:** the tests were run against the broken handler first and failed, then against the fixed one and passed.
- **The tests themselves:** six protections were removed one at a time, such as the revision check, the account pause and the call limit. At least one test failed each time.
- **Concurrency:** 20 processes wrote to the same new profile at once, three times. There was always one row with the newest revision. This was a one-off check and its script is not in the repository.
- **Queue behaviour:** the before-and-after workload ran three times on real Horizon workers, and one worker was killed with SIGKILL after it saved its data.

## Incorrect suggestions that were caught

- **The first per-account limit slowed down the healthy account.** When both worker slots of an account were taken, its next job went back to the queue for 1 to 3 seconds. All tests passed, but the workload showed the healthy account finishing in 11.5s, compared with 6.9s for the broken handler. Jobs of a working account now wait briefly for a slot instead, and it finishes in about 2.9s.
- **Timeouts were handled like server errors, and unexpected errors were not recorded on the profile.** The brief asks for different handling and for visible failure details. A second review against the brief found both.
- **The first Dockerfile compiled PHP extensions.** It downloaded a full compiler from slow mirrors and the build hung. It now uses prebuilt packages.
- **A page test could not fail.** It looked for the username, which also appears as the placeholder of the form. It now looks for the link in the list.

## Not verified

- Live fetching at volume. Only a small number of live requests were made, for seven profiles, all with more than 100,000 likes.
- How OnlyFans itself rate limits. The 429 and 500 cases come from the brief and a local mock.
- How often the signing values change. They worked on 8 and 9 December 2026.
- Losing Redis, PostgreSQL or a whole server. Only a single worker was killed.
- Anything close to 50 million jobs a day. The numbers in the README are calculated from small local measurements.
