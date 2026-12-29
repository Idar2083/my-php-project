# Pizza Backend

## Stack

- PHP 8.4
- Laravel 13
- PostgreSQL
- Nginx
- Docker
- PHPUnit
- PHPStan + Larastan
- PHP CS Fixer
- Rector
- Gitlab CI

## Requirements

- Docker
- Docker compose

## Setup

Корневой `.env` уже хранится в репозитории и содержит общие настройки без
секретных значений. Сохраните его. Локальные значения задайте в `.env.local`,
который игнорируется Git. Следующие команды создают файлы только при их отсутствии:

```bash
[ -e .env.local ] || (umask 077; touch .env.local)
[ -e app/.env ] || (umask 077; cp app/.env.example app/.env)
```

Перед первым запуском заполните корневой `.env.local`:

- `POSTGRES_PASSWORD`, `REDIS_PASSWORD`, `RABBITMQ_USER`, `RABBITMQ_PASSWORD`,
  `MINIO_ROOT_USER`, `MINIO_ROOT_PASSWORD` — локальные административные учётные
  данные сервисов. Для приложения задайте отдельные случайные
  `MINIO_APP_USER` и `MINIO_APP_PASSWORD`; не используйте root credentials.
- Для PostgreSQL задайте три разных случайных пароля `CATALOG_RUNTIME_PASSWORD`,
  `CATALOG_MIGRATOR_PASSWORD` и `CATALOG_WORKER_PASSWORD`, отличных от `POSTGRES_PASSWORD`.
- `JWT_SECRET` — случайный секрет JWT. Не используйте тестовые ключи.
- Остальные параметры берутся из корневого `.env`: `POSTGRES_DB`, `POSTGRES_USER`,
  `MINIO_BUCKET`, `PRODUCTS_CACHE_TTL` и опубликованные порты. Меняйте их локально
  только при необходимости; `FRONTEND_PORT` и `VITE_API_BASE_URL` имеют значения
  по умолчанию 5173 и `/api`.

Development PHP читает `app/.env` через bind mount. Его `APP_KEY` нужно сгенерировать
после установки Composer-зависимостей. JWT и подключения к PostgreSQL, Redis и
RabbitMQ передаются из Compose; дублировать их в `app/.env` не требуется.
При запуске Compose одноразовый `minio-init` создаёт bucket и ограниченную app
identity. PHP получает эти отдельные credentials и использует настроенный Compose
S3 disk; вручную задавать AWS credentials в `app/.env` не нужно.
Не добавляйте эти локальные файлы и секреты в Git.

MinIO и mc используются из собственных community-сборок. Перед запуском нужны
локальные образы `pizza-infra/minio-community:RELEASE.2025-10-15T17-29-55Z` и
`pizza-infra/mc-community:RELEASE.2025-08-13T08-35-41Z` либо явно заданные
`MINIO_IMAGE` / `MINIO_MC_IMAGE` в `.env.local`. Рецепты, проверки и порядок
доставки описаны в [RUNBOOK](docker/release/RUNBOOK.md#собственные-community-minio-и-mc-подготовка-не-deploy).
Уже проверенные локальные image IDs можно использовать без пересборки.

Для первого запуска сначала запустите только PHP и его зависимости
(PostgreSQL, Redis, RabbitMQ и MinIO), затем установите Composer-зависимости:

```bash
docker compose --env-file .env --env-file .env.local up -d --build --wait php
make composer-install
```

На этом шаге Nginx и frontend не запускаются. Healthcheck PHP проверяет PHP-FPM
и не требует `APP_KEY` или установленной схемы БД.

**Только если `APP_KEY` в `app/.env` пуст**, сгенерируйте ключ следующей командой.
Если ключ уже задан, пропустите её: `key:generate` может заменить существующий ключ.

```bash
docker compose --env-file .env --env-file .env.local exec -T php php artisan key:generate
```

Для новой БД выполните команды по порядку из корня проекта. Оставьте PHP и
PostgreSQL запущенными после предыдущих шагов.

```bash
make migrate
make search-init
make up
```

1. `make migrate` подготавливает роли и функцию триггера от имени `POSTGRES_USER`,
   выполняет миграции через `pizza_migrator` и проверяет права.
2. `make search-init` запускает Elasticsearch, ждёт его готовности и вызывает
   `php artisan catalog:search-reindex --recover` через `pizza_migrator` в контейнере PHP.
   Команда создаёт индекс и alias, завершает инициализацию и снимает паузу синхронизации.
   Если инициализация прервалась, после устранения причины повторите этот шаг.
3. `make up` подключает `docker-compose.catalog-worker.yml` к `docker-compose.yml`.
   PHP работает как `pizza_runtime`, а `catalog-worker` запускает `catalog:sync-products`
   как `pizza_catalog_worker`. Товары можно добавлять через admin API.

Пароли ролей берутся из `CATALOG_MIGRATOR_PASSWORD`, `CATALOG_RUNTIME_PASSWORD`
и `CATALOG_WORKER_PASSWORD` соответственно. Для локального Elasticsearch действуют
значения по умолчанию `ELASTICSEARCH_HOST=http://elasticsearch:9200`,
`ELASTICSEARCH_PRODUCTS_INDEX=products-v1`, `ELASTICSEARCH_WRITE_ALIAS=products-write`.
Если их нужно изменить, задайте значения в корневом `.env.local` до первого запуска.
Имя физического индекса и alias должны различаться.

Для следующих запусков достаточно `make up`. Чтобы запустить только воркер
с зависимостями в уже подготовленном окружении, используйте оба Compose-файла.

```bash
docker compose --env-file .env --env-file .env.local \
  -f docker-compose.yml -f docker-compose.catalog-worker.yml up -d --build --wait catalog-worker
```

## Production (этап 12.2)

Нужен Docker Compose 2.24.4+ (overlay использует `!reset`).
`make up-prod`, `make down-prod` и `make logs-prod` используют базовый файл вместе
с `docker-compose.prod.yml`. Остановка сохраняет volumes; не добавляйте `-v`.
Development и production на одном хосте следует запускать с разными
`COMPOSE_PROJECT_NAME` и `NGINX_PORT`, чтобы не заменять контейнеры друг друга.
Образы также получают отдельные имена от Compose для каждого проекта.
Переопределения при вызове Makefile передавайте аргументами, например
`make up-prod COMPOSE_PROJECT_NAME=pizza-production NGINX_PORT=8081`;
при последующих `down-prod` и `logs-prod` используйте то же имя проекта.
Не включайте development-профиль `frontend` через `COMPOSE_PROFILES` в production.

В корневом `.env.local` задайте перечисленные выше секреты сервисов и `JWT_SECRET`,
а также `APP_KEY`, `APP_URL`, `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`,
`DB_USERNAME`, `DB_PASSWORD`. Для контейнерного PostgreSQL используйте
`DB_CONNECTION=pgsql`, `DB_HOST=postgres`, `DB_PORT=5432`; согласуйте остальные
DB-параметры с `POSTGRES_DB`, `POSTGRES_USER`, `POSTGRES_PASSWORD`.
`APP_KEY` — постоянный ключ Laravel формата `base64:...`; храните его вне Git.
Compose отклоняет пустые `APP_KEY`, `JWT_SECRET` и `APP_URL` до создания контейнеров.
`APP_URL` — внешний адрес сайта, включая схему и нестандартный порт.
Production не читает `app/.env`: настройки передаются через Compose.

Первую установку выполняйте через `release.sh bootstrap` с проверенным digest
manifest и release Compose bundle: [точные команды и повторы после сбоя](docker/release/RUNBOOK.md#первая-установка-на-пустом-проекте).
Команда держит общую release-блокировку, отказывается от существующих ресурсов
проекта, поднимает только инфраструктуру и MinIO bucket, проверяет пустую БД,
регистрирует исходный state с current=null и использует обычные backup → continue.
После backup/restore-test выполняются изолированные миграции, readiness и запуск
приложения; current регистрируется только после успешных проверок.
Production Compose требует APP_URL без fallback; только release-migration
использует общий Redis lock до появления таблицы cache_locks. Cache store
приложения, включая JWT blacklist, сохраняется.
`make up-prod` не заменяет coordinator и не выполняет миграции/регистрацию релиза;
не используйте его параллельно с release-командами или для обхода bootstrap.

Production Nginx содержит собранный Vue SPA; Node.js, Vite dev server и bind
mount исходников не нужны. `/` теперь отдаёт frontend, вложенные SPA-пути
возвращают `index.html`. `/api` и `/api/*` передаются в Laravel PHP-FPM
с исходными URI, методами, телом, query и заголовками; `/up` остаётся Laravel
health endpoint. Отсутствующие API-ресурсы не подменяются HTML SPA.
HTML проверяется браузером при каждом запросе (`no-cache`), Vite assets с хешем
кэшируются на год (`immutable`). Статика без хеша требует повторной проверки
(`no-cache`). Отсутствующие JS, CSS, изображения и другие известные статические
форматы возвращают 404, в том числе вне `/assets/`; SPA fallback предназначен
для путей страниц. Dotfiles, PHP-файлы и source maps не раздаются, включая `/assets/`.
Заголовки кэширования API сохраняются от Laravel; Nginx не кэширует FastCGI-ответы.

API в Docker production-сборке всегда `/api` на том же origin. Переменные
`VITE_API_BASE_URL` и `API_PROXY_TARGET` из `.env.local` не меняют этот образ.
Сборка использует `npm ci` и lock-файл; локальные env-файлы не входят в context,
Composer `app/auth.json` и локальные кэши инструментов в `app/var` также исключены
из backend context. В frontend runtime
попадают только статика и конфигурация Nginx. Секреты доступны только
backend-контейнерам. Наружу публикуется только порт Nginx; PostgreSQL, Redis,
RabbitMQ и MinIO доступны внутри Docker-сети. Прямой Compose endpoint обслуживает
HTTP; TLS и доверие к внешнему reverse proxy настраиваются отдельно при развёртывании.
Frontend использует Node 24 для сборки и Nginx 1.30.5 в runtime. Lock-файл фиксирует
JS-зависимости; базовые Docker-теги не гарантируют побитово одинаковый образ.
Обновления базовых образов требуют повторной сборки и HTTP-проверок.

Проверка (замените 8080 своим `NGINX_PORT`):

```bash
curl -i http://localhost:8080/
curl -i http://localhost:8080/catalog/page/2
curl -i http://localhost:8080/up
curl -i -H 'Accept: application/json' 'http://localhost:8080/api/products?page=1'
curl -i -H 'Accept: application/json' http://localhost:8080/api/products/2147483647
```

Ожидаются HTML 200 для SPA, 200 для `/up` и каталога, JSON 404 для отсутствующего
товара (выберите заведомо отсутствующий ID). Для уже подготовленного изолированного
стенда HTTP-проверка использует только чтение и заведомо невалидный login:

```bash
cd frontend
PRODUCTION_URL=http://localhost:8080 npm run test:production
```

Она предполагает отсутствие товара с ID `2147483647`. Проверка передачи
`Authorization` выполняется только при переданных `PRODUCTION_TEST_TOKEN` и
`PRODUCTION_TEST_USER_EMAIL`; без токена этот тест явно пропускается.
Секретный токен не передавайте аргументом командной строки и не сохраняйте в Git.

Воспроизводимая проверка HTTP-интеграции этапа 12.2 (Node.js 24+, локальный Docker
и Compose) не требует
локальных credentials или ручной подготовки БД:

```bash
cd frontend
npm run test:production:isolated
```

Скрипт создаёт случайное имя Compose-проекта, собственные credentials, новые тома
и случайный порт на `127.0.0.1`; `.env.local` и `app/.env` не используются.
Он собирает PHP/Nginx, выполняет `nginx -t`, миграции только новой тестовой БД,
создаёт 31 товар и тестового пользователя, проверяет данные второй страницы,
MIME-типы, кэширование, JSON-ошибки, тело, query и заголовки, включая `Authorization`.
Несекретные canary-файлы позволяют проверить запреты на реально существующих
dotfiles/source maps и кэширование статики без хеша. Затем он останавливает только
свой PHP, проверяет 502/504 API при доступном SPA и пересоздаёт PHP для проверки
восстановления без перезапуска Nginx. Логи PHP/Nginx проверяются на ошибки приложения
и наличие сгенерированных секретов без вывода их содержимого.
HTTP-запросы ограничены десятью секундами;
подключение Nginx к PHP — пятью, чтение ответа сохраняет стандартный таймаут Nginx.
При завершении или ошибке удаляются контейнеры и тома только созданного тестового
проекта. Основное окружение не останавливается. Собранные образы остаются в Docker.
При принудительном завершении локального процесса используйте имя проекта
для очистки только его Docker-ресурсов; CI дополнительно выполняет описанную ниже
очистку в shell trap и `after_script`. При недоступности daemon или жёстком
завершении runner автоматическая очистка не гарантируется.

Диагностика:

```bash
make logs-prod
docker compose --env-file .env --env-file .env.local -f docker-compose.yml -f docker-compose.prod.yml ps -a
docker compose --env-file .env --env-file .env.local -f docker-compose.yml -f docker-compose.prod.yml exec -T nginx nginx -t
```

При 502 проверьте состояние и логи `php`, при 500 API — Laravel-ошибки в логах
`php` (production пишет в stderr), APP_KEY, DB credentials и наличие миграций.
Healthcheck Nginx проверяет SPA и Laravel `/up`, но не готовность схемы БД.
При ошибках загрузки JS/CSS пересоберите `nginx`, проверьте URL `/assets/` из
HTML и кэш внешнего proxy. При сбоях отчётов смотрите `report-worker`,
`outbox-worker`, `report-scheduler`, `rabbitmq` и `minio` в `make logs-prod`.

После запуска приложение будет доступно по адресу:

```
http://localhost:8080
```

(или через значение `NGINX_PORT` в `.env.local`)

## Production deploy по защищённому Git-тегу

Подготовлен `deploy-production`: push защищённого тега `vMAJOR.MINOR.PATCH`
проходит существующие проверки, production-интеграцию, публикацию образов и
manifest, затем доставляет release по SSH. Обычные branch/MR pipelines deploy
не выполняют. Git-тег не заменяет CI_PIPELINE_ID в image tags: manifest сохраняет
SHA, pipeline ID и registry digests. Deploy дополнительно сверяет publication
artifacts и берёт разрешённые файлы из commit тега, без локальных env-файлов.

На VPS доверенный адаптер проверяет целостность bundle и вызывает существующие
backup/continue под общей release-блокировкой. Первый bootstrap остаётся ручным;
автоматического destructive rollback/recovery нет. Runtime-секреты и read_registry
Deploy Token остаются на сервере. Manifest/publication evidence сохраняются в
GitLab 90 дней, серверные releases и backup автоматически не удаляются.

**VPS ещё отсутствует; production deploy и новый job в GitLab не проверены.**
Точные variables (`DEPLOY_HOST`, `DEPLOY_PORT`, `DEPLOY_USER`, `DEPLOY_ROOT`,
`SSH_PRIVATE_KEY`, `SSH_KNOWN_HOSTS`), protected tags/environment, установка
серверного адаптера, первый bootstrap и действия после сбоя описаны в
[runbook](docker/release/RUNBOOK.md#gitlab-tag-pipeline-и-ssh-deploy).
После покупки нужны подготовка VPS, доверенного SSH-доступа, Registry login,
production runtime, DNS/HTTPS и проверка SPA/API. Локальная проверка без сервера:

```sh
node --test docker/release/deploy-ssh.test.mjs
```

## Release manifest и запуск готовых образов

`docker-compose.release.yml` применяется **третьим**, после `docker-compose.yml`
и `docker-compose.prod.yml`. Это отдельный режим: существующий `make up-prod`
по-прежнему собирает исходники и для запуска release-образов не подходит.
Release overlay удаляет development-сервис `frontend` даже при включённых profiles,
убирает `build` у всех пяти прикладных сервисов и задаёт обязательные `PHP_IMAGE`
и `NGINX_IMAGE`. PHP, report-worker, outbox-worker и report-scheduler получают
одну ссылку `PHP_IMAGE`; Nginx получает `NGINX_IMAGE`.
Volumes, сети, команды, environment, healthchecks и зависимости остальных
сервисов наследуются без изменений. Инфраструктурные образы пока сохраняют
существующие теги; manifest фиксирует только два прикладных образа.

Формат JSON manifest v1:

| Поле | Значение |
|---|---|
| `schema_version` | Число `1` |
| `git_sha` | Полный Git SHA исходников проверенных образов, 40 lowercase hex |
| `pipeline_id` | Положительный GitLab pipeline ID как строка |
| `deployment_config.version` | Число `1`, версия контракта release Compose |
| `deployment_config.git_sha` | Тот же SHA; Compose-файлы нужно брать из этого коммита |
| `images.php` | Полная ссылка `<CI_REGISTRY_IMAGE>/php@sha256:<64 hex>` |
| `images.nginx` | Полная ссылка `<CI_REGISTRY_IMAGE>/nginx@sha256:<64 hex>` |

Обе ссылки должны принадлежать одному Registry project. Теги, локальные image IDs,
credentials в URL и неизвестные поля отклоняются. Секреты, домен, runtime environment
и Docker credentials в manifest не входят. Это описание формата, а не manifest
существующего production-релиза.

Существующий CI публикует `php:$CI_PIPELINE_ID` и `nginx:$CI_PIPELINE_ID` после
проверки экспортированных образов. После **успешной публикации обоих образов**
следует получить их Registry manifest digests и передать полные ссылки как
`PHP_IMAGE`/`NGINX_IMAGE`. Локальный `.Id` из `production-images.ids` — не Registry
digest. Нельзя подменять ссылки на digest тегами, даже тегом pipeline.
После успешных push job `publish-production` сохраняет только image IDs и
RepoDigests двух образов. Следующая стадия `release`, job `release-manifest`
на Node.js 24, получает эти artifacts и создаёт `reports/release.json`.
Она требует совпадения IDs с образами, проверенными integration job, и ровно
одного Registry digest для каждого ожидаемого repository. Чужие, отсутствующие,
неоднозначные digest и локальные IDs вместо Registry references отклоняются.
Artifact manifest сохраняется на один день; runtime secrets в него не входят.
Версия приложения / идентификатор релиза — `pipeline_id` внутри Registry project;
`schema_version` обозначает формат JSON, а не версию приложения. Новый релиз
получает новый pipeline ID. Перед обоими push `check-release-tags.sh` проверяет
отсутствие обоих тегов. Любой существующий тег (даже с теми же байтами), ошибка
доступа или неожиданный ответ Registry блокирует публикацию. После частичного
push нужен новый pipeline; повторная публикация этого ID намеренно запрещена.
`resource_group: application-release-publication` сериализует publish jobs проекта.
Защита действует для сотрудничающих CI jobs; запрет перезаписи/удаления release-тегов
для других Registry writers нужно отдельно настроить в GitLab Registry. Не удаляйте
эти теги для повторного использования ID. Проверка использует явный ответ Docker
`no such manifest`; изменение формата CLI приведёт к безопасному отказу.
Workflow rules и условия публикации образов сохранены. Ошибка любого push
блокирует генерацию manifest; ошибка генерации оставляет образы в Registry,
но не создаёт успешный release artifact. Такая ошибка не откатывает публикацию.

Утилита требует Node.js 24+ там, где создаётся/проверяется manifest.
Задайте `RELEASE_MANIFEST` и `RELEASE_ENV` как пути к выбранным файлам.
Сценарии ниже выполняются в отдельном shell-блоке с `set -eu`: ошибка любой
обязательной команды завершает блок ненулевым кодом. Не продолжайте работу
с Compose после ошибки и не объединяйте сценарии как попытку fallback.

Создание нового manifest:

```bash
(
  set -eu
  : "${RELEASE_MANIFEST:?Set a new manifest path}" "${RELEASE_ENV:?Set a new env path}"
  # CI_COMMIT_SHA, CI_PIPELINE_ID, PHP_IMAGE, NGINX_IMAGE заданы вызывающей стороной.
  node docker/release/manifest.mjs create "$RELEASE_MANIFEST"
  node docker/release/manifest.mjs validate "$RELEASE_MANIFEST"
  node docker/release/manifest.mjs export-env "$RELEASE_MANIFEST" "$RELEASE_ENV"
)
```

Проверка и экспорт уже существующего manifest (только осознанно выбранного):

```bash
(
  set -eu
  : "${RELEASE_MANIFEST:?Set the existing manifest path}" "${RELEASE_ENV:?Set a new env path}"
  node docker/release/manifest.mjs validate "$RELEASE_MANIFEST"
  node docker/release/manifest.mjs export-env "$RELEASE_MANIFEST" "$RELEASE_ENV"
)
```

`export-env` повторно читает и валидирует manifest, записывает полный env-файл
с правами `0600` во временный каталог рядом с итоговым файлом, закрывает и
синхронизирует запись, затем публикует файл атомарным hard link без перезаписи.
Существующий файл, каталог или symlink на месте `RELEASE_ENV` приводит к ошибке.
Временный каталог удаляется при обычном успехе и исключениях. Нужна поддержка
hard links файловой системой каталога назначения (обычная Linux filesystem);
если публикация невозможна, команда завершается ненулевым кодом, без fallback.
Не используйте shell-перенаправление команды `env` для создания release.env.
После SIGKILL или потери питания может остаться временный каталог; итоговый
файл при этом либо отсутствует, либо содержит полностью подготовленные данные.

Manifest создаётся эксклюзивно, без времени генерации и произвольных env-полей.
Повторное создание по существующему пути завершается ошибкой. Это защита утилиты
от перезаписи, не подпись и не серверная защита релиза от изменения. Валидатор
проверяет структуру, но не обращается к Registry и не доказывает происхождение
образов. Связь digest с проверенными образами и SHA должен обеспечить publish job
через проверенные IDs и RepoDigests после обоих push. Сохраняйте manifest вместе с тремя
Compose-файлами из `deployment_config.git_sha`; формат версии 1 предполагает
одинаковую архитектуру сервера и опубликованных образов.

Для одного только Compose Node.js не нужен: используется подготовленный
несекретный `release.env`. Команды состояния ниже требуют Node.js 24+ на сервере.
Не добавляйте в release.env runtime credentials. Для проверки
конфигурации без вывода значений секретов:

```bash
# Shell environment имеет приоритет над --env-file; исключаем подмену версии.
unset PHP_IMAGE NGINX_IMAGE
COMPOSE_PROFILES= docker compose --env-file .env --env-file .env.local \
  --env-file /path/to/release.env \
  -f docker-compose.yml -f docker-compose.prod.yml -f docker-compose.release.yml \
  config --quiet
```

Во всех последующих операциях используйте те же env-файлы, три Compose-файла
и постоянный `COMPOSE_PROJECT_NAME`. Compose сам не проверяет синтаксис digest:
не используйте произвольный release.env вместо вывода валидатора. Получение образов
выполняется через `pull`, запуск — через `up --no-build`; команды `build` и
`make up-prod` в этом режиме не используются. Исходники `app/` и `frontend/`
на сервере не нужны. Runtime credentials остаются в отдельно подготовленном
закрытом `.env.local`, не в manifest и не в artifacts.

При обычном обновлении приложения запрашивайте только `pull php nginx` с теми же
Compose/env аргументами: все PHP-сервисы используют общую ссылку. Не выполняйте
общий `pull` для инфраструктуры. Теги PostgreSQL/Redis/RabbitMQ/MinIO сохраняются;
их обновление — отдельная операция. Эти теги пока изменяемы, поэтому manifest
обеспечивает точность прикладных образов, а не всей инфраструктуры.
Для просмотра только используемых образов без environment и секретов замените
`config --quiet` на `config --images`; четыре PHP-сервиса должны иметь digest
`images.php`, Nginx — `images.nginx` (Compose может убрать дубликаты из списка).
Автоматический тест ниже проверяет соответствие отдельно для каждого сервиса.

Локальная сборка без запуска контейнеров и без Registry:

```bash
docker build --target prod -f docker/php/Dockerfile -t pizza-php:local-check .
docker build --target prod -f frontend/Dockerfile -t pizza-nginx:local-check frontend
docker run --rm --network none --entrypoint nginx pizza-nginx:local-check -t
```

Это проверка сборки, не источник Registry digest. Полная изолированная проверка
существующих production-сборок: `node frontend/tests-production/run.js` (создаёт
собственный временный Compose project, не использует development environment).
Для получения реального `reports/release.json` нужны настроенный GitLab Registry,
доступ CI и успешные обязательные стадии pipeline. Публикация загружает проверенный
архив, сверяет IDs и не выполняет build. Не запускайте publish вручную для обхода
проверок. До появления VPS нельзя проверить серверные pull, запуск, миграции,
TLS/домен, восстановление и реальный deploy; эта инструкция их не выполняет.

Первая установка с этим overlay выполняется через `release.sh bootstrap` из
[runbook](docker/release/RUNBOOK.md): подготовка исходного состояния передаёт
работу обычным backup/continue. Миграции выполняются в отдельном одноразовом
контейнере того же закреплённого PHP image с `--force --isolated=75`.
Overlay сам не реализует SSH или TLS; tag deploy-job описан в runbook. Явный rollback/recovery
и отдельные backup-команды описаны ниже.

Проверки без запуска контейнеров, миграций, Registry и локальных env-файлов:

```bash
node --test docker/release/release.test.mjs
node --test docker/release/published-manifest.test.mjs docker/release/release-tags.test.mjs
```

Тесты проверяют manifest/CLI, запрет перезаписи и раскрытия входных данных при
ошибках, отсутствие build/frontend в объединённом Compose (даже с profiles `*`),
одинаковый PHP digest и сохранение остальных production-настроек. Используются
только публичные fixtures и временные каталоги; Docker daemon не требуется.

## Состояние релизов и проверка перед deploy

Сводная инструкция и действия при отказе: [Release runbook](docker/release/RUNBOOK.md).

`docker/release/release.sh` поддерживает read-only `status` и `check`, а также
команды `prepare-backup` / `backup` для подготовки и проверенной offline-копии,
а также описанные ниже `accept-backup` / `mark-migrating` для ручной фиксации
состояния backup.
Команды `status` и `check` не создают/изменяют состояние, не скачивают образы, не запускают
и не останавливает сервисы, не выполняет миграции или переключение версии.
Нужны Linux, Node.js 24+, util-linux `flock`, а для `check` — Docker CLI/Compose.
Docker daemon, SSH и Registry для проверки конфигурации не требуются.

Каталог состояния должен быть заранее подготовлен и закрыт от посторонней записи
(рекомендуются `0700` для каталога и `0600` для state.json). Его нельзя удалять,
заменять или копировать в другое место во время операций: блокировка привязана
к inode каталога. Все будущие операции записи должны использовать этот же каталог
и протокол блокировки. Несогласованный каталог состояния означает отказ, не
автоматическую инициализацию или восстановление из временных файлов.

Формат `state.json` v1:

| Поле | Содержание |
|---|---|
| `schema_version` | `1` |
| `project` | Постоянное имя Compose project; при существующей установке — её фактическое имя |
| `revision` | Неотрицательное целое, увеличивается при переходе |
| `current`, `previous` | Полные проверенные manifest успешных релизов либо `null` |
| `operation` | `{ "manifest": ..., "phase": ... }` либо `null` |

Начальное состояние формируется библиотекой `initialState(project)`:
revision 0, current/previous/operation равны null. Его явная регистрация через
`persist(directory, null, state)` допустима только для новой установки, под
блокировкой; готовой команды инициализации пока нет. Существующую установку
нельзя регистрировать как пустую: сначала нужно установить её реальный project
и релиз. Отсутствующий, повреждённый или неподдерживаемый state.json даёт ошибку.

Идентичность релиза — SHA-256 нормализованных значений всех полей manifest,
включая оба image digest. Тот же pipeline ID с изменённым manifest конфликтует
с сохранённым релизом. Незавершённая операция допускает только свой manifest.
Другой релиз не может молча продолжить её; явная команда rollback/recovery описана ниже.

Библиотека допускает последовательные фазы:

```text
prepared → images_ready → quiescing → quiesced → backup_ready
         → migrating → migrated → starting → verified → committed
```

Ранние фазы до `quiesced` выполняет `prepare-backup`; команда `backup` объединяет
подготовку с созданием и проверкой копии до `backup_ready`. Команда `continue`
выполняет миграции, запуск, health checks и фиксацию. SSH/VPS/TLS
не реализованы. `begin` того же
текущего релиза или той же операции не меняет состояние. Пропуск фаз, смена
manifest в операции и неявный возврат previous запрещены. Commit обновляет
current/previous и завершает operation одной записью. Фазы не доказывают,
что соответствующие действия действительно выполнены: coordinator проверяет
реальные контейнеры и evidence перед переходами, используя описанные ниже журналы.
Явный snapshot recovery после failed upgrade выполняется командой `release.sh recover`; границы и точные команды приведены в runbook.

Запись библиотеки `persist` требует открытого read-only FD 9 на каталог состояния
и эксклюзивной `flock` на нём. Она проверяет ожидаемое старое состояние, допустимый
следующий переход и неизменность project. Новый JSON записывается и синхронизируется
в закрытом временном каталоге рядом с state.json. Первая регистрация использует
hard link без перезаписи; обновление — атомарный rename, затем fsync каталога.
При обычной ошибке до публикации старые current/previous остаются целыми.
После SIGKILL возможен временный каталог; он не считается состоянием и не
восстанавливается автоматически. Ошибка fsync после rename означает неопределённый
результат подтверждения записи: сначала нужно перечитать состояние, а не повторять
переход вслепую. Требуется filesystem с соответствующими Linux-семантиками.

Команды (аргументы-пути должны указывать на заранее подготовленные файлы):

```bash
sh docker/release/release.sh status /path/to/state-directory
sh docker/release/release.sh check /path/to/state-directory \
  /path/to/release.json /path/to/compose-bundle /path/to/runtime.env
```

Обе команды берут неблокирующую эксклюзивную flock; конкурирующая операция
завершается ненулевым кодом без ожидания и без записи файлов. `status` выводит
только project, revision, идентификаторы current/previous и текущую фазу.
`check` проверяет manifest и совместимость с состоянием, затем выполняет только
`docker compose config --format json`, удерживая вывод в памяти. Доставляемый
bundle содержит три Compose-файла из коммита manifest; серверный адаптер создаёт
в нём пустой `.env`. Runtime.env передаётся отдельно и содержит полные закрытые
настройки приложения и сервисов. Compose project берётся
из состояния через явный `--project-name`, а ссылки на образы — из manifest,
с приоритетом над shell/env-файлами. Проверяются отсутствие build, frontend
и bind mounts, точные прикладные образы и production environment PHP.
Содержимое конфигурации и ошибки Docker не выводятся: они могут содержать секреты.

Дочерний Compose получает только явный список переменных окружения:
`PATH`, `HOME`, `XDG_CONFIG_HOME`, `XDG_RUNTIME_DIR` для поиска CLI/config;
`DOCKER_CONFIG`, `DOCKER_CONTEXT`, `DOCKER_HOST`, `DOCKER_API_VERSION`, `DOCKER_TLS`,
`DOCKER_TLS_VERIFY`, `DOCKER_CERT_PATH`, `SSH_AUTH_SOCK` для конфигурации подключения;
`HTTP_PROXY`, `HTTPS_PROXY`, `NO_PROXY` и их lowercase-варианты, `SSL_CERT_FILE`,
`SSL_CERT_DIR` для proxy/CA. Значения не печатаются. Другие shell-переменные,
включая `DB_*`, `APP_*`, переменные портов и произвольные `COMPOSE_*`, не наследуются.
`COMPOSE_PROFILES` принудительно пуст, `PHP_IMAGE`/`NGINX_IMAGE` берутся из manifest.
Runtime.env загружается после пустого bundle/.env. Настройки приложения
нужно задавать в runtime.env; ссылки на посторонние shell-переменные внутри них
не поддерживаются. Окружение самого Node/shell и доверенный PATH эта фильтрация
не изолирует; она относится только к дочернему процессу Compose.

`check` не проверяет доступность образов, их происхождение, здоровье сервера,
backup, совместимость миграций или побайтовое соответствие bundle Git SHA.
Успешная проверка не означает разрешение или выполнение deploy. Установленные
в production volumes и сети эти команды не меняют.

Безопасные тесты (fixtures, fake Docker и Compose config; без daemon/Registry):

```bash
node --test docker/release/release.test.mjs docker/release/deploy.test.mjs
```

## Подготовка релиза к backup

`prepare-backup` выполняет только раннюю часть release coordinator: проверку,
получение двух закреплённых образов и остановку writers до `quiesced`.
Команда **останавливает приложение**. Это не проверка без изменений и не полный
production deploy; не запускайте её для текущего окружения ради теста.

Для будущего согласованного релиза (все пути и настройки готовятся оператором):

```sh
(
  set -eu
  sh docker/release/release.sh prepare-backup "$STATE_DIRECTORY" \
    "$RELEASE_MANIFEST" "$COMPOSE_BUNDLE" "$RUNTIME_ENV" \
    "$BACKUP_CONFIG" "$BACKUP_ROOT"
)
```

Нужны заранее зарегистрированный state.json, каталог состояния 0700 у пользователя
команды, корректный manifest, три release Compose-файла и публичный `.env` в bundle,
закрытый runtime env и существующие backup settings/root из раздела резервных
копий. `prepare-backup` не создаёт новую установку; для неё есть
`release.sh bootstrap` из runbook. При `current=null` допускается существующий baseline согласно прежнему
backup-контракту; происхождение его данных не устанавливается автоматически.
Побайтовое соответствие bundle Git SHA по-прежнему обеспечивает оператор.

Весь процесс удерживает одну неблокирующую FD 9 / flock:

1. Проверяются manifest, совместимость с состоянием, project и production Compose.
   Проверяется существующая topology через backup inventory. Для зарегистрированного
   current реальные PHP/Nginx image IDs должны соответствовать его digest references.
   Неизвестные/дублирующиеся writers, paused/restarting/dead/OOM и уже завершившиеся
   с ошибкой контейнеры запрещены до первой остановки.
2. Сохраняется `prepared`. Через Docker pull получаются **только** PHP/Nginx digest
   references manifest; каждый reference проверяется через локальный image inspect
   и RepoDigests; OS/architecture должны совпасть с локальным Linux daemon.
   Лишь после успеха обоих записывается `images_ready`.
   PostgreSQL, MinIO и другие инфраструктурные образы не обновляются.
3. Существующий backup preflight проверяет tools, источник и место на диске.
   `utility_image` остаётся явно выбранным локальным PHP image ID из backup settings;
   его инструменты проверяются прежним helper, он не обязан совпадать с candidate.
   После preflight атомарно сохраняется закрытый `quiesce-<operation>-<revision>.json`:
   ID/service/image/StartedAt writers, project, operation, исходная revision и SHA-256
   конфигурации вместе с backup settings/root. Пароли и содержимое runtime env
   в план не записываются. Валидный preflight receipt разрешает запись `quiescing`.
4. По закреплённым container IDs останавливаются nginx, report-scheduler,
   outbox-worker, report-worker, PHP, minio-init (если есть), затем MinIO.
   Используются фактические Docker StopSignal/StopTimeout контейнеров, включая
   production grace period outbox/scheduler. Перед каждой остановкой повторно
   проверяется topology и StartedAt, после неё — реальное состояние контейнера,
   ExitCode 0 и отсутствие OOM. Уже корректно остановленные/не запущенные created
   контейнеры не получают повторный stop. PostgreSQL остаётся запущенным.
5. Финальная backup inventory требует остановки всех writers, отсутствия иных
   running writable mounts MinIO и SQL client sessions. Только затем записывается
   `quiesced`. Создание backup, миграции, запуск новой версии и rollback не выполняются.

Повтор с тем же manifest продолжает `prepared`, `images_ready` или `quiescing`.
Успешно остановленные контейнеры не останавливаются снова; образы повторно pull
только в незавершённой `prepared`. В `images_ready` и далее проверяется их локальное
наличие. Потерянный локальный образ блокирует продолжение, без обращения к Registry
во время частичной остановки. Повтор в `quiesced` заново проверяет образы, readiness,
план и итоговую inventory, сохраняя байты/revision state.json. Уже текущий релиз
получает только проверку конфигурации и никогда не останавливается заново.
Поздние фазы и другой manifest отклоняются до действий adapter.

При сбое preflight никто не останавливается. Сбой stop или финальной проверки
оставляет `quiescing`; ошибка/тайм-аут Docker stop не считается подтверждением
успешного завершения. Последующие writers не затрагиваются. После устранения
причины повтор проверяет фактические контейнеры. Перезапуск/замена контейнера,
изменённые runtime/backup settings/root, потерянный/повреждённый план или ненулевой
exit/OOM блокируют автоматическое продолжение и требуют разбора оператором.
План нельзя удалять или редактировать для обхода проверки. SIGKILL после
успешного stop допускает продолжение с сохранённым планом. Самопроизвольное
автоматическое восстановление state, restart/rollback и снятие блокировок отсутствуют; явный rollback описан ниже.

Команда использует тот же локальный Docker socket `/var/run/docker.sock`, что
backup; remote host/context из shell игнорируются. Registry login команда не делает:
используется заранее подготовленный Docker config (`HOME`/`DOCKER_CONFIG`). Вывод
Docker и ошибки с credentials наружу не передаются. Как и backup, coordinator
требует запрета внешних writers и административных stop/start/topology изменений
на время операции: release lock не блокирует прямой доступ к Docker/БД.

Тесты работают с fake adapter/Docker и временными файлами, без Registry и
production-сервисов; проверяют также повтор после SIGKILL и каждый stop:

```sh
node --test docker/release/coordinator.test.mjs
```

## Единый процесс подготовки и проверенного backup

Команда `backup` вызывает тот же coordinator подготовки, затем существующие
`createBackup`, `verifyBackup`, `restoreTest` и `recordVerifiedBackup` через API.
Одна FD 9 / flock удерживается от первой проверки до фиксации `backup_ready`:
между остановкой writers, dump, snapshot, проверкой и записью state lock не
освобождается. Конкурирующие `release.sh` и `backup.sh` для того же каталога
немедленно завершаются с ошибкой. Дочерние CLI backup не запускаются.

```sh
(
  set -eu
  sh docker/release/release.sh backup "$STATE_DIRECTORY" \
    "$RELEASE_MANIFEST" "$COMPOSE_BUNDLE" "$RUNTIME_ENV" \
    "$BACKUP_CONFIG" "$BACKUP_ROOT"
)
```

Аргументы и требования к окружению совпадают с `prepare-backup`. Если подготовка
уже достигла `quiesced`, она повторно проверяет закреплённые образы, план остановки,
runtime/backup configuration и реальную остановку writers. Копия создаётся только
после этих проверок. Формат backup v1 не изменён: PostgreSQL custom dump/globals,
offline MinIO ZIP, metadata и COMPLETE, прежние права и атомарная публикация.

Перед `backup_ready` обязательны контрольные суммы, PostgreSQL TOC, соответствие
project/source release/target operation/revision, затем изолированный restore-test:
новый PostgreSQL с восстановлением dump и отдельный MinIO с чтением версий объектов
по S3 API. После restore ещё раз проверяются неизменность контейнеров и остановка
всех writers. `recordVerifiedBackup` повторяет TOC/metadata/hash checks перед
атомарным переходом. Команда никогда не возобновляет writers, не запускает новую
версию и не выполняет миграции. PostgreSQL остаётся запущенным.

Успех возвращает JSON `{ "phase": "backup_ready", "backup_path": "..." }`.
Current/previous не меняются. Повтор уже текущего релиза не создаёт копию и не
останавливает сервисы. Самостоятельная `prepare-backup` сохраняет прежний предел
`quiesced`; использовать её вместо `backup` для принятой копии не требуется.

ID каждой попытки — SHA-256 JSON-массива `[project, operation_id,
quiesced_revision, attempt]`, начиная с attempt 0. Это обычный допустимый 64-hex
backup ID, без нового формата state/metadata или изменяемого указателя на копию.
Поэтому новый процесс после прерывания находит свою попытку детерминированно:

- Готовый каталог копии всегда заново проверяется и восстанавливается; ошибка
  блокирует процесс, без перезаписи или обхода повреждённой опубликованной копии.
- Если есть только `.claim-ID`, ID не используется повторно. Следующая попытка
  получает другой ID. Сохраняются reservation и оставшийся после SIGKILL partial
  для диагностики; ручная очистка и retention не добавлены.
- После публикации, но до `backup_ready`, повтор использует ту же готовую копию.
  Повтор после `backup_ready` также заново выполняет verify/restore, сохраняя
  байты state.json и revision. Для этого не требуется место под новую копию;
  ресурсы для изолированного restore по-прежнему необходимы.
- Отсутствующая копия в `backup_ready` запрещает продолжение без создания замены.
  До первого принятия отсутствие готового каталога при существующей reservation
  трактуется как незавершённая попытка: создаётся новая копия под новым ID.
  Нестандартные/символьные ссылки вместо claim или каталога копии запрещены.

Ошибка создания, verify, restore или финальной записи оставляет `quiesced`
(при ошибке подготовки — последнюю достигнутую фазу). Если `backup_ready` уже
был записан, ошибка повторной проверки не стирает это прежнее состояние, но
команда завершается ненулевым кодом и никуда дальше не переходит. Для диагностики
используйте read-only `release.sh status`, готовые каталоги, `.claim-*` и
`.partial-*`; содержимое data files может быть чувствительным. Не удаляйте claim
и не правьте state ради повторного использования ID. Изменения topology/StartedAt,
конфигурации или плана остановки запрещают автоматическое продолжение.

Единая команда принимает только собственные детерминированные попытки этой
operation/revision. Копии с ручными ID по-прежнему обслуживаются существующими
`backup.sh` и `accept-backup`; автоматический поиск произвольных чужих копий
не выполняется. Lock не блокирует прямое административное изменение Docker/БД;
внешние writers и изменения файлов в доверенном backup root нужно исключить.
SIGKILL или потеря daemon могут оставить помеченные restore-ресурсы для ручного
разбора согласно прежним ограничениям restore-test.

Локальные тесты без Registry и production, с fake adapter и реальными форматными
проверками файлов/state:

```sh
node --test docker/release/coordinator-backup.test.mjs docker/release/coordinator.test.mjs
```

## Продолжение после backup_ready

Команда `continue` реализует оставшиеся фазы coordinator. Она **выполняет миграции
и заменяет контейнеры приложения**; это не dry-run. Ниже только шаблон для будущей
согласованной операции, не инструкция запускать deploy на текущем окружении:

```sh
(
  set -eu
  sh docker/release/release.sh continue "$STATE_DIRECTORY" \
    "$RELEASE_MANIFEST" "$COMPOSE_BUNDLE" "$RUNTIME_ENV" \
    "$BACKUP_CONFIG" "$BACKUP_ROOT"
)
```

Первое выполнение разрешено только из `backup_ready`, полученного командой
`backup` для того же manifest/configuration. Оно повторяет проверку/restore копии,
проверяет локальные pinned образы и реальную topology. Pull, build, Registry login
и обновление infrastructure images не выполняются. Ручная команда `mark-migrating`
не заменяет эту подготовку: migrating без launch journal запрещён.
Общая FD 9 / flock удерживается до завершения команды, включая ожидание миграций.

В закрытом `launch-<operation>-<backup-ready-revision>/` атомарно сохраняются:

- `plan.json`: исходное состояние, backup path, закреплённые IDs/images/config hashes
  контейнеров, сети и fingerprint runtime/backup configuration.
- `compose.json`: разрешённый снимок Compose со всеми runtime environment значениями.
  **Он содержит секреты**, имеет права 0600 внутри каталога 0700 и не должен
  попадать в Git, CI artifacts или логи. Сам plan хранит только их fingerprints.
  Existing infrastructure images закреплены по локальным IDs. Зависимости из
  снимка удалены: coordinator сам управляет последовательностью без неявного up.
- Неизменяемые журналы create/start intent, созданных IDs, StartedAt сразу после наблюдаемого старта,
  завершения миграции и очистки. Они позволяют продолжить прерванный шаг и
  запрещают принятие изменённого/удалённого контейнера за прежний.

Последовательность:

1. `migrating` сохраняется до действий с БД. Отдельный именованный
   `release-migration` создаётся из candidate PHP image с новым environment.
   Target DB и подключения прежних PHP/workers должны совпадать с локальным
   PostgreSQL, включённым в backup; переключение на другую БД этим шагом запрещено.
   После readiness PostgreSQL/Redis/RabbitMQ запускается
   `php artisan migrate --force --isolated=75 --no-ansi`. Laravel применяет свой
   обычный порядок миграций; cache isolation lock занят другим запуском — ошибка,
   не пропуск с успешным exit code. Контейнер не удаляется автоматически.
2. `migrated` записывается только после наблюдаемого exit 0 без OOM/restart.
   При SIGKILL coordinator повтор ждёт тот же контейнер либо принимает его
   завершённый результат. Ошибочная/частичная миграция **не запускается повторно**:
   остаются migrating и контейнер для разбора. Потеря контейнера после start intent
   также блокирует продолжение. Тайм-аут ожидания — 300 секунд за вызов; саму
   миграцию этот тайм-аут не убивает, следующий вызов наблюдает тот же процесс.
3. После `starting` запускается прежний MinIO на том же томе и проверяется health
   инфраструктуры. Затем создаётся и запускается новый PHP, проверяется PHP-FPM
   health, `migrate:status` и read-only readiness из его реальной конфигурации:
   PostgreSQL SELECT, Redis PING, RabbitMQ connect/close и S3 ListObjectsV2.
   Ничего не публикуется в очереди, объекты и bucket не создаются.
4. Только после readiness зависимостей по одному запускаются report-worker,
   outbox-worker, scheduler, затем Nginx. Каждый этап проверяет health уже
   подготовленных сервисов. Production health probes workers проверяют ожидаемый
   PHP PID 1 после entrypoint; это проверка процесса, а не успешной доставки jobs.
   HTTP ingress появляется последним, после готовности PHP/infra/workers.
5. Проверяются health всех девяти long-running сервисов, read-only зависимости
   и JSON-каталог через внутренний HTTP Nginx. Только затем возможны `verified`
   и атомарный `committed`: current становится candidate, previous — прежним current.
   Удаляется только подтверждённый завершённый migration container. После этого
   пишется `release-succeeded.json` с событием `release_succeeded` и выводится
   такой же success event. Формат state.json v1 и существующая фаза committed
   сохранены; новый enum успешного состояния не вводился.

Каждый повтор проверяет manifest, configuration fingerprint, backup и frozen
snapshot. Все действия используют закрытый snapshot, а изменения исходного
bundle/runtime/settings дополнительно блокируют процесс. Unknown/duplicate services,
чужие labels, другие image IDs, изменения Config/HostConfig/mounts/networks,
OOM, restart или изменение StartedAt запрещены. Docker default OomKillDisable
`null`/`false` нормализуется; `true` и остальные отличия не игнорируются.
Повтор уже committed релиза проверяет актуальный health и завершает только
необходимую очистку/запись success receipt, не повторяя migrate или start.

При ошибке нет success event и перехода к следующей фазе. При сбое записи commit
сначала перечитывается состояние при повторе, без перезапуска миграции. Если commit
уже опубликован, но очистка не удалась, current уже новый, а команда вернёт ошибку;
повтор завершит очистку после проверок. Старые success receipts являются историей,
а не доказательством текущего health. Не удаляйте journal и контейнер миграции
ради автоматического повторного исполнения.

Запуск сервисов не является транзакцией: при позднем отказе часть уже прошедших
readiness сервисов может работать, состояние останется starting/verified.
Команда continue сама не запускает откат. Явный rollback/recovery описан ниже;
backup и journal необходимо сохранить для разбора оператором. Release lock не блокирует прямой Docker,
SQL или внешних writers; таких изменений во время операции быть не должно.
Секретные snapshot и исторические журналы требуют защищённого хранения/retention.

Проверки без Registry и production:

```sh
node --test docker/release/release-run.test.mjs docker/release/release-readiness.test.mjs
# Opt-in: существующий локальный production PHP image с CLI, без сети/данных приложения.
RELEASE_RUNTIME_DOCKER_TEST=1 node --test docker/release/release-runtime-docker.test.mjs
```

Fake Docker тестирует весь переход и отказ/SIGKILL на каждом критическом шаге.
Изолированный Docker подтверждает реальный Compose create/start/wait, environment
с литеральным `$`, неизменность inspection после старта и PID 1 health probes.
Его инфраструктура/миграция — контролируемые PHP fixtures, не настоящий Laravel
upgrade. Новый readiness helper отдельно проверяется с private fake bootstrap;
полный upgrade с реальными jobs и рабочей схемой БД требует изолированного
стенда с candidate images, реальный production этим не проверен.


## Rollback и recovery неудачного релиза

`rollback` — отдельная явная операция под тем же FD 9 / flock. Команда принимает
manifest **неудачного candidate**, его исходный Compose bundle/runtime и backup config.
Следующий шаблон изменяет состояние и запускает/останавливает контейнеры; он не dry-run
и не предназначен для запуска на текущей среде без отдельного согласования deploy:

```sh
sh docker/release/release.sh rollback "$STATE_DIRECTORY" \
  "$RELEASE_MANIFEST" "$COMPOSE_BUNDLE" "$RUNTIME_ENV" \
  "$BACKUP_CONFIG" "$BACKUP_ROOT"
```

Допустимые случаи:

| Исходная фаза | Результат |
| --- | --- |
| `backup_ready`, есть `current` и сохранены прежние контейнеры | Проверка backup, `rolling_back`, запуск прежней версии, health checks, `rollback_succeeded` |
| `migrating`, `migrated`, `starting`, `verified` | `recovery_required`, остановка проверенных writers; ненулевой код, без запуска прежней версии |
| Уже завершённый rollback | Повторная проверка backup/health, завершение записи receipt без повторного start |
| Нет current, backup не подтверждён, release уже committed, отсутствуют или изменены журналы/контейнеры | Отказ без запуска writers и без объявления успеха |

Автоматический откат возможен **только до потенциального изменения схемы**.
Даже failed migration или migrating без start receipt могут означать частичный DDL.
Команда не выполняет `migrate:rollback`, reverse migrations, импорт PostgreSQL или
распаковку MinIO в рабочие тома. Backup проверяется существующими file hashes,
metadata/candidate/revision binding, `pg_restore --list` и реальным restore-test
в изолированных ресурсах. Перед каждым действием повторно проверяются file hashes,
configuration fingerprint, состояние и topology; повреждённая копия не заменяется новой.

Для автоматического rollback используются только **сохранённые исходные контейнеры**
из quiesce journal и образы current с проверенными локальными RepoDigests/platform.
Нет pull, build, Compose up или попытки восстановить потерянный контейнер по догадке.
Сверяются IDs/images/StartedAt, подключения к backed-up БД, Config/HostConfig/mounts,
сети, OOM/restarts и коды завершения. Если есть launch plan, исходные descriptors
должны точно совпадать. Новая конфигурация не применяется к старой версии.
Сначала готовы PostgreSQL/Redis/RabbitMQ и MinIO, затем PHP и read-only dependency
probes; workers и ingress запускаются последовательно. Используются те же health
checks девяти сервисов и HTTP JSON-каталога, что в continue. Только после них
операция очищается из state: current/previous остаются прежними, revision увеличивается.
`rollback-succeeded.json` хранит событие с failed/current release IDs.

Каталог `recovery-<failed-operation>/` (0700) служит durable intent ещё до смены фазы:
prepare-backup, backup и continue для этого candidate после его появления запрещены.
Неизменяемые plan и start/stop receipts (0600) фиксируют исходное состояние,
backup path и fingerprints без environment/secrets. После SIGKILL повтор команды
использует тот же план и наблюдает прежний контейнер. Удалённый, перезапущенный или
успевший завершиться после незаписанного старта контейнер запрещено запускать заново
вслепую. После успешного rollback новая попытка релиза должна иметь новый manifest /
pipeline ID; удалять recovery intent ради повторного использования старого запрещено.

В `recovery_required` сохраняются launch plan, backup и migration container/result.
Сначала проверяется существующий launch journal, затем writers останавливаются
в прежнем безопасном порядке (ingress первым, MinIO последним). Повтор продолжает
только остановку и всегда возвращает ошибку, а не rollback success. Незавершённый
migration process автоматически не останавливается и не перезапускается: оператору
нужно проверить его состояние до любых ручных действий с БД. `recovery-required.json`
с причиной `schema_may_have_changed` появляется после подтверждённой остановки writers.

Для явного восстановления snapshot после failed upgrade добавлен `release.sh recover`:
[команды, предусловия и повторы](docker/release/RUNBOOK.md#snapshot-recovery-после-возможного-изменения-схемы).
Он использует тот же lock, backup verifier, ZIP helper и release create/start/health
протокол. PostgreSQL globals/dump с owners/ACL и MinIO восстанавливаются в новые
тома; исходные тома и backup сохраняются. После readiness атомарно снимается
recovery_required и сохраняется state.data. Последующие coordinator releases
используют эти тома; ручной compose up не читает state.data и запрещён.
Нельзя просто править state.json, удалять intent или запускать старые writers
над неизвестной схемой. Failed restore task не перезапускается; новая явная
попытка до promotion использует новые тома и тот же backup. Неоднозначность
контейнеров/task/backup приводит к отказу.
При сбое preflight/проверки topology intent может существовать ещё без plan; он
блокирует continue. При отказе stop часть writers может ещё работать: нет гарантии
автоматического quiesce в неоднозначной среде, требуются действия оператора.
Поздний отказ rollback также может оставить уже готовые сервисы запущенными,
но success не публикуется. Lock не препятствует внешнему Docker/SQL и не доказывает
отсутствие ручных изменений схемы вне coordinator. Backup/journals требуют retention.

Проверки: `node --test docker/release/recovery.test.mjs`; дополнительно
`RELEASE_RUNTIME_DOCKER_TEST=1 node --test docker/release/recovery-docker.test.mjs`.
Fake adapter покрывает state/backup/image/health/stop/start failures и SIGKILL.
Docker-стенд использует только локальный PHP image, уникальные labels/network и
инертные PID 1 fixtures: проверяет stop/start/health/inspection и очистку, без
реальной Laravel-схемы и jobs. Полное восстановление реального приложения требует
отдельного изолированного стенда с candidate/current images и репрезентативными данными.

## Useful commands

```bash
make logs
make bash
make cs
make cs-dr
make phpstan
make rector
make rector-dr
```

## Tests

```bash
php artisan test
```

## Laravel Telescope (этап 14.2)

Telescope помогает сопоставить HTTP-запрос каталога с его SQL, кешем и
исключениями. Пакет входит в dev-зависимости Composer и по умолчанию выключен.
Для локального запуска после [Setup](#setup) выполните `make composer-install` и
примените миграцию пакета к локальному PostgreSQL.

```bash
docker compose --env-file .env --env-file .env.local exec -T php \
  php artisan migrate --path=vendor/laravel/telescope/database/migrations
```

Установите `TELESCOPE_ENABLED=true` в `app/.env`. Dev Compose задаёт
`APP_ENV=local`. В тестах разрешено `APP_ENV=testing`. Если ранее кешировали
конфигурацию или маршруты, очистите соответствующий кеш.

```bash
docker compose --env-file .env --env-file .env.local exec -T php php artisan config:clear
docker compose --env-file .env --env-file .env.local exec -T php php artisan route:clear
```

Войдите в Vue SPA под существующим администратором и откройте
`http://localhost:<NGINX_PORT>/telescope` в том же браузере. Имя хоста у SPA и
панели должно совпадать. Панель и её API требуют сессию администратора, а API
проверяет CSRF для меняющих состояние HTTP-методов. Bearer JWT сам по себе
доступа не даёт. Production-образ собирается с `composer install --no-dev`,
поэтому Telescope в нём отсутствует даже при `APP_ENV=local`.

Запись ограничена `GET /api/products`. Telescope сохраняет путь, статус,
длительность и пиковую память запроса, шаблоны и время SQL, класс и место
исключения, операции с ключами кеша каталога. До записи фильтр удаляет
query-параметры, заголовки, cookies, тела запросов и ответов, сессию и данные
пользователя, SQL bindings, сообщение и контекст исключения, значения кеша.
Связанные события сохраняются только вместе с записью запроса.

Laravel scheduler проверяет наличие записей старше 24 часов каждую минуту при
включённом Telescope. В стандартном dev Compose scheduler отдельно не запускается.
Для автоматической очистки держите `schedule:work` запущенным, пока
Telescope включён. Команда также запускает остальные задачи локального
расписания. Для разовой очистки используйте вторую команду.

```bash
docker compose --env-file .env --env-file .env.local exec -T php php artisan schedule:work
docker compose --env-file .env --env-file .env.local exec -T php \
  php artisan telescope:prune --hours=24
```

Чтобы отключить сбор и закрыть панель, верните `TELESCOPE_ENABLED=false`.
Если использовали кеш Laravel, очистите его командами выше. Отключение
останавливает сбор и очистку, а уже записанные события остаются в БД. Чтобы
удалить все локальные записи Telescope, выполните `php artisan telescope:clear`
в PHP-контейнере перед отключением.

## Xdebug Profiler (этап 14.3)

Обычный dev-запуск через `make up` после Setup включает пошаговую отладку
PhpStorm через `host.docker.internal:9003`. Docker Desktop обычно предоставляет
имя `host.docker.internal` автоматически. Если на Linux с Docker Engine это имя
не разрешается из контейнера `php`, добавьте в локальный Compose override для
сервиса `php` запись `host.docker.internal:host-gateway` в `extra_hosts`.
[Документация Docker](https://docs.docker.com/reference/cli/docker/container/run/#add-host).

Профильный запуск переключает PHP-FPM и CLI в режим Xdebug Profiler. В обычном
и профильном dev-режимах Nginx публикует порт на `127.0.0.1`. Используйте
Docker Compose 2.24.4 или новее и добавляйте профильный файл только к базовой
dev-конфигурации.

```bash
docker compose --env-file .env --env-file .env.local \
  -f docker-compose.yml -f docker-compose.profile.yml up -d --build php nginx
```

Передавайте `XDEBUG_TRIGGER=profile` только нужному запросу или процессу.
Без этого значения профиль не создаётся. Профильный контейнер задаёт
`XDEBUG_TRIGGER=disabled` по умолчанию, чтобы отключить fallback на
`XDEBUG_PROFILE`. Для HTTP используйте значение `NGINX_PORT` из конфигурации вместо
`8080` в примере. Заголовок `X-Xdebug-Profile-Filename` показывает путь к файлу.

```bash
curl --fail --silent --show-error --dump-header - \
  --cookie 'XDEBUG_TRIGGER=profile' 'http://127.0.0.1:8080/api/products?page=1'

docker compose --env-file .env --env-file .env.local \
  -f docker-compose.yml -f docker-compose.profile.yml exec -T \
  -e XDEBUG_TRIGGER=profile php php artisan route:list --path=api/products
```

Профили `cachegrind.out.<pid>.<случайный_суффикс>` находятся в именованном томе
`php_profiles` по пути `/var/www/app/storage/profiles`. Они сохраняются при
перезапуске и пересоздании контейнера. Для экспорта укажите точное имя с учётом
возможного суффикса `.gz`.

```bash
docker compose --env-file .env --env-file .env.local \
  -f docker-compose.yml -f docker-compose.profile.yml \
  exec -T php ls -1 /var/www/app/storage/profiles

docker compose --env-file .env --env-file .env.local \
  -f docker-compose.yml -f docker-compose.profile.yml \
  cp php:/var/www/app/storage/profiles/ИМЯ_ФАЙЛА /tmp/
```

Распакуйте `.gz`, если это требуется просмотрщику. В PhpStorm откройте файл
через **Tools → Analyze Xdebug Profiler Snapshot**. Также подходят KCachegrind
и QCachegrind. Смотрите число вызовов, self time (время самой функции) и
inclusive time (время функции вместе с её вызовами).
[Документация Xdebug](https://xdebug.org/docs/profiler) ·
[Документация PhpStorm](https://www.jetbrains.com/help/phpstorm/profiling-with-xdebug.html).

Если после создания тома изменились `HOST_UID` или `HOST_GID`, пересоберите
PHP-образ и обновите владельца только каталога профилей.

```bash
docker compose --env-file .env --env-file .env.local \
  -f docker-compose.yml -f docker-compose.profile.yml exec -T --user root php \
  chown www-data:www-data /var/www/app/storage/profiles
```

Чтобы вернуться к пошаговой отладке, примените базовый dev Compose. Именованный
том с профилями сохранится. Если задавали cookie-триггер в браузере вручную,
удалите его. Для обычных замеров времени выполняйте запросы без триггера и
с выключенным Telescope.

```bash
docker compose --env-file .env --env-file .env.local \
  -f docker-compose.yml up -d php nginx
```

## Практическое профилирование каталога (этап 14.4)

В изолированном локальном стеке с PHP 8.4.28, Xdebug 3.5.3, PostgreSQL 15 и Redis 7
измерялся `GET /api/products?page=1` на 500 товарах из `ProductFactory`, по 30 на
странице. Для воспроизведения на тестовом стенде перед каждым miss удаляйте
только текущий ключ первой страницы `products.attributes.v<версия>.page.1`
из кеша Laravel. Для hit сначала заполните кеш запросом к той же странице.
На каждую серию пришлось 5 прогревочных запросов и 50 измерений полного HTTP
времени без Telescope и без триггера Xdebug. Cachegrind и Telescope снимались
отдельно, при тех же состояниях кеша.

| Состояние кеша | SQL до и после | До, медиана / p95 | Пробная правка, медиана / p95 |
|---|---:|---:|---:|
| Miss | 2 | 32.05 / 44.95 мс | 32.31 / 46.67 мс |
| Hit | 0 | 25.45 / 45.33 мс | 19.89 / 34.35 мс |

На miss сервис повторно гидратировал модели, уже полученные из пагинатора.
Пробная правка сократила число
вызовов `Model::newFromBuilder` с 60 до 30 и снизила inclusive time
`ProductService::paginate` в Cachegrind с 76.96 до 58.53 мс. Медиана обычных
miss-запросов не улучшилась. Разброс замеров hit при неизменном пути выполнения
показывает шум среды. Правку отменили, поскольку измерения не подтвердили
ускорение HTTP-сценария.

## Frontend (этап 12.1)

Минимальный Vue 3 + Vite SPA находится в `frontend/`. Он получает товары из
`GET /api/products`, отображает загрузку, каталог, пустой результат или ошибку
с повторной загрузкой. Пагинация использует метаданные ответа API.

`make up` запускает также frontend: http://localhost:5173.
Для запуска только frontend при уже работающем backend:

```bash
docker compose --env-file .env --env-file .env.local --profile frontend up -d --build --wait frontend
```

В корневом `.env.local` можно задать `FRONTEND_PORT=5173` и
`VITE_API_BASE_URL=/api`. По умолчанию браузер обращается к тому же origin,
а Vite проксирует `/api` в backend nginx: CORS-настройки не требуются.
Профиль `frontend` предназначен для разработки; production-команда его не включает.

Для запуска без Docker (Node.js 24+):

```bash
cd frontend
cp .env.example .env.local
# В .env.local задать API_PROXY_TARGET=http://localhost:8080
npm ci
npm run dev
```

`VITE_API_BASE_URL` — публичная переменная с базовым путём API, обычно `/api`.
Для браузерной авторизации Laravel API должен обслуживаться на том же origin,
что и SPA. Например, production Nginx раздаёт `dist/` и проксирует `/api` в
Laravel. Абсолютный URL другого origin поддерживается только для запросов
публичного каталога при разрешённом CORS. Браузерный вход с таким URL недоступен.

`API_PROXY_TARGET` используется сервером разработки Vite. После его изменения
перезапустите Vite. Чтобы новое значение `VITE_API_BASE_URL` вошло в `dist/`,
пересоберите SPA через `npm run build`. В production Compose значение передаётся
в Docker build как `nginx.build.args.VITE_API_BASE_URL` (по умолчанию `/api`).
При прямой сборке передайте `--build-arg VITE_API_BASE_URL=/api`. Для нестандартного
пути настройте внешний прокси того же origin на переписывание префикса в `/api`
с сохранением метода, query и cookie. Значение публичное и фиксируется в образе.
Release overlay использует проверенный образ по digest.

Гостевые изменения хранятся в IndexedDB. Если браузер блокирует хранилище,
корзина работает в памяти текущей вкладки и сообщает об этом.

После загрузки SPA восстанавливает профиль через `GET /api/me`.
`GET /api/csrf-cookie` выдаёт CSRF-cookie для запросов, меняющих состояние.
Production Compose хранит сессии в PostgreSQL. Идентификатор сессии передаётся
в host-only cookie с `HttpOnly`, `Secure` и `SameSite=Lax`. Сессия истекает
после 120 минут бездействия. Sanctum использует публичный host и порт из `APP_URL`.
При нестандартном локальном порте Vite добавьте его origin в
`SANCTUM_STATEFUL_DOMAINS` Laravel. API-клиенты продолжат получать и отправлять Bearer JWT.

[Запуск конкурентного теста logout](app/docs/frontend/SHOP-VERIFICATION.md#конкурентный-logout-laravel-session) и
[проверка авторизации через публичный HTTPS](docker/release/RUNBOOK.md#проверка-браузерной-авторизации-через-публичный-https).

Проверки frontend:

```bash
cd frontend
npm test
npm run build
```

В Docker: `docker compose exec -T frontend npm test` и
`docker compose exec -T frontend npm run build`.

Для браузерной проверки соберите frontend и запустите
`PLAYWRIGHT_MODULE=/absolute/path/to/playwright/index.mjs node frontend/tests-browser/shop.mjs`
из корня репозитория. Playwright и Chromium можно установить в отдельный
временный каталог, исходники и зависимости приложения при этом не меняются.
Проверка использует собранный SPA с подставными HTTP-ответами, реальные вкладки
и IndexedDB браузера.

Изолированная production-проверка поднимает временный Docker-стек и удаляет
его по завершении. Из корня репозитория:
```sh
npm run test:production:isolated --prefix frontend
VITE_API_BASE_URL=/shop-api npm run test:production:isolated --prefix frontend
```


## Тестовая оплата через ЮKassa (этап 13)

При `YOOKASSA_MODE=disabled` магазин принимает обычные неоплаченные заказы.
Покупатель видит вариант «Без онлайн-оплаты». Ответ содержит заказ в
статусе `created`, `payment_method=manual`, `paid_at=null`. Запись в
`payments` отсутствует. Позиции переходят из корзины в заказ.

| Запрос к `POST /api/orders` | Выключено (`disabled`) | Изолированный стенд | Корректно настроенный деморежим |
| --- | --- | --- | --- |
| Новый обычный заказ без ключа, с `payment_method=manual` или без метода | 201 | 422 | 201 |
| Новый `payment_method=manual` с UUID | 201 | 422 | 201 |
| Повтор сохранённого обычного заказа с тем же UUID и данными | 200 | 422 | 200 |
| Новый `payment_method=online` или UUID без метода (прежний онлайн-клиент) | 503 с UUID, 422 для явного `online` без UUID | Требуются UUID и тестовый магазин | Требуются UUID и тестовый магазин |

SPA читает оба флага из `GET /api/orders/checkout-options`, даёт покупателю
выбрать доступный способ оплаты и сохраняет метод и ключ до получения результата.
При ошибке конфигурации онлайн-оплата недоступна. Сбой API провайдера после создания попытки возвращает
заказ с `payment.error`: повторите прежний запрос или откройте «Продолжить
оплату». Проверяются пользователь, ключ, адрес, метод и переданный снимок
корзины. Изменившееся содержимое запроса с тем же ключом получает 409.
До получения проверенного состояния попытки резерв блокирует новый checkout,
включая оформление после правки корзины. Изменённые позиции сохраняются.

### Тестовая оплата на демонстрационном `anyapizza.ru`

Production по умолчанию запрещает тестовую оплату. Для приёмки на главном
демосайте сохраните `APP_ENV=production` и `APP_DEBUG=false`. Передайте
`YOOKASSA_MODE=test` и `YOOKASSA_DEMO_TEST_CHECKOUT=true`.
`APP_URL` и `YOOKASSA_PUBLIC_BASE_URL` должны совпадать и указывать на HTTPS
origin демосайта. Укажите HTTPS `YOOKASSA_RETURN_URL` на том же origin и
реквизиты тестового магазина в закрытой конфигурации релиза.

Оба способа доступны всем зарегистрированным покупателям.
`YOOKASSA_DEMO_TEST_USER_IDS` игнорируется приложением. При несовпадении
HTTPS origin тестовая оплата блокируется, а обычное оформление остаётся
доступным с UUID или без него. Тестовые заказы
живут в общей БД, видны владельцам и исключены из рабочих списков, отчётов
и исполнения. Перед отключением деморежима сверьте открытые попытки.
Порядок включения, проверки и отключения приведён в
[RUNBOOK](docker/release/RUNBOOK.md#приёмка-платежей-после-deployment).

### Запуск стенда и webhook

Используйте отдельный хост и самостоятельный файл `docker-compose.yookassa.yml`.
Он запускает SPA с HTTPS, PHP, отдельный PostgreSQL и штатный Scheduler
с Worker очереди `payments`. На стенде `APP_ENV=local`, отладка выключена,
приложение сверяет UUID-маркер фактически подключённой базы. Тестовые заказы
исключены из рабочих списков и отчётов.
Шаблон параметров находится в `.env.yookassa.example`. Получите `shopId` и
ключ именно тестового магазина через личный кабинет. [Настройка тестового магазина](https://yookassa.ru/docs/support/merchant/payments/implement/test-store)

Команды подготовки БД, настройки сертификата и HTTP-уведомлений, порядок
раздельной проверки webhook и фоновой сверки и удаление данных стенда приведены
в [RUNBOOK](docker/release/RUNBOOK.md#публичный-стенд-приёмки-юkassa).
Для неопределённой попытки сохраните резерв и запросите подтверждение у
провайдера. После подтверждения оператор может закрыть попытку и освободить
состав корзины для нового заказа. Фоновая сверка закрывает просроченную
попытку, когда локальные данные доказывают, что отправка не начиналась.
Для отдельной проверки используйте `--close-unsubmitted`.
[Порядок ручной сверки](docker/release/RUNBOOK.md#как-запустить-сверку)

### Проверка оплаты

Используйте тестовые карты Mastercard из документации ЮKassa. Для них
подходит будущий срок действия и произвольный CVC. Для сценариев с
3-D Secure используйте код по правилам источника. Перед тестом сверьте
актуальные данные. [Тестовые банковские карты ЮKassa](https://yookassa.ru/developers/payment-acceptance/testing-and-going-live/testing#test-bank-card)

| Карта | Сценарий |
| --- | --- |
| `5555 5555 5555 4444` | Успешная оплата без 3-D Secure. |
| `5555 5555 5555 4477` | Успешная оплата с 3-D Secure. |
| `5555 5555 5555 4600` | Отмена с причиной `insufficient_funds`. |

1. Войдите тестовым покупателем, наполните корзину и оформите онлайн-оплату.
   Проверьте, что открылась страница ЮKassa и в кабинете выбран тестовый магазин.
2. Оплатите картой для успешного сценария и вернитесь на сайт. Страница заказа
   автоматически запрашивает актуальный статус у backend. Если позже нужно
   обновить его, откройте «Мои заказы», обновите список и откройте заказ заново.
   Сверьте номер заказа, сумму, статус Payment `succeeded` и статус Order `paid` через историю или
   `GET /api/orders/{orderId}` от имени покупателя.
3. В access log HTTPS-прокси проверьте фактический входящий POST от YooKassa
   и ответ `200`. Для отдельной синтетической проверки идемпотентности можно
   повторно вызвать обработчик с тем же `object.id` и событием
   `payment.succeeded`; такой запрос не является уведомлением YooKassa.
   Соединение заказа с платежом, `paid_at` и добавленные после checkout
   товары должны сохраниться. Для диагностики и чтения БД используйте
   [инструкцию ручной сверки](docker/release/RUNBOOK.md#сверка-зависших-тестовых-платежей-юkassa).

   Введите подтверждённый HTTPS URL стенда и внешний ID уже успешного платежа
   из тестового магазина. Следующая команда отправляет синтетический POST
   только обработчику стенда; она не создаёт платеж и не подтверждает реальную
   доставку YooKassa.

   ```bash
   read -r webhook_url
   read -r provider_payment_id
   curl --fail-with-body -sS -o /dev/null -w '%{http_code}\n' \
     -H 'Content-Type: application/json' \
     --data "{\"type\":\"notification\",\"event\":\"payment.succeeded\",\"object\":{\"id\":\"$provider_payment_id\"}}" \
     "$webhook_url"
   ```

4. Для нового заказа используйте карту отмены. Дождитесь подтверждённого
   `canceled`, затем нажмите «Оплатить заново». Заказ остаётся прежним,
   создаётся одна новая попытка. Корзина для нового заказа проверяется отдельно.
5. Timeout и HTTP 5xx воспроизводятся с HTTP-моками и тестовой PostgreSQL.
   Выполните `docker compose exec -T php php vendor/bin/phpunit tests/Feature/Order/OnlineCheckoutTest.php --filter uncertain_checkout`
   в обычном development-окружении с подготовленной PHPUnit-базой.
   Тест проверяет сохранение корзины и повтор того же checkout с теми же
   заказом, попыткой, UUID и телом запроса. На стенде при реальном сбое
   используйте «Продолжить оплату» в заказе. При сообщении об ожидании
   сверки используйте инструкцию оператора.
6. Проверьте фоновую сверку отдельным платежом. В выделенном тестовом
   магазине временно отключите уведомления о результате платежа. Создайте
   новый заказ, оплатите его успешной тестовой картой и дождитесь выполнения
   `payments:sync` и задачи `SyncYooKassaPayment` очередью `payments`.
   Проверьте, что `payments.last_synced_at` обновилось, платёж перешёл в
   `succeeded`, а заказ — в `paid`. Сверьте вывод worker и убедитесь по
   журналу HTTPS-прокси, что для этой попытки webhook не обрабатывался.
   После проверки восстановите подписки тестового магазина.

### Исторический результат локальной проверки до повторного ревью

Успешные тестовые оплаты заказов №2 и №4 подтверждены статусом `succeeded`
через API YooKassa и локальными статусами `paid` / `paid_at` в базе
`pizza_yookassa`. Для заказа №4 предыдущая отменённая попытка сохранена.
Фоновая синхронизация `payments:sync` также подтвердила и применила успешный
статус. Фактическая доставка webhook от YooKassa не подтверждена; успешная
синхронизация не является доказательством получения webhook.

## GitLab CI — этап 12.3, часть 1

Назначение jobs в текущей конфигурации:

| Job | Stage | Назначение |
|---|---|---|
| `build` | `build` | Сборка PHP `ci`/`prod`, публикация только CI-образа |
| `minio-images` | `build` | Получение закреплённых MinIO/mc из Registry и контрактный тест |
| `phpstan` | `code-quality` | Composer validation, статический анализ PHP и синтаксис release helpers/scheduler |
| `php-cs-fixer` | `code-quality` | Проверка форматирования без изменений |
| `rector` | `code-quality` | Проверка преобразований PHP без изменений |
| `tests` | `code-quality` | Подготовка сервисов, все PHPUnit suites и JUnit |
| `frontend` | `code-quality` | Установка по lock-файлу, Vitest и Vite build |
| `release-checks` | `code-quality` | Daemon-free state/manifest/backup/coordinator/recovery тесты и JS/shell syntax |
| `production-config` | `code-quality` | Compose, frontend Docker build и Nginx config |
| `production-integration` | `production-integration` | Изолированные HTTP-тесты и архив проверенных образов |
| `publish-production` | `publish` | Проверка архива/IDs и публикация PHP/Nginx |

`build` собирает PHP targets `ci` и `prod`. На этой стадии только CI-образ публикуется в
`$CI_REGISTRY_IMAGE/ci:$CI_PIPELINE_ID`; все четыре проверочных job получают
его из Registry с `pull_policy: always` после успешного этапа `build`.
Production-образ получает локальный тег `php-build-check:$CI_PIPELINE_ID`
в пространстве проекта и не публикуется. Повторный запуск `build` в том же
pipeline обновляет его CI-тег; разные pipeline используют разные теги.
Существующие команды PHP-проверок сохранены.

`release-checks` использует Node 24 Alpine и устанавливает только CI-инструменты
`util-linux` и `docker-cli-compose` через APK. Docker CLI нужен двум существующим
тестам реального Compose bundle: они выполняют только `compose config`, без daemon.
Job не объявляет Docker services, DinD или socket mounts; runner для него не должен
предоставлять Docker socket. `flock` нужен для проверок настоящей файловой блокировки.
Тестовые fake adapters запускаются из временного каталога, поэтому /tmp runner должен
разрешать exec. Зависимости приложения и PHP этому job не нужны. PHP 8.4 уже находится в существующем
CI-образе: job phpstan дополнительно выполняет `php -l` для release PHP helpers и scheduler,
не загружая Laravel и env-файлы.

Gate запускает четырнадцать test-файлов: runtime, release/deploy, diagnostics,
release-tags, bootstrap/deploy-ssh, backup/backup-state, coordinator/coordinator-backup,
release-run, recovery и minio-service. Покрываются
manifest validation, допустимость переходов, повреждённые/неполные данные и backup,
recovery intent (включая dangling symlinks), ошибки и SIGKILL, идемпотентность и
sanitized CLI output. Lifecycle/MinIO используют fake adapters; тесты не выполняют
реальный pull, restore или deploy. Все release `.mjs` проверяются через `node --check`,
а release/CI/entrypoint shell-скрипты — через `sh -n`. Проверка published-manifest
остаётся в frontend job вместе с `docker/minio/ci.test.mjs`, включая проверки
архива исходников production integration.

Полный Docker backup/recovery/worker набор остаётся локальным opt-in gate из runbook;
readiness helper protocol и worker fixtures с Laravel/PHP также не входят в Node-only
job. Их перенос потребует отдельного согласованного runner/tooling environment.
Установка APK зависит от доступности Alpine repositories; реальный GitLab pipeline
нужно отдельно подтвердить после фиксации всех новых release-файлов.

`build` явно использует публичный `docker:latest`, а не создаваемый CI-образ.
PHP static jobs используют `needs: [build]`, backend tests —
`needs: [build, minio-images]`. Frontend, release-checks и production-config
независимы и имеют `needs: []`. Production integration, publish, manifest и deploy
сохраняют stage barriers. Все обычные job наследуют общие job rules;
зависимость artifacts для production публикации описана в части 4.

До первой отправки полного набора изменений отдельно опубликуйте проверенные
MinIO/mc по процедуре [RUNBOOK](docker/release/RUNBOOK.md)
и настройте `MINIO_CI_IMAGE` / `MINIO_MC_CI_IMAGE`: полные буквальные ссылки
`<CI_REGISTRY_IMAGE>/minio-community@sha256:<реальный digest>` и
`<CI_REGISTRY_IMAGE>/mc-community@sha256:<реальный digest>`. Scope `*`, не
protected-only, без masking; значения доступны branch/MR jobs. Эти несекретные
переменные не заменяют Registry credentials. Пока публикация и настройка не
завершены, minio-images и зависимые jobs не готовы к успешному выполнению.

Загрузку `image` выполняет Runner до `before_script`. Для встроенного Registry
того же проекта он использует credentials, предоставленные GitLab, с
`CI_JOB_TOKEN`; login в `build.before_script` нужен только для публикации и
не передаёт авторизацию другим job. Проверьте право пользователя, запустившего
pipeline, читать Registry и отсутствие конфликтующих credentials для этого
Registry в `DOCKER_AUTH_CONFIG` или Docker config самого runner. Добавлять
login в `before_script` проверочных job для загрузки `image` бессмысленно.

Pipeline запускается для merge request (включая draft), push в основную
ветку (`CI_DEFAULT_BRANCH`) и push в остальные ветки без открытого MR.
Push в feature-ветку с открытым MR не создаёт второй branch pipeline.
Push Git-тегов также создаёт pipeline; deploy дополнительно ограничен защищёнными
version-тегами. Schedules, API/trigger и ручной запуск через Run pipeline не
включены. Название основной ветки не захардкожено.

Перед запуском проверьте в GitLab:

- **Settings → General → Visibility, project features, permissions**:
  Container Registry включён; ограничения Registry разрешают запись CI-образа
  из branch и MR pipeline.
- **Settings → CI/CD → Runners** и конфигурацию администратора runner:
  Docker executor, доступ build job к `/var/run/docker.sock`, разрешённый
  `pull_policy: always`, доступ job и runner к Registry и Docker Hub.
  Неназначенные job должны попадать на подходящий runner: проверьте tags,
  Run untagged jobs и Protected. Для feature/MR одного protected runner
  может быть недостаточно. DinD эта конфигурация не использует.
- Runner с host Docker socket должен находиться на выделенном доверенном
  CI-хосте, отдельно от development/production и их данных. Socket даёт
  широкие права на хост; запуск недоверенного кода, включая fork MR,
  на таком runner недопустим. Ограничьте доступ к проекту/runner.
- Встроенные `CI_REGISTRY`, `CI_REGISTRY_IMAGE`, `CI_REGISTRY_USER`,
  `CI_REGISTRY_PASSWORD`, `CI_JOB_TOKEN`, `CI_PIPELINE_ID` доступны и не переопределены
  пользовательскими переменными. Постоянный Registry token не требуется.
  Вход выполняется через `--password-stdin`; временный Docker config
  удаляется при обычном завершении job. Не включайте debug trace для
  проверки credentials.
- **Build → Pipeline editor → Validate**: проверьте YAML и сценарии branch,
  MR и основной ветки. Затем подтвердите реальным pipeline, что проверочные
  job скачивают именно его CI-образ, в том числе на другом runner.

Настройки runner и Registry не хранятся в этом репозитории и должны быть
подтверждены администратором. Если безопасный socket runner недоступен,
сначала выберите подходящий способ сборки (например, rootless BuildKit
с совместимым runner); DinD или передачу образов через artifacts нельзя
подставлять без проверки условий. VPS, HTTPS и deployment здесь не настраиваются.


## GitLab CI — этап 12.3, часть 2

PHPStan job сначала выполняет `composer validate --strict` из `/var/www/app`
для активного `app/composer.json` и его lock-файла. Обновление зависимостей
не выполняется.

Test job генерирует временные APP_KEY и JWT_SECRET без вывода значений и
экспортирует их для Artisan, PHPUnit и дочерних процессов. При отсутствии
`.env` создаётся пустой файл только внутри CI-контейнера: это устраняет
предупреждения Dotenv в PHPUnit. Секреты в файл не записываются.
Не включайте debug trace: отчёты и диагностические сообщения сторонних
инструментов тоже могут содержать чувствительные данные.

`docker/ci/wait-services.php` запускается из checkout после загрузки CI-образа.
Он проверяет подключение к PostgreSQL с тестовыми credentials, AMQP-авторизацию
RabbitMQ и доступ к S3-бакету MinIO. Отсутствующий бакет создаётся и повторно
проверяется до запуска тестов; отдельного фонового `minio-mc` больше нет.
Ошибка подготовки завершает job ненулевым кодом. Ожидание каждого сервиса
ограничено `CI_SERVICE_WAIT_TIMEOUT` (по умолчанию 120 секунд, допустимо 1–600),
плюс время завершения текущей операции с сетевыми таймаутами 5 секунд.
Сообщения исключений не печатаются, чтобы не раскрыть credentials.

`app/phpunit.xml` включает Feature, Integration и Unit. PHPUnit JUnit XML
пишется в `$CI_PROJECT_DIR/reports/phpunit.xml`; GitLab сохраняет его как
JUnit report и обычный artifact с `when: always`, включая падение тестов.
Если подготовка окружения не дошла до PHPUnit, XML не создаётся.
Локальная генерация XML не подтверждает его загрузку сервером GitLab.


## GitLab CI — этап 12.3, часть 3

Job `frontend` использует Node 24, выполняет `npm ci --no-audit --no-fund`
по `frontend/package-lock.json`, существующие Vitest-тесты (`npm test`) и
production-сборку Vite (`npm run build`). `VITE_API_BASE_URL=/api` соответствует
production Dockerfile. Новых зависимостей и тестовых фреймворков нет.

Job `production-config` проверяет базовый, frontend и production Compose
через `config --quiet`, используя только корневой `.env` и явно заданные
публичные тестовые значения. `.env.local` и production-секреты не нужны.
Затем собирается frontend Docker target `prod` с локальным тегом
`$CI_REGISTRY_IMAGE/frontend-config-check:$CI_PIPELINE_ID` и выполняется
`nginx -t` внутри полученного образа. Образ не публикуется; контейнер проверки
не имеет сети, опубликованных портов или подключённых томов и удаляется
после завершения. Проверка не запускает сервисы Compose и не меняет их данные.
Docker-сборка дополнительно подтверждает упаковку Vite-результата и Nginx
конфигурации, поэтому не заменяется одной сборкой Vite на Node.

Оба job наследуют общие job rules и выполняются на стадии `code-quality`
после успешного `build`. Они явно используют собственные публичные образы,
а четыре PHP-job продолжают получать опубликованный CI-образ. Для
`production-config` нужен тот же безопасный доступ к Docker socket, что и
для `build`, и Compose с поддержкой `!reset`. HTTP-интеграция и публикация production-образов выполняются отдельными
стадиями части 4, описанными ниже.


## GitLab CI — этап 12.3, часть 4

Порядок стадий: `build` → `code-quality` → `production-integration` → `publish` → `release` → `deploy`.
Проверки и публикация сохраняют общие job rules; deploy имеет отдельное правило защищённого version-тега. Публикация разрешена только после
успеха всех предыдущих стадий; у этих jobs нет обходящих stage barrier `needs`. Job `publish-production`
скачивает artifacts только из `production-integration` через `dependencies`,
что не отменяет порядок stages.

Integration job использует существующий Node HTTP-сценарий в небольшом
служебном образе Node 24 + Docker CLI/Compose. Checkout передаётся через
`git archive HEAD` и stdin, без bind mount каталогов runner. После Registry login
в `before_script`, но до pull MinIO/mc и Docker build внутри integration-скрипта,
`archive-production-source.sh` требует совпадения `HEAD` с `CI_COMMIT_SHA`, наличия
всех MinIO/CI-файлов в Git, отсутствия tracked изменений и untracked файлов
(ignored artifacts не мешают). Текущий незакоммиченный checkout намеренно не
проходит этот gate: untracked файлы и изменения рабочего дерева не входят в
`git archive HEAD`. После единого финального commit/push Runner получает полный
набор из этой ревизии. Промежуточные commit/push и Git tags для подготовки не нужны.
MinIO/mc предварительно загружаются по CI digest references; helper получает
`MINIO_IMAGE` / `MINIO_MC_IMAGE`, сверяет их с итоговым Compose до сборки PHP/Nginx.
Файлы canary
передаются в тестовый Nginx через `docker cp`. Проверяющий контейнер дополнительно подключается
к случайно названной сети проверочного Compose-проекта; запросы идут
на `http://nginx` внутри этой сети. Порты тестового приложения не публикуются.
Новые БД, credentials и volumes не связаны с development/production.
Запускаются только тестовые PHP/Nginx и их инфраструктурные зависимости,
без production workers/scheduler.

Проверяются SPA/assets/cache, API query/body/headers/Authorization и JSON-ошибки,
затем недоступность PHP и восстановление после его пересоздания без перезапуска
Nginx. После успешных проверок `docker save` сохраняет именно проверенные
PHP/Nginx-образы в `reports/production-images.tar.gz`, вместе с их IDs и checksum.
Архив сжат gzip. Лимит размера artifacts в GitLab должен вмещать этот архив;
проверьте доступную квоту перед запуском. Локально получен архив около 272 MiB;
лимит должен превышать фактический размер с запасом. Для artifacts задан
`expire_in: 1 day`; фактическое удаление зависит также от настроек GitLab.
Если архив уже удалён, повторная публикация требует повторного выполнения
интеграционного job. Изображения контейнеров с runtime-конфигурацией
не экспортируются. Секреты и тестовые данные не включаются в архив образов.

Publish job проверяет checksum, загружает архив без пересборки, сравнивает IDs
и публикует `$CI_REGISTRY_IMAGE/php:$CI_PIPELINE_ID` и
`$CI_REGISTRY_IMAGE/nginx:$CI_PIPELINE_ID`. Теги связывают образы с pipeline;
`latest` не публикуется. Публикация выполняется для всех разрешённых workflow
pipeline, включая MR, при достаточных правах Registry. Два push не атомарны:
при ошибке второго job падает и может быть повторён с теми же artifacts.

Node `finally` удаляет свой стенд. Shell trap и `after_script` дополнительно
очищают только контейнеры/сети/volumes случайного проекта из state-файла,
имеющие дополнительные labels этого проекта и текущего CI-job;
служебный контейнер проверяется по ID и label текущего CI-job. State-файлы
не содержат credentials. При обычных ошибках и поддерживаемой отмене job
очистка выполняется; после SIGKILL всего runner или потери Docker daemon
может потребоваться ручная очистка по сохранённому имени проекта.
Собранные образы остаются в Docker. Подготовка не запускает реальный production.

Требуются выделенный доверенный socket runner, Git, Node/Docker базовые образы
и Compose с поддержкой `!reset` и `!override`. VPS и deployment не настраиваются.

На момент завершения локальной реализации реальный GitLab pipeline,
Registry login/push и загрузка/скачивание artifacts через GitLab не проверены.
Локальные проверки YAML, shell, Docker, PHPUnit, frontend и HTTP подтверждают
только локальный результат, а не работоспособность серверного CI/CD.
Для подтверждения этапа в GitLab необходимо проверить настройки выше,
успешное получение CI-образа, передачу архива между job и наличие обоих
production-тегов своего pipeline в Registry, затем artifact `release.json`
с digest обоих опубликованных образов. Локальные тесты нового шага:

```sh
node --test docker/release/published-manifest.test.mjs
```

Они запускают реальные команды publish script с fake Docker, проверяют остановку
при сбоях загрузки, проверки IDs, обоих push и записи evidence. Настоящие Registry
login/push и серверная передача artifacts остаются непроверенными локально.

### Корректное завершение queue worker

Production-стадия PHP Dockerfile устанавливает `pcntl` и проверяет расширение
при сборке. Worker entrypoint проверяет его до настройки RabbitMQ, затем через
`exec` запускает Laravel worker без shell между ним и Docker. PHP-FPM entrypoint
и StopSignal не меняются: у проверенного локального исходного образа это SIGQUIT.
Laravel Worker обрабатывает SIGQUIT и SIGTERM, завершает текущую задачу и выходит.
Наличие `pcntl` также включает штатный timeout Laravel worker (по умолчанию 60 с).

Без Docker и подключения к очередям можно проверить настоящий Laravel Worker
с очередью в памяти и контролируемой задачей (нужны PHP с pcntl и app/vendor):

```sh
node --test docker/release/queue-worker.test.mjs
```

Тест посылает сигнал во время задачи, разрешает ей завершиться только после
регистрации сигнала и проверяет подтверждение задачи, exit code 0 и отсутствие
запуска второй задачи. Бюджет завершения — 10 секунд, текущий Compose default;
это тестовый предел, а не подтверждение достаточности для реальных отчётов.
Увеличение production grace period требует отдельной оценки длительности задач.

Отдельный opt-in тест требует локального Docker daemon на
`unix:///var/run/docker.sock` и **уже пересобранного production-образа**.
Передайте его локальный неизменяемый image ID через переменную
`QUEUE_WORKER_TEST_IMAGE`; теги не принимаются. Например, после отдельной сборки:

```sh
docker build --pull=false --target prod -f docker/php/Dockerfile -t pizza-queue-signal-check:local .
QUEUE_WORKER_TEST_IMAGE="$(docker image inspect pizza-queue-signal-check:local --format '{{.Id}}')" \
  node --test docker/release/queue-worker-image.test.mjs
```

Сборка может требовать доступных зависимостей; эти команды не являются deploy.
Без переменной три image-теста пропускаются. Они проверяют SIGQUIT, SIGTERM и
обычный Docker stop с унаследованным SIGQUIT, PHP как PID 1, отсутствие SIGKILL/OOM
и завершение за 10 секунд. Создаётся только изолированный контейнер без сети,
production volumes и env-файлов; образ не скачивается (`--pull=never`). Тест
удаляет только собственный контейнер с проверенной уникальной меткой.
Запускается fixture напрямую, без production entrypoint, Laravel bootstrap,
RabbitMQ и реальных данных. Проверка pcntl также добавлена в существующий
production integration runner; сам runner запускает отдельную БД и миграции,
поэтому для проверки только сигналов используйте команды выше.

Эти тесты не подтверждают доставку/ack RabbitMQ, сохранность файлов отчётов,
достаточность grace period для настоящих задач или поведение при SIGKILL.
Остановка outbox и scheduler описана отдельно ниже; SSH deploy использует общий coordinator.

### Остановка outbox и scheduler

Production outbox запускается как `php artisan outbox:process --worker`.
После `exec` в production entrypoint PHP является PID 1. SIGQUIT (унаследованный
StopSignal), SIGTERM и SIGINT запрещают следующий claim, но не прерывают текущий
listener и последующий `markPublished`/`markFailed`. Worker забирает по одному
событию: до 100 за цикл, затем пауза 60 секунд, прерываемая сигналом. Разовая
`outbox:process` без флага сохраняет прежний batch size 100. Цена более точной
остановки — отдельная claim-транзакция на событие. Сигнал во время уже начатого
claim не отменяет эту операцию; полученное единственное событие завершается.

Scheduler запускается через `/usr/local/bin/scheduler.php` вместо `schedule:work`.
Supervisor как PID 1 запускает foreground `schedule:run` на следующей минутной
границе, без параллельных запусков и catch-up пропущенных минут. Во время остановки
новых `schedule:run` не будет; текущий invocation и его foreground потомки
получают возможность закончить. Сигнал им намеренно не пересылается: Laravel
может завершить Event при сигнале, освободив mutex до завершения задачи.
Supervisor использует отдельную POSIX session/process group и reaping потомков.
Нужны pcntl и posix; сборка проверяет их наличие. PHP-FPM StopSignal не изменён.

Это решение рассчитано на текущую единственную daily foreground-команду
`reports:generate-daily` в `app/routes/console.php`. Она создаёт отчёт и ставит
job в очередь, а не выполняет всю генерацию внутри scheduler. Новые background,
sub-minute, detached или несколько последовательных scheduled events потребуют
отдельной проверки: уже запущенный `schedule:run` здесь дренируется целиком.
Бизнес-идемпотентность повторного daily-запуска не добавлена. `withoutOverlapping`
защищает от пересечения, но не от повторного выполнения после завершения.

Для этих двух сервисов Docker `stop_grace_period` — 70 секунд, внутренний предел
после первого сигнала — 60 секунд. Повторный сигнал не продлевает ожидание.
Outbox по SIGALRM выходит с кодом 124; scheduler принудительно завершает process
group и выходит с кодом 124. Это аварийная остановка, не успешное завершение
операции. Зависшие не прерываемые системные вызовы могут потребовать Docker SIGKILL;
беспроблемное завершение любых реальных операций за этот срок не гарантировано.

**VPS deploy ещё не проверен.** Подготовленный SSH job использует coordinator, который проверяет фактические container exit codes
и OOMKilled после остановки и запрещает продолжение при 124, 137 или другом
ненулевом результате. Один exit code `docker compose stop` не доказывает успешное
завершение приложения. Supervisor сами не меняют release state; подготовка и
проверенный backup выполняются описанными выше командами coordinator.
Миграции и запуск новой версии выполняет отдельная команда coordinator
`continue`, описанная выше; supervisor их не запускают.

Outbox lease остаётся 5 минут; `processing_token` защищает отметки состояния
после повторного claim, но не отменяет уже выполненный внешний эффект.
После SIGKILL/тайм-аута событие может остаться processing до истечения lease и
будет доступно повторно, если не было published/failed. При прерывании между
listener и `markPublished` возможен повтор. Exactly-once не гарантируется;
существующий WelcomeEmailStub дедуплицирует запись по event/message type, но это
не универсальная гарантия для будущих listener. Длительная обработка дольше lease
также допускает конкурентный повтор. Протокол lease/token и retry не изменён.
Текущее outbox-событие — UserRegistered, а не RabbitMQ report completion.

Изолированные проверки без Laravel bootstrap, env-файлов и внешних сервисов:

```sh
node --test docker/release/background.test.mjs
```

Нужны host PHP с pcntl/posix и `app/vendor`. Fixture использует настоящий
OutboxProcessor/ProcessOutbox с repository в памяти и настоящий Laravel Scheduling
Event с временным mutex и управляемой дочерней задачей. Проверка reaping всей
process group при тайм-ауте запускается только в контейнере как PID 1; на хосте
этот тест пропускается. SIGALRM-тест outbox вызывает настоящий deadline handler
напрямую, не подтверждая фактическое ожидание 60 секунд.

Контейнерный вариант принимает **локальный immutable image ID** через
`BACKGROUND_TEST_IMAGE` и использует только daemon `unix:///var/run/docker.sock`:

```sh
BACKGROUND_TEST_IMAGE="$QUEUE_WORKER_TEST_IMAGE" node --test docker/release/background.test.mjs
```

Переменную задавайте явно ID свежесобранного локального production PHP-образа
с pcntl/posix. Outbox-классы и scheduler используются только из образа:
production-код не подменяется bind mounts. Тест монтирует лишь read-only fixture
и собственный временный каталог для синхронизации; image ID и список mount
destinations проверяются при создании контейнера. Scheduler загружается из
`/usr/local/bin/scheduler.php`, установленного Dockerfile.
Контейнеры без сети, без project volumes, без env-файлов, с read-only
rootfs и `--pull=never`; удаляются только собственные контейнеры с проверенной
меткой `pizza.background-test`. При недоступности daemon/аварийном завершении
самого test runner очистка не гарантирована: проверяйте оставшиеся метки вручную.

Проверки graceful-stop подтверждают завершение текущей операции, отсутствие
следующего claim, освобождение тестового scheduler mutex и отсутствие оставшихся
foreground потомков. Они не подтверждают восстановление реальных PostgreSQL
lease, дедупликацию писем, атомарность PostgreSQL/RabbitMQ, MinIO или поведение
production entrypoint при остановке во время начального `config:cache`.

### Резервные копии релиза

`docker/release/backup.sh` — отдельный инструмент, а не deploy. Команды
`preflight`, `create`, `verify`, `restore-test` используют тот же FD 9 / `flock`
каталога состояния, что и `release.sh`. `release.sh status/check` по-прежнему
не останавливают сервисы и не создают backup. Нужны Linux, Node.js 24+, util-linux
flock, локальный Docker socket `/var/run/docker.sock`, уже имеющиеся образы
PostgreSQL и production PHP с ZipArchive. Docker context/remote host из shell
игнорируются. Образы не скачиваются (`--pull=never`).

Backup root должен заранее существовать, принадлежать пользователю команды и
иметь права 0700. Рекомендуется отдельный диск вне Docker data volumes. Команда
не читает `.env` и не принимает passwords в аргументах или конфигурации.
Пример **шаблона** settings.json (значения в угловых скобках заменяются реальными
локальными ID; это не готовая production-конфигурация):

```json
{
  "schema_version": 1,
  "project": "<existing-compose-project>",
  "postgres_container": "<full-64-hex-container-id>",
  "minio_container": "<full-64-hex-container-id>",
  "utility_image": "sha256:<64-hex-local-production-php-image-id>",
  "reserve_bytes": 268435456
}
```

Project должен совпадать с `state.json`. Имена services должны соответствовать
текущему Compose: postgres, minio, nginx, php, report-worker, outbox-worker,
report-scheduler; minio-init, если существует, тоже считается writer. Неизвестные
services, отсутствующие обязательные services и их дубликаты блокируют копию.
MinIO `/data` должен быть local named volume без driver options; bind/NFS,
распределённый MinIO и несколько storage volumes не поддерживаются этим форматом.
PostgreSQL остаётся запущенным; инструменты берутся из его же образа/контейнера.

Пример команд с fail-fast, без автоматической остановки сервисов:

```sh
(
  set -eu
  umask 077
  sh docker/release/backup.sh preflight "$STATE_DIRECTORY" "$BACKUP_CONFIG" "$BACKUP_ROOT"
)
```

`preflight` разрешён в `images_ready`: проверяет topology, tools, доступ к dump
и globals, ZipArchive, оценку размеров и свободное место. Возвращает путь к
новому неизменяемому preflight receipt, действительному 15 минут и привязанному
к project, operation ID и revision. Путь нужно сохранить только после успешной
команды; старый receipt не заменяет неудачную проверку нового состояния.

Порядок release coordinator (`prepare-backup` выполняет подготовку до quiesced;
единая команда `backup` выполняет пункты 1–5 до backup_ready):

1. Под общей блокировкой выполнить preflight; при ошибке не начинать остановку.
2. Через `persist(dir, expected, next, { preflight: receiptPath })` перейти из
   images_ready в quiescing. Отсутствующий, просроченный или чужой receipt запрещён.
3. Закрыть HTTP ingress, остановить scheduler, outbox, queue workers, PHP и
   minio-init; проверить реальные exit codes/OOM. Затем штатно остановить MinIO.
   Одного graceful shutdown недостаточно: контейнеры должны быть остановлены.
4. Зафиксировать quiesced и создать backup. PostgreSQL не останавливать.
5. Проверить backup; `persist(..., { backup: backupPath })` допускает backup_ready
   только при совпадении source release, target operation, project и revision.
   Переход backup_ready → migrating повторно проверяет файлы и SHA-256.
   `advance()` остаётся чистой моделью; только `persist()` сохраняет переход.
6. После backup_ready команда `continue` выполняет миграции, запуск и проверку
   новой версии с фиксацией релиза. Явные rollback до миграций и snapshot recover после их возможного запуска описаны выше.
   Самостоятельный `backup.sh` по-прежнему не останавливает и не запускает сервисы.

Готовые команды для фиксации этих двух переходов (backup уже должен существовать):

```sh
(
  set -eu
  sh docker/release/release.sh accept-backup "$STATE_DIRECTORY" "$RELEASE_MANIFEST" "$BACKUP_CONFIG" "$BACKUP_PATH"
  sh docker/release/release.sh mark-migrating "$STATE_DIRECTORY" "$RELEASE_MANIFEST" "$BACKUP_CONFIG" "$BACKUP_PATH"
)
```

`accept-backup` требует quiesced и записывает backup_ready; `mark-migrating`
требует backup_ready и записывает migrating, **не выполняя миграции**. Обе команды
используют существующую блокировку FD 9, заново проверяют backup и PostgreSQL TOC,
source/target release, project и исходную revision. Повтор команды в её целевой
фазе повторяет проверки, сохраняя байты state.json и revision. Повреждённая,
отсутствующая или чужая копия запрещена и при повторе. Пропуск фаз и обратный
переход не допускаются; current/previous не меняются. Остановка сервисов и
создание backup остаются отдельными действиями до этих команд.

Согласованная offline-копия MinIO **невозможна до остановки writers**. Поэтому
preflight блокирует начало остановки, а сбой создания backup после quiesce
блокирует дальнейшие фазы, но не отменяет уже произошедшую остановку.
`backup.sh` держит lock на время одной команды; `prepare-backup` удерживает
ту же блокировку на протяжении подготовки и остановки, а `release.sh backup` —
также во время создания, проверки и restore-test копии до backup_ready. API backup
вызывается напрямую. Будущий полный coordinator должен сохранить этот протокол
до конца операции. API модуля можно вызывать при уже удерживаемом FD 9.

После quiesce (каталоги/переменные задаёт оператор):

```sh
(
  set -eu
  umask 077
  sh docker/release/backup.sh create "$STATE_DIRECTORY" "$BACKUP_CONFIG" "$BACKUP_ROOT" "$BACKUP_ID"
)
```

Команда возвращает путь `$BACKUP_ROOT/$BACKUP_ID`. Backup ID состоит из 1–64
строчных ASCII букв, цифр, `_` и `-`, начиная с буквы/цифры. Существующие ID
никогда не переиспользуются, в том числе после ошибки/SIGKILL: `.claim-ID`
сохраняется для разбора оператором. Каждая попытка пишет в закрытый `.partial-*`.
Файлы flush/fsync, каталог публикуется rename после записи `COMPLETE`; скрытый
partial не принимается verifier даже если содержит COMPLETE. При обычном отказе
partial удаляется; после SIGKILL он может остаться для ручного разбора.
Автоматической очистки старых резервных копий нет.

Состав копии, формат schema_version 1:

- `postgres.dump`: `pg_dump -Fc` configured database, проверенный `pg_restore --list`.
- `globals.sql`: `pg_dumpall --globals-only --no-role-passwords`; роли и другие
  cluster globals нужны для полноценного восстановления владельцев/прав.
- `minio.zip`: offline snapshot **всего** `/data`, включая `.minio.sys`, реальные
  object contents и версии, а не только bucket listing. ZipArchive входит в
  PHP-образ; helper проверяет SHA-256 содержимого каждого файла после записи.
- `metadata.json`: UTC creation time, backup ID, source release ID / Git SHA,
  target operation ID, state revision, PostgreSQL server version / immutable
  image ID / custom format, MinIO image ID / offline-zip-v1, размеры и SHA-256
  трёх data files. Для первого релиза без current используется candidate manifest
  как идентификатор baseline; происхождение уже существующих данных это не доказывает.
- `COMPLETE`: SHA-256 metadata.json. Файлы 0600, каталог 0700.

Минимальный свободный резерв — 64 MiB, задаваемый reserve_bytes. Предварительная
оценка — удвоенные размеры PostgreSQL database и MinIO volume плюс резерв;
после копирования резерв проверяется снова. Это не физическое резервирование
места: конкурирующее заполнение диска или ENOSPC приводит к отказу, а не к
успешной копии. Изолированное restore также требует места Docker и памяти для
временного PostgreSQL tmpfs. Метаданные и CLI не содержат паролей; сами data files
могут содержать персональные данные и MinIO IAM secrets. Храните их на защищённом
диске. Шифрование, offsite copy, retention и защита от потери всего VPS не добавлены.
Контрольные суммы не являются цифровой подписью: backup root доверен оператору,
его нельзя отдавать на запись другим пользователям/сценариям или изменять во время
backup/verify. Не удаляйте и не заменяйте state directory во время операций.

Перед/после копирования проверяются фактические состояния writers, timestamps
их старта/остановки, отсутствие иных running writable mounts MinIO volume и
активных SQL client sessions. Эти проверки не запрещают административный запуск
контейнеров или новое внешнее SQL-подключение между проверками. На время quiesce
оператор обязан исключить внешних writers, cron и изменение topology/volumes.
Произвольный stop/start вне release lock не поддерживается.

Проверка готовой копии и отдельный безопасный restore test:

```sh
(
  set -eu
  sh docker/release/backup.sh verify "$STATE_DIRECTORY" "$BACKUP_CONFIG" "$BACKUP_PATH"
  sh docker/release/backup.sh restore-test "$STATE_DIRECTORY" "$BACKUP_CONFIG" "$BACKUP_PATH"
)
```

Verify проверяет allowlist/типы метаданных, полный состав файлов, отсутствие
symlinks, COMPLETE, размеры, SHA-256 и PostgreSQL TOC. Restore-test создаёт новый
PostgreSQL-контейнер без сети/портов с новым tmpfs и базой `backup_verify`, вызывает
`pg_restore --exit-on-error --no-owner --no-acl`. Globals не применяются к основной
или тестовой cluster: тест подтверждает восстановимость схемы/данных, а не точное
восстановление production ownership, ACL, role passwords или tablespaces. Роли
и credentials для полного аварийного восстановления нужно восстанавливать
в чистой среде по globals/runtime configuration. Команда recover выполняет это
для поддерживаемой single-login-role конфигурации; дополнительные login roles и
нестандартные tablespaces требуют отдельной процедуры. Файл globals намеренно
не содержит паролей ролей.

MinIO ZIP извлекается в **новый отдельный Docker volume** с проверкой содержимого.
Path traversal, links, special file types и перезапись извлечённых файлов запрещены.
Затем отдельный MinIO того же image ID запускается на восстановленном томе
без внешней сети и портов. PHP helper через общий loopback namespace читает
все версии объектов по S3 API с одноразовыми credentials, проверяет длину
потока и возвращает только счётчики и SHA-256 содержимого. Ошибка запуска,
готовности или чтения запрещает успешный restore-test. Совместимость другого
storage format и production restore эта проверка не подтверждает.
Рабочие PG/MinIO volume не используются как restore destination. Изолированные
ресурсы имеют уникальные имена/метки и удаляются после успеха и ошибки; helper
контейнеры также помечены `pizza.backup-helper`. SIGKILL самого инструмента или
потеря Docker daemon может потребовать ручного разбора оставшихся помеченных
ресурсов. Никогда не удаляйте volumes без проверки владельца и метки.

Адресные тесты (полный уже пройденный release-набор повторять не требуется):

```sh
node --test docker/release/backup.test.mjs docker/release/deploy.test.mjs
# Opt-in: локальные postgres:15-alpine, собственный community MinIO и production PHP с ZipArchive.
# Сборка/имена MinIO: docker/release/RUNBOOK.md; Docker-проверки требуют отдельного разрешения.
BACKUP_DOCKER_TEST=1 BACKUP_TEST_PHP_IMAGE="${LOCAL_PHP_IMAGE_ID:?Set the local PHP utility image ID}" \
  node --test docker/release/backup-docker.test.mjs
```

Docker-тест не использует текущий Compose project: создаёт свой уникальный project,
PostgreSQL/MinIO без внешней сети и собственные volumes, тестовую таблицу,
пустой bucket, пустой объект, несколько версий и объект размером 3 MiB.
Проверяет реальный dump/restore, отказ при работающем MinIO, cleanup после ошибки
restore и сохранность исходных тестовых данных. Обычные unit-тесты используют
временные файлы/fake adapter; их успех не доказывает доступность реального VPS.

`reports/` содержит генерируемые XML, архивы, checksum/IDs и state-файлы;
каталог исключён из Git и backend Docker-контекста. Frontend Docker-контекст
ограничен `frontend/`, где зависимости, dist и coverage исключены отдельно.
Временные test.env/override создаются через `mkdtemp` в системном временном
каталоге и удаляются сценарием; в репозиторий их копировать не следует.
