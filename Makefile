.DEFAULT_GOAL := help
.PHONY: help up down restart fetch refresh logs test reproduce workload crash lint

username ?= madison420ivy

help: ## Show this list
	@awk 'BEGIN {FS = ":.*## "; printf "\nUsage: make \033[36m<command>\033[0m\n\n"} \
		/^[a-z]+:.*## / {printf "  \033[36m%-11s\033[0m %s\n", $$1, $$2}' $(MAKEFILE_LIST)
	@printf "\n  App      http://localhost:8000\n  Horizon  http://localhost:8000/horizon\n\n"

up: ## Build and start everything, and wait until it is ready
	@docker compose up -d --build --wait
	@printf "\nReady: http://localhost:8000\n"

down: ## Stop everything and keep the data
	@docker compose --profile workload down

restart: ## Restart the workers and the scheduler after a code change
	@docker compose restart horizon scheduler

fetch: ## Fetch a live profile now and print it (username=madison420ivy)
	@docker compose exec -e LOG_CHANNEL=null app php artisan profile:fetch $(username) --sync

refresh: ## Fetch a live profile through Horizon (username=madison420ivy)
	@docker compose exec app php artisan profile:fetch $(username)

logs: ## Follow the worker logs
	@docker compose logs -f --no-log-prefix horizon

test: ## Run all tests
	@docker compose exec app php artisan test

reproduce: ## Reproduce the incident: 4 tests fail on the broken handler
	@docker compose exec -e HANDLER=broken app php artisan test --filter=DataProtectionTest || true
	@printf "\nThe 4 failures above are the incident. 'make test' runs the same tests on the fixed handler.\n"

workload: ## Compare the broken and the fixed handler (about a minute)
	@docker compose --progress quiet run --rm workload
	@docker compose --progress quiet stop upstream

crash: ## Kill a real worker and watch its job recover (about 95 seconds)
	@docker compose --progress quiet run --rm workload php artisan workload:crash
	@docker compose --progress quiet stop upstream

lint: ## Fix the code style
	@docker compose exec app vendor/bin/pint app config database routes tests
