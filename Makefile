.PHONY: up down logs test

up:
	docker compose up

down:
	docker compose down

logs:
	docker compose logs -f service platform-mock

test:
	docker compose --profile test run --rm tests
