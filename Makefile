export UID := $(shell id -u)
export GID := $(shell id -g)

.PHONY: start stop restart

start:
	@test -f .env || cp .env.example .env
	docker compose up -d --build --wait mysql redis
	docker compose run --rm --no-deps app composer install --no-interaction
	@grep -q '^APP_KEY=base64' .env || docker compose run --rm --no-deps app php artisan key:generate
	docker compose run --rm app php artisan migrate --seed --force
	docker compose up -d
	@echo "App: http://localhost:$${APP_PORT:-8080}  Horizon: http://localhost:$${APP_PORT:-8080}/horizon"

stop:
	docker compose down

restart: stop start
