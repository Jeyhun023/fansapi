# OnlyFans profile refresh service

Laravel 13, Horizon, Scout, Redis and PostgreSQL.

## Setup

Docker is the only requirement.

```sh
docker compose up -d --build
```

- App: http://localhost:8000
- Horizon: http://localhost:8000/horizon

The first build downloads the base images and packages, so it can take a few minutes.

## Fetch a profile

```sh
# Through Redis and Horizon
docker compose exec app php artisan profile:fetch madison420ivy

# Directly, printing the result
docker compose exec app php artisan profile:fetch madison420ivy --sync
```

Or enter a username on http://localhost:8000. Open a profile there to see every stored field.

The service makes one signed, logged-out request to the JSON endpoint the OnlyFans web page uses. There is no browser and no login. The signing values are in `config/onlyfans.php`. They belong to the current site build, so if OnlyFans changes them, requests fail with HTTP 400 until they are updated.

## Tests

```sh
docker compose exec app php artisan test
```

Tests use a separate `fansapi_test` database.

Run the same data tests against the broken handler to reproduce the incident:

```sh
docker compose exec -e HANDLER=broken app php artisan test --filter=DataProtectionTest
```

## Workload

```sh
# Same two-account workload on the broken and the fixed handler, about a minute
docker compose run --rm workload

# Kill a real worker after it saved and before it confirmed the job, about 95 seconds
docker compose run --rm workload php artisan workload:crash
```

Both use a mock upstream (`tests/upstream.php`), their own database and their own Redis databases. Nothing is sent to OnlyFans. Recorded results are in `docs/evidence`.
