# Common tasks. Run `make help` for the list.
# Everything runs in Docker with the one docker-compose.yml: no PHP, Composer
# or Node is needed on the host. .env decides local or production.
.DEFAULT_GOAL := help

# Dev containers run as your user, so files they write stay yours.
export UID := $(shell id -u)
export GID := $(shell id -g)

DC   := docker compose
# One-off PHP command in the dev image (no web server or database needed).
PHP  := $(DC) run --rm --no-deps dev
# Node 22 is required by Vite 8; run it in a throwaway container.
NODE := docker run --rm -u $(UID):$(GID) -e npm_config_cache=/tmp/.npm -v $(CURDIR):/app -w /app node:22-alpine

help: ## Show this help
	@grep -E '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-12s\033[0m %s\n", $$1, $$2}'

## --- Full stack: Nginx, PHP-FPM, workers, Postgres, Redis, ES, RabbitMQ ---
env: ## Create .env and fill APP_KEY / JWT_SECRET if empty
	@sh docker/init-env.sh

up: env ## Build and start the full stack on http://localhost:8080/store
	$(DC) up -d --build --wait
	$(DC) exec app php artisan ecommerce:reindex-catalog

up-obs: up ## Full stack + Prometheus, Grafana, Alertmanager, Kibana
	$(DC) --profile observability up -d --wait

down: ## Stop everything (keeps data)
	$(DC) --profile dev --profile observability down

reset: ## Stop everything and delete all data (databases, indexes, queues)
	$(DC) --profile dev --profile observability down -v

ps: ## Status of every container
	$(DC) --profile dev --profile observability ps

logs: ## Tail app and worker logs
	$(DC) logs -f migrate app queue es-worker etl-worker notification-worker scheduler

shell: ## Shell in the app container
	$(DC) exec app sh

## --- Dev profile: live code on :8000, hot reload on :5173 ---
dev: env ## Start the dev server on http://localhost:8000/store
	$(DC) build dev
	@[ -f vendor/autoload.php ] || $(PHP) composer install --no-interaction
	@[ -f public/build/manifest.json ] || $(MAKE) assets
	$(DC) up -d --wait dev
	$(DC) exec dev php artisan ecommerce:migrate --seed

vite: ## Vite dev server with hot reload on http://localhost:5173
	$(DC) up -d vite

dev-shell: ## Shell in the dev container
	$(DC) exec dev sh

composer: ## Run Composer, e.g. make composer c="require foo/bar"
	$(PHP) composer $(c)

artisan: ## Run artisan in the dev container, e.g. make artisan c="route:list"
	$(PHP) php artisan $(c)

assets: ## Build the frontend into public/build
	$(NODE) sh -c "npm ci --no-audit --no-fund && npm run build"

## --- Tests and checks ---
test: ## Backend tests (SQLite in memory + a throwaway MongoDB database)
	$(DC) up -d --wait mongodb
	$(PHP) php artisan test

test-js: ## Frontend tests (Vitest)
	$(NODE) npm test

lint: ## Pint (check only)
	$(PHP) composer lint

fix: ## Pint (fix)
	$(PHP) composer lint:fix

analyse: ## Larastan
	$(PHP) composer analyse

ci: lint analyse test test-js ## Everything CI runs, except the image build

## --- Production (APP_IMAGE / WEB_IMAGE set in .env) ---
images: ## Build the production app + web images
	$(DC) build app nginx

deploy: ## Pull the release images and start them (migrations run first)
	$(DC) pull
	$(DC) up -d --no-build --wait

.PHONY: help env up up-obs down reset ps logs shell dev vite dev-shell composer artisan assets test test-js lint fix analyse ci images deploy
