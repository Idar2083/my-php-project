# Поставка стенда Task 13 на существующий VPS

## Локальная сборка

Из корня проверенной рабочей копии с Python 3.11+ и локальным Docker Buildx:

```bash
work_dir=$(mktemp -d /tmp/pizza-task13-delivery.XXXXXX)
delivery="$work_dir/acceptance"
python3 docker/yookassa/prepare-delivery.py "$delivery"
(cd "$delivery" && sha256sum -c SHA256SUMS)
```

Скрипт берёт текущие версии отслеживаемых runtime-файлов и два обязательных файла Task 13, включая их до коммита. PHP собирается из `docker/php/Dockerfile` с целью `prod`. Nginx собирается из `frontend/Dockerfile` с целью `prod` и API по пути `/api`. Оба образа предназначены для `linux/amd64`. В архиве сохраняются только эти два образа с отдельными тегами. `image-ids.txt` фиксирует их фактические ID, `build-sources.sha256` — версии входных файлов, `task13-files.txt` — перечень изменений от базы этапа 12. `SHA256SUMS` покрывает все остальные файлы поставки.

## Передача и проверка на VPS после согласования

Выберите отдельный каталог на VPS, доступный оператору для записи. Подготовьте сертификат и виртуальный хост по разделу ниже. Команда `scp` переносит каталог поставки с пустым шаблоном env и архивом образов.

```bash
scp -r "$delivery" deploy@tsimib20.fvds.ru:/путь/к/отдельному/каталогу/
```

На VPS перейдите в переданный каталог `acceptance`. До загрузки убедитесь, что используются локальный Docker context VPS и архитектура `x86_64`. Проверьте, что проект и том `pizza-yookassa-acceptance_acceptance_db` ещё не существуют, а порт `127.0.0.1:8180` свободен. Заранее убедитесь, что VPS имеет запас CPU, RAM и диска.

```bash
set -e
sha256sum -c SHA256SUMS
docker image load --input images.tar.gz
while read -r image expected; do
  test "$(docker image inspect --format '{{.Id}}' "$image")" = "$expected"
done < image-ids.txt
```

Создайте отдельный приватный файл по `.env.yookassa.example` вне каталога поставки с правами 0600. Укажите в нём поддомен, CIDR тестировщика, UUID-маркер, уникальные ключи приложения и реквизиты выделенного тестового магазина. Укажите его абсолютный путь в `STAND_ENV_FILE`. Обёртка передаёт `STAND_TLS_DIR=/dev/null` только для интерполяции базового Compose. Override удаляет контейнерные TLS-монты. Имена образов читаются из `images.env`.

```bash
stand() {
  env -u STAND_PHP_IMAGE -u STAND_NGINX_IMAGE STAND_TLS_DIR=/dev/null \
    docker compose -p pizza-yookassa-acceptance \
    --env-file "${STAND_ENV_FILE:?}" --env-file ./images.env \
    -f docker-compose.yookassa.yml -f docker/yookassa/compose.vps.yml "$@"
}
stand config --quiet
stand config --services
stand up -d --no-build --pull missing --wait postgres
```

Ожидаются ровно `postgres`, `php`, `nginx` и `report-scheduler`. `--pull missing` разрешает получить `postgres:15-alpine`, только если точного тега ещё нет локально. У прикладных сервисов задано `pull_policy: never`.

Определите адрес непосредственного прокси в отдельной сети. При стандартном Docker bridge начните с адреса шлюза этой сети.

```bash
export STAND_TRUSTED_PROXY_IP="$(docker network inspect pizza-yookassa-acceptance_default \
  --format '{{(index .IPAM.Config 0).Gateway}}')"
test -n "$STAND_TRUSTED_PROXY_IP"
stand config --quiet
stand run --rm --no-deps php php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment("local") || config("yookassa.mode") !== "test"
    || Illuminate\Support\Facades\DB::scalar("select current_database()") !== "pizza_yookassa"
    || !App\Modules\Order\Domain\TestPaymentEnvironment::allowsTestPayments()) {
    exit(1);
}
echo "Isolated test database verified", PHP_EOL;
'
stand run --rm --no-deps php php artisan migrate --force
stand run --rm --no-deps php php artisan migrate:status
stand run --rm --no-deps php php artisan db:seed --class=CatalogSeeder --force
stand up -d --no-build --pull never php nginx
```

В `migrate:status` проверьте `2026_12_05_000000_allow_confirmed_missing_payment_closure`. Исходная таблица `payments` и ограничение `payments_terminal_provider_id` создаются миграцией от 29 ноября. Миграция от 5 декабря расширяет ограничение и добавляет `payments.absence_confirmation` и `carts.checkout_modified`. После появления закрытых попыток без внешнего ID её `down()` может отклонить существующие строки. Используйте обычный порядок Laravel и сохраняйте данные стенда перед откатом.

## Внешний HTTPS и приёмка

Согласуйте A-запись для `yookassa-test.anyapizza.ru` и отдельный сертификат доверенного УЦ. Добавьте отдельный виртуальный хост в Nginx на VPS, сохранив маршрутизацию действующего сайта. Ниже пример для файла в `conf.d`. Замените CIDR и пути сертификата на фактические.

```nginx
log_format pizza_acceptance '$remote_addr [$time_iso8601] $request_method $uri $status';
server {
    listen 443 ssl;
    server_name yookassa-test.anyapizza.ru;
    ssl_certificate /path/to/stand/fullchain.pem;
    ssl_certificate_key /path/to/stand/privkey.pem;
    access_log /var/log/nginx/pizza-yookassa-acceptance.access.log pizza_acceptance;

    proxy_set_header Host $host;
    proxy_set_header X-Forwarded-Proto https;

    allow 192.0.2.42/32;
    deny all;

    location = /api/webhooks/yookassa {
        allow all;
        limit_except POST { deny all; }
        proxy_pass http://127.0.0.1:8180;
    }
    location / {
        proxy_pass http://127.0.0.1:8180;
    }
}
```

Перед согласованным применением проверьте конфигурацию через `nginx -t`. После применения проверьте действующий сайт, TLS стенда, вход покупателя, доступ магазина только из разрешённого CIDR и отказ на GET webhook. Пустой JSON POST с внешнего адреса должен получить HTTP 400 от Laravel. Сверьте фактический адрес непосредственного прокси и при необходимости исправьте только `STAND_TRUSTED_PROXY_IP` стенда до оплаты. `checkout-options` должен вернуть включённую онлайн-оплату и выключенное обычное оформление.

1. Зарегистрируйте `https://yookassa-test.anyapizza.ru/api/webhooks/yookassa` в кабинете тестового магазина. Оставьте Scheduler выключенным. После тестовой оплаты сопоставьте входящий POST и HTTP 200 в журнале хостового Nginx, `Verified YooKassa notification applied.` в журнале PHP и `succeeded` / `paid` с заполненным `paid_at` в базе.
2. Временно отключите уведомления тестового магазина. Для второго заказа подтвердите `pending` локально и `succeeded` у провайдера. Выполните `stand exec -T php php artisan payments:reconcile <локальный-payments.id>`. Ожидайте `succeeded`, код 0 и прежний `paid_at` при повторном вызове.
3. Повторите расхождение статусов на третьем заказе. Запустите `stand up -d --no-build --pull never report-scheduler`. Проверьте `stand top report-scheduler`, расписание через `stand exec -T report-scheduler php artisan schedule:list` и обработку `SyncYooKassaPayment` по журналу. Подтвердите изменение `last_synced_at` и переход в `succeeded` / `paid` без входящего POST. Восстановите подписки.
