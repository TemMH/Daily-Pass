.PHONY: up down logs test

up:
	docker compose up

down:
	docker compose down

logs:
	docker compose logs -f service platform-mock

test:
	docker compose --profile test run --rm tests

SCENARIO_TARGETS := test-opt-in test-duplicate-webhook test-daily-charge test-insufficient-balance test-opt-out
.PHONY: $(SCENARIO_TARGETS)

test-opt-in: TEST_FILTER := testRepeatedOptInAndAliasedCallbackProduceOneWelcomeSms
test-duplicate-webhook: TEST_FILTER := testRerunChargesOnceAndSendsOneMatchingReceipt
test-daily-charge: TEST_FILTER := testRerunChargesOnceAndSendsOneMatchingReceipt
test-insufficient-balance: TEST_FILTER := testInsufficientBalanceCanExhaustGraceWithoutSuspending
test-opt-out: TEST_FILTER := testDebitFirstThenStop

$(SCENARIO_TARGETS):
	docker compose --profile test run --rm tests php vendor/bin/phpunit --do-not-cache-result --testdox --filter "$(TEST_FILTER)" Feature
