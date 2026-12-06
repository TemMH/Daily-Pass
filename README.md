<h1 align="center">Daily Pass</h1>

<p align="center">
  <img alt="PHP 8.3" src="https://img.shields.io/badge/PHP-8.3-777BB4?style=flat&amp;logo=php&amp;logoColor=white">
  <img alt="Yii 2.0.55" src="https://img.shields.io/badge/Yii-2.0.55-238636?style=flat">
  <img alt="MySQL 8.4" src="https://img.shields.io/badge/MySQL-8.4-4479A1?style=flat&amp;logo=mysql&amp;logoColor=white">
  <img alt="PHPUnit 12.5.47" src="https://img.shields.io/badge/PHPUnit-12.5.47-2563EB?style=flat">
</p>

Демо ежедневной платной подписки MVAS. Сервис на PHP и Yii 2 ведёт состояние подписки и аудит начислений. Мок оператора принимает Direct Debit, хранит журнал списаний и отправляет вебхуки.

## Запуск

В корне проекта выполните `docker compose up`. Compose поднимет MySQL и применит миграции. Сервис доступен на `http://localhost:8080`, мок — на `http://localhost:8081`.

| Действие | Docker Compose | Make |
| --- | --- | --- |
| Запустить | `docker compose up` | `make up` |
| Посмотреть логи | `docker compose logs -f service platform-mock` | `make logs` |
| Запустить тесты | `docker compose --profile test run --rm tests` | `make test` |
| Остановить с сохранением данных | `docker compose down` | `make down` |

## Проверка

Запустите `docker compose --profile test run --rm tests` (или `make test`). Тесты обращаются к сервису и моку по HTTP. Для проверки отсрочек биллинг также запускается с управляемым временем.

### Отдельные сценарии

Запустите нужный сценарий командой из столбца Make.

| Сценарий | Make | Ожидаемый результат | Фильтр PHPUnit |
| --- | --- | --- | --- |
| Подключение | `make test-opt-in` | Подписка `ACTIVE`, приходит приветственное SMS. | `testRepeatedOptInAndAliasedCallbackProduceOneWelcomeSms` |
| Дубль вебхука | `make test-duplicate-webhook` | Повторное уведомление не приводит ко второму списанию. | `testRerunChargesOnceAndSendsOneMatchingReceipt` |
| Успешное списание | `make test-daily-charge` | Одна транзакция, `referenceId` в SMS совпадает с аудитом. | `testRerunChargesOnceAndSendsOneMatchingReceipt` |
| Недостаточный баланс | `make test-insufficient-balance` | После `E1326` применяется отсрочка, подписка остаётся активной. | `testInsufficientBalanceCanExhaustGraceWithoutSuspending` |
| Отключение | `make test-opt-out` | После `STOP` подписка `INACTIVE`, задание пропускает абонента. | `testDebitFirstThenStop` |

### Запуск сценария без Make

Подставьте фильтр из таблицы в команду Docker Compose.

```bash
docker compose --profile test run --rm tests php vendor/bin/phpunit --do-not-cache-result --testdox --filter testInsufficientBalanceCanExhaustGraceWithoutSuspending Feature
```

Тесты также проверяют параллельные списания и потерю ответа оператора. См. [SubscriptionTest.php](tests/Feature/SubscriptionTest.php) и [BillingTest.php](tests/Feature/BillingTest.php).

## Структура проекта

```text
.
├── service/
│   ├── controllers/       # HTTP API подписок, биллинга и проверки готовности
│   ├── subscriptions/     # подключение, вебхуки и STOP
│   ├── billing/           # начисления, повторы и аудит
│   ├── carrier/           # клиент API оператора
│   └── migrations/        # схема БД сервиса
├── platform-mock/         # имитация оператора, журнал SMS и списаний
├── infra/                 # настройка БД, секреты и общий HTTP-код
├── tests/
│   ├── Feature/           # сквозные и интеграционные тесты на PHPUnit
│   └── foundation.php     # проверка готовности и связности стенда
├── compose.yaml           # запуск стенда
├── Dockerfile             # сборка контейнеров
├── Makefile               # сокращения для команд Compose
└── DECISIONS.md           # решения и ограничения
```
