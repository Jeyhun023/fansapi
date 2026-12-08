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

## Tests

```sh
docker compose exec app php artisan test
```

Tests use a separate `fansapi_test` database.
