# Загружаем переменные из .env и .env.local (локальные имеет приоритет)
ifneq (,$(wildcard .env))
include .env
export
endif

ifneq (,$(wildcard .env.local))
include .env.local
export
endif

LOCAL_COMPOSE = docker compose --env-file .env --env-file .env.local -f docker-compose.yml -f docker-compose.catalog-worker.yml

.PHONY: up down logs bash composer-install openapi jwt-secret search-init

up:
	$(LOCAL_COMPOSE) \
    		up -d --build --remove-orphans
	$(MAKE) composer-install
	$(MAKE) openapi
	$(LOCAL_COMPOSE) \
		--profile frontend up -d --build --wait frontend
	@echo "Frontend is available at: http://localhost:$${FRONTEND_PORT:-5173}/"
	@echo "Application is available at: http://localhost:$${NGINX_PORT}/"

down:
	$(LOCAL_COMPOSE) --profile frontend down

logs:
	$(LOCAL_COMPOSE) logs -f

bash:
	docker compose exec php bash

.PHONY: migrate
migrate:
	bash docker/migrate-local.sh

search-init:
	$(LOCAL_COMPOSE) up -d --wait elasticsearch
	DB_PASSWORD="$${CATALOG_MIGRATOR_PASSWORD:?}" $(LOCAL_COMPOSE) exec -T -e DB_USERNAME=pizza_migrator -e DB_PASSWORD php php artisan catalog:search-reindex --recover

composer-install:
	docker compose exec -T php sh -lc 'mkdir -p vendor && composer install --no-interaction --prefer-dist'

openapi:
	docker compose exec -T php composer openapi

jwt-secret:
	docker compose exec -T php php artisan jwt:secret --force

up-prod:
	docker compose --env-file .env --env-file .env.local \
		-f docker-compose.yml -f docker-compose.prod.yml up -d --build --remove-orphans

down-prod:
	docker compose --env-file .env --env-file .env.local \
		-f docker-compose.yml -f docker-compose.prod.yml down

logs-prod:
	docker compose --env-file .env --env-file .env.local \
		-f docker-compose.yml -f docker-compose.prod.yml logs -f

cs:
	cd app && vendor/bin/php-cs-fixer fix

cs-dr:
	cd app && vendor/bin/php-cs-fixer fix --dry-run --diff

phpstan:
	cd app && vendor/bin/phpstan analyse

rector:
	cd app && vendor/bin/rector process

rector-dr:
	cd app && vendor/bin/rector process --dry-run

tinker:
	docker compose exec -e HOME=/tmp php php artisan tinker

test:
	docker compose exec php php artisan test
