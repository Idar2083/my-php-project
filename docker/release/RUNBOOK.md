# Release runbook

Это инструкция для будущей согласованной операции. Команды изменения состояния
ниже не являются dry-run. Локальный аудит не разрешает production deploy.
Подробности форматов и ограничений: [README](../../README.md).

## GitLab tag pipeline и SSH deploy

### Перед следующим тегом после прерванного деплоя

1. Сверьте защищённые теги GitLab и SHA обеих веток. Новая версия должна
   отсутствовать в GitLab. Уже опубликованный тег сохраняет прежнюю identity
   даже после amend ветки.
2. На VPS из доверенного комплекта исходного релиза выполните только чтение
   `sh docker/release/release.sh status "$DEPLOY_ROOT/shared/state"`.
   Для новой версии нужны `idle`, подтверждённый current, квитанция
   `release-succeeded.json` соответствующего запуска и отсутствие незавершённого
   восстановления. В частности, при `starting` для v1.2.2 остановитесь и
   сверьтесь с разделом «Продолжение v1.2.2». Новый тег не продолжает старую
   операцию. Не удаляйте state, lock, журналы и тома.
3. Проверьте совместимость установленного SSH-адаптера и доступ к Registry.
   Заранее согласуйте подготовку приватного PostgreSQL-контракта для нового
   manifest. Его identity станет известна после `release-manifest`. Проверенные
   роли и пароли можно использовать повторно. Не повторяйте provisioning.
   Автоматический deploy не ждёт оператора. При отсутствии файла он остановится
   до остановки writers. Следуйте разделу «Первый переход с v1.0.22 на
   PostgreSQL-роли каталога» и не создавайте дополнительный тег для повтора.

### Что проверяет временный стек

`production-integration` использует случайный проект и собственные тома.
Проверка RabbitMQ читает метаданные cookie от имени брокера, сравнивает
контрольные суммы до и после рестарта без вывода их значений. При ранней
проверке Docker не запускает Erlang CLI до появления файла. На существующем
томе владелец восстанавливается штатным entrypoint образа. Coordinator не
пересоздаёт уже работающий RabbitMQ. Новый healthcheck применяется при
создании контейнера. Не пересоздавайте действующий брокер ради проверки,
поскольку имя узла и каталог Mnesia зависят от hostname.

Временный стек проверяет изолированную миграцию с Redis, повторный старт
брокера, MinIO, защищённый Elasticsearch, индексацию, изменение одного
тестового товара и поиск через API, workers, scheduler, PHP-FPM и Nginx.
Наличие реального backup, состояние coordinator, доступы VPS и внешний
HTTPS проверяются отдельно. После релиза проверьте также
`/api/products?q=pizza`. Пустой запрос обращается только к SQL.

### Граница разрешения перед первым production tag

`deploy-tools/` — серверный установочный каталог, а не каталог checkout.
Его исходники находятся в `docker/release/`; точный комплект шести файлов указан
ниже в разделе подготовки VPS. Перед первым тегом сверить SHA-256 каждого
серверного файла с выбранным локальным коммитом. Не копировать весь каталог
`docker/release/` поверх существующих серверных файлов.

В текущем `.gitlab-ci.yml` deploy-job автоматический (`when: on_success`),
ручного gate между созданием защищённого version tag и SSH-доставкой нет.
Разрешение только на аудит не разрешает создание/push тега или запуск job.
Первый job доставляет bundle и останавливается с `FIRST_BOOTSTRAP_REQUIRED`;
bootstrap запускается оператором только после отдельного разрешения.
После bootstrap повторяют только deploy-job того же pipeline.

Если DNS/TLS и host Nginx уже подготовлены, закрытый запуск без домена ниже
не является обязательным повторным этапом. До bootstrap оператор подтверждает
`APP_URL=https://anyapizza.ru` и соответствие loopback bind Docker Nginx
существующему upstream host Nginx. Runtime проверять без вывода содержимого;
изменения runtime, Nginx или TLS согласовывать отдельно.

Release bundle не сохраняется отдельным CI artifact: `deploy-ssh.mjs` создаёт
JSON в памяти из allowlist `bundleFiles` в `deploy-bundle.mjs`,
manifest и identity текущего pipeline. На сервере дополнительно создаются
пустой `.env`, `release.json` и `delivery.json`. Отсутствие artifact с именем
release-bundle соответствует этому протоколу.

Production deploy для `v1.0.5` завершился успешно (pipeline `3090982842`).
История подготовки VPS, DNS и TLS описана в
[FIRST-PRODUCTION-AUDIT.md](FIRST-PRODUCTION-AUDIT.md). Формат релиза:
`vMAJOR.MINOR.PATCH`, например `v1.2.3`, без ведущих нулей и prerelease. Это
принятая для этого deploy политика; теги нельзя перемещать или переиспользовать.

Branch/MR pipeline сохраняется. Push Git-тега допускается workflow; только push
защищённого version-тега включает `deploy-production`. Git-тег и image tag — разные
идентификаторы: образы по-прежнему публикуются с CI_PIPELINE_ID, manifest фиксирует
digest, SHA и pipeline ID. Stage deploy идёт после всех проверок, интеграции,
публикации и manifest, без `needs`, обходящих этот барьер. Deploy сериализуется
`resource_group: production-deploy`; сервер дополнительно удерживает **тот же**
FD 9/flock каталога state на весь backup/continue. Job старше текущего pipeline
на сервере отклоняется. Это не сравнение semver и не механизм downgrade.

### Настройки GitLab до первого тега

1. Protected tags: защитить `v*`, разрешить создание только ответственным за
   production; точный semver дополнительно проверяют job и скрипт. Не использовать
   незакрытые правила, позволяющие другим ролям создавать те же теги.
2. Environments: защитить environment `production` и ограничить allowed deployers.
   YAML создаёт environment, но **не может установить его protected-права**.
   Если тариф GitLab не предоставляет protected environments, обязательной границей
   остаются protected tags/variables и права создания тегов; оцените эту политику
   доступа до включения автоматического deploy.
3. Проверить следующие project CI/CD variables. Все шесть — Protected.
   Подтверждённый scope текущей установки — `All (default)`, а не `production`.
   `SSH_PRIVATE_KEY` и `SSH_KNOWN_HOSTS` имеют тип File.
   Protected Tag `v*` подтверждён, Allowed to create — Maintainers.
   Protected Environment не подтверждён: раздел в интерфейсе не обнаружен;
   не считать environment защищённым без отдельного подтверждения.
   File variables загружаются файлами, не строковыми путями к файлам на runner.

| Variable | Тип | Назначение |
| --- | --- | --- |
| `DEPLOY_HOST` | Variable | DNS-имя или IPv4 VPS; IPv6 этот адаптер не поддерживает |
| `DEPLOY_PORT` | Variable | SSH port, обязателен, включая стандартный 22 |
| `DEPLOY_USER` | Variable | Отдельный непривилегированный login, не root |
| `DEPLOY_ROOT` | Variable | Выделенный абсолютный каталог приложения, например `/srv/pizza`; без пробелов, точек и symlinks |
| `SSH_PRIVATE_KEY` | File | Отдельный deploy private key без passphrase; ограничить доступ, не включать debug trace |
| `SSH_KNOWN_HOSTS` | File | Проверенные host keys именно этого VPS и порта |

Не делать `ssh-keyscan` доверенным источником в deploy-job. Сверить fingerprint
через консоль провайдера/другой доверенный канал; для нестандартного порта запись
known_hosts должна соответствовать `[host]:port`. Host key checking обязателен;
ключ не передаётся в argv. Masked/hidden применять там, где GitLab поддерживает
формат значения; multiline file variable может не поддерживать masking.

### Ручная диагностика SSH из Runner

`diagnose-ssh-key` доступна только вручную в push pipeline защищённой ветки
`main`. Она остаётся необязательной (`allow_failure: true`), не публикует artifacts
и не вызывает production deployment. Общий лимит job — 3 минуты.

Job запускает `node docker/release/ssh-key-diagnostics.mjs --connect` и использует
существующие Protected `SSH_PRIVATE_KEY`, `SSH_KNOWN_HOSTS`, `DEPLOY_HOST`,
`DEPLOY_PORT`, `DEPLOY_USER`. Обе SSH-переменные должны иметь тип File и scope,
доступный job без environment (текущий scope — All). Значения не выводятся.
`DEPLOY_ROOT` для диагностики не требуется.

Сначала скрипт измеряет source и проверяет побайтную копию ключа `0600` в
временном каталоге `0700`. Ошибка `source.ssh_keygen` сама по себе не блокирует
проверку: права File Variable могут не подходить OpenSSH. Затем создаётся отдельная
копия known_hosts, проверяются её формат, ключи и соответствие host/port.

SSH использует `-F /dev/null`, `-T`, `BatchMode=yes`, `IdentitiesOnly=yes`,
`StrictHostKeyChecking=yes`, `GlobalKnownHostsFile=/dev/null`, отдельный
`UserKnownHostsFile`, `ConnectTimeout=15`, `PasswordAuthentication=no` и
`PreferredAuthentications=publickey`. Выполняется только `id -un`; успех требует
exit code 0 и совпадения ответа с `DEPLOY_USER`. Общий timeout SSH-процесса —
30 секунд, проверки known_hosts ограничены 10 секундами каждая.

Отчёт сохраняет метаданные ключа и добавляет `connection.status`, `stage`, `reason`.
Причины DNS, timeout, отказа соединения, аутентификации и host key выдаются
фиксированными кодами; stdout/stderr процесса, пути и имя удалённого пользователя
не выводятся. Временный каталог удаляется в `finally`; ошибка очистки делает
общий статус неуспешным. Команда без `--connect` сохраняет локальную проверку ключа
без сетевого подключения. Диагностика не передаёт bundle и не вызывает bootstrap,
миграции, Docker или рестарты сервисов.

Для публикации сохраняются встроенные CI_REGISTRY_* variables. Для **VPS** заранее
создать отдельный GitLab Deploy Token только с `read_registry`, выполнить login
от имени deploy-пользователя через `--password-stdin` и защитить Docker config
(или использовать credential helper). Эти credentials остаются на VPS; дополнительных
registry CI variables адаптеру не нужно. Не использовать персональный admin token
или краткоживущий CI_JOB_TOKEN как постоянный серверный login. Нужен runner с
доступным Docker daemon, как для уже существующих build/integration jobs.

### Подготовка VPS и доверенного адаптера

Создать deploy-пользователя, установить Node.js 24+, util-linux flock,
Docker/Compose и настроить доступ к локальному Docker daemon. Доступ к Docker
фактически даёт административные возможности на хосте: выделить этот доступ
только deploy identity. SSH key использовать только для этого приложения;
запретить forwarding/PTY в authorized_keys (например, опция `restrict`).

Оператор создаёт следующие каталоги, принадлежащие deploy-пользователю, mode 0700:

```text
DEPLOY_ROOT/
  releases/
  shared/
    state/
    backups/
```

Соберите серверный комплект из чистого checkout проверенного коммита.
Укажите в `DEPLOY_TOOLS_ARCHIVE` абсолютный путь к новому локальному архиву.

~~~sh
tar -C docker/release -cf "${DEPLOY_TOOLS_ARCHIVE:?Set a new absolute archive path}" \
  deploy-server.sh deploy-server.mjs deploy-bundle.mjs manifest.mjs \
  published-manifest.mjs image-diagnostics.mjs
~~~

Все шесть файлов устанавливаются вместе в `DEPLOY_ROOT/deploy-tools/`.
GitLab публикует образы и release manifest. Bundle кандидата отправляется по
SSH отдельно и серверный комплект не заменяет.
Адаптер не загружается и не запускается из непроверенного stdin. Обновлять эти
файлы отдельно после review, совместимым комплектом; смена протокола требует
обновления адаптера до следующего тега. Скрипты запускаются через sh/node,
executable bit не требуется. Не разрешать посторонним изменять tools и каталоги.

Для диагностики перехода `prepared → images_ready` установленные
`deploy-server.mjs` и `deploy-bundle.mjs` должны поддерживать формат
`[image-acquisition]` из того же проверенного набора. CI передаёт только этап,
имя сервиса, доступный код выхода Docker и фиксированную категорию ошибки.
Обновление кандидата само по себе не обновляет установленные `deploy-tools`.

Для идентификации установленного комплекта сравнивайте SHA-256 всех его файлов
с одним проверенным исходным комплектом и записывайте исходный Git SHA в
операторском журнале. Сверяйте дополнительные модули, если инструменты их
импортируют. Поддержка старого формата bundle проверяется отдельно от поддержки
новых диагностических строк в CI. Серверный валидатор принимает базовый набор
файлов и тот же набор с `docker/release/image-diagnostics.mjs`. Контрольные
суммы каждого файла и привязка к тегу, SHA и pipeline обязательны в обоих случаях.

CI и ручные команды `release.sh continue` и `release.sh repair-scheduler-healthcheck`
передают фиксированную строку `[coordinator] stage=post-commit-finalization`, если
current уже зафиксирован, а очистка или запись receipt завершилась ошибкой.
Команды возвращают ошибку без исходного вывода Docker. При ошибочном либо
прерванном SSH-ответе сверяйте current, revision, operation и
receipt с identity исходного кандидата до следующего действия. В частности,
успех повторного чтения state после разрыва SSH не заменяет проверку receipt
и health. Для уже зафиксированного кандидата продолжение тем же комплектом и
той же identity повторно проверяет health и завершает финализацию без
повторной миграции. Для `starting` ниже описан отдельный узкий сценарий.

Для проверки расширенного формата используйте две локальные копии проверенных
исходников. В первой нужны установленные `deploy-server.mjs`, `deploy-bundle.mjs`,
`manifest.mjs`, `published-manifest.mjs`, `image-diagnostics.mjs` и любые
дополнительные относительные импорты этих файлов. Во второй нужен полный
исходный набор базового bundle. Его состав для этого валидатора можно
получить без чтения production-конфигурации:

~~~sh
node --input-type=module -e 'import {bundleFiles} from "./docker/release/deploy-bundle.mjs"; console.log(bundleFiles.join("\n"))'
~~~

Сверьте обе копии с известными хешами и просмотрите исходники перед запуском
теста, так как Node выполняет код верхнего уровня при импорте. В качестве
исходников bundle можно использовать базовый `v1.0.13`. Тест берёт подлинный
`image-diagnostics.mjs` из копии установленных инструментов и собирает
расширенный вариант локально. По SSH копируйте только исходники, без `.env`,
`runtime.env`, журналов и backup settings.

Пример копирования для Bash с уже настроенным SSH-доступом. Замените
`bundle_name` именем проверенного bundle перед выполнением.
Команды только читают исходники на VPS и записывают локальную копию.

~~~bash
(
  set -euo pipefail
  umask 077
  bundle_name='vX.Y.Z-PIPELINE'
  [[ $bundle_name =~ ^v[0-9]+\.[0-9]+\.[0-9]+-[1-9][0-9]*$ ]]
  evidence=$(mktemp -d)
  mkdir "$evidence/tools" "$evidence/bundle"
  host=deploy@tsimib20.fvds.ru
  for f in deploy-server.mjs deploy-bundle.mjs manifest.mjs published-manifest.mjs image-diagnostics.mjs; do
    scp -B -o StrictHostKeyChecking=yes -o UpdateHostKeys=no \
      "$host:/srv/pizza/deploy-tools/$f" "$evidence/tools/"
  done
  inventory=$(node --input-type=module -e 'import {bundleFiles} from "./docker/release/deploy-bundle.mjs"; console.log(bundleFiles.join("\n"))')
  while IFS= read -r f; do
    mkdir -p "$(dirname "$evidence/bundle/$f")"
    scp -B -o StrictHostKeyChecking=yes -o UpdateHostKeys=no \
      "$host:/srv/pizza/releases/$bundle_name/$f" "$evidence/bundle/$f"
  done <<< "$inventory"
  printf '%s\n' "$evidence"
)
~~~

~~~sh
RELEASE_EXTENDED_TOOLS_DIR=/absolute/path/to/reviewed-tools \
RELEASE_EXTENDED_BUNDLE_DIR=/absolute/path/to/reviewed-extended-bundle \
node --test --test-name-pattern='reviewed extended bundle' docker/release/deploy-ssh.test.mjs
~~~

Пропуск этого теста означает, что расширенный комплект ещё не проверен.

До первого bootstrap подготовить `shared/runtime.env` (0600) с **полной** конфигурацией Compose:
параметры из существующего корневого `.env`, NGINX_PORT, APP_URL, постоянные APP_KEY и
JWT_SECRET, DB_*/POSTGRES_*, Redis/RabbitMQ/MinIO credentials. Это не копия `.env`
из CI: корневой `.env`, app/.env, .env.testing и локальные overrides не доставляются.
Не хранить runtime-секреты в CI, bundle или manifest. Подготовить ingress/TLS,
DNS, firewall, обновление сертификата и отдельную безопасную копию backup.

### Первый VPS без домена: закрытая проверка

До DNS/TLS используется только SSH-туннель. Минимальная настройка совместима
с существующими тремя Compose-файлами и `checkCompose`:
`NGINX_PORT=127.0.0.1:8080`, `APP_URL=http://127.0.0.1:8080`.
NGINX_PORT здесь — существующая Compose port specification: результатом является
один порт `127.0.0.1:8080:80`, а не публикация на всех интерфейсах. Не заменять
его просто на `8080`. Внутренние health checks продолжают обращаться к порту 80
в контейнере. Same-origin frontend использует `/api`, CORS для туннеля не нужен.
Release health checks проверяют приложение из контейнера, поэтому доступность
туннеля и фактический host bind оператор проверяет отдельно.

Дополнительный корневой `.env.example` не нужен: существующий корневой `.env`
документирует публичные Compose-параметры, `.env.local` содержит локальные
секреты и загружается после него через `--env-file`. `app/.env.example` остаётся
шаблоном Laravel для локального `app/.env`.

Для release deployment единственный источник production-настроек —
`/srv/pizza/shared/runtime.env` (0600, владелец deploy). Это уже предусмотренный
серверным адаптером механизм, а не дополнительная копия локального окружения.
Адаптер не доставляет локальные `.env`/`.env.local`/`app/.env`, создаёт пустой
bundle/.env и загружает runtime.env через `--env-file`; переменные приложения
из shell исключены. Production Compose передаёт настройки Laravel через
container environment, поэтому отдельный `app/.env` в production не нужен.
Не хранить production-секреты в отслеживаемом корневом `.env`.

### Первый переход с v1.0.22 на PostgreSQL-роли каталога

Для нового manifest на сервере нужен отдельный приватный файл
`/srv/pizza/shared/runtime.env.<identity(manifest)>.postgres.json`.
Берите manifest из артефакта `release-manifest` соответствующего pipeline.
Вычисляйте идентификатор функцией `identity` из `state.mjs` этого релиза.
Хеш Git, номер pipeline и идентификатор предыдущего candidate для имени не подходят.
Пример структуры находится в репозитории в `docker/release/postgresql/examples/legacy-to-prepared.json`.
Этот пример и реальные пароли не входят в bundle.

1. До изменения БД подтвердите, что работает именно исходный релиз, state в idle,
   журналы не требуют восстановления и есть проверенная резервная копия данных,
   ролей и закрытой конфигурации. Согласуйте окно обслуживания. Подготовка
   меняет владельцев БД, схемы и таблиц и отзывает права PUBLIC. Обычный rollback
   приложения эти изменения не отменяет.
2. Остановите конкурирующие задания деплоя на время подготовки. Удерживайте
   ту же блокировку каталога state, что и release.sh, от проверки state до конца
   verify. Используйте проверенный код нового коммита, psql 15 и защищённое
   окружение оператора с PGHOST, PGPORT, PGDATABASE, PGUSER и PGPASSWORD.
   Проверьте адрес кластера и имя прикладной БД, а также доступ по паролю SCRAM.
   Не публикуйте порт PostgreSQL наружу. Не включайте трассировку команд.
3. Для исходного legacy оставьте DB_USERNAME и DB_PASSWORD без изменений.
   Создайте контракт версии 1 с source.mode=legacy и target.mode=prepared.
   Для первой подготовки создайте три независимых значения через
   `randomBytes(32).toString('hex')` для runtime_password, migrator_password
   и catalog_worker_password. Публикуйте приватно с правами 0600 владельца deploy
   в каталоге 0700, например функцией savePlan из backup-format.mjs с эксклюзивной
   публикацией. Не выводите JSON. Сохраните защищённую копию до изменения БД.
   Если роли уже подготовлены, возьмите исходные пароли из защищённого хранилища.
   Не придумывайте им замену и не перезаписывайте существующий файл.
4. Выполните из корня проверенного bundle сначала
   `node docker/release/postgresql-provision.mjs prepare /srv/pizza/shared/runtime.env release.json`,
   затем `node docker/release/postgresql-provision.mjs verify /srv/pizza/shared/runtime.env release.json`.
   Проверьте успешный выход обеих команд и доступ текущего релиза. При любой
   ошибке остановитесь. Не создавайте роли вручную. Освободите блокировку.
5. deploy-production запускается автоматически после публикации. Если подготовка
   не успела завершиться, убедитесь, что bundle доставлен и state по-прежнему idle.
   После подготовки повторите только deploy-production того же pipeline.
   Не используйте старый bundle v1.2.1. Для нового pipeline потребуется новое имя
   companion-файла с теми же паролями. После успешного prepared используйте
   source.mode=prepared. Переключение на split проводите отдельным релизом
   по примеру prepared-to-split.json. Сохраните прежние контракты для recovery.

### Первое обновление с Elasticsearch

Свежий runtime уже содержит `ELASTICSEARCH_PASSWORD`. При первом обновлении
старой установки `backup` и `prepare-backup` под блокировкой state автоматически
добавляют отсутствующий пароль или заполняют единственную пустую запись.
До публикации файла координатор проверяет сохранённую модель текущего релиза,
контейнеры, тома и итоговую конфигурацию Compose. Нужны приватный каталог
владельца deploy и обычный файл 0600. Запись выполняется до фазы `prepared`.
Если последующий шаг завершился ошибкой, сохраните обновлённый runtime для повтора.

`check` только проверяет конфигурацию, поэтому до обновления он может сообщить
об ошибке. Повтор операции, rollback и recovery не создают новый пароль.
При наличии существующих данных Elasticsearch и утраченном пароле остановитесь
и восстановите исходный секрет из защищённой копии. Не удаляйте том и не
запускайте повторную инициализацию. Храните актуальную приватную копию runtime
отдельно от release bundle и резервной копии данных.

Bootstrap-пароль получает Elasticsearch. Для создания отдельных пользователей
PHP, catalog-worker и catalog-maintenance нужен PostgreSQL-контракт candidate
с целевым режимом `prepared` или `split`. Обновление runtime этот контракт
не создаёт. Проверьте его до релиза с поиском по каталогу.

### MinIO

Для существующего `runtime.env`, созданного до выделения MinIO application identity,
после установки отдельно проверенного `create-runtime.mjs` дополнить файл без вывода
значений:

```sh
node /srv/pizza/deploy-tools/create-runtime.mjs ensure-minio-app-credentials /srv/pizza/shared
stat -c '%a %U:%G %n' /srv/pizza/shared/runtime.env
```

Команда атомарно добавляет только случайные `MINIO_APP_USER` и
`MINIO_APP_PASSWORD`, если обе переменные отсутствуют. Она не запускает Docker и не
обращается к MinIO. При наличии только одной переменной или небезопасных правах
команда отказывает без изменения файла. Не редактировать и не печатать runtime.env.
Если credentials уже записаны, но не соответствуют пользователю MinIO, provisioning
завершается отказом до запуска PHP; автоматической смены пароля нет. Ротацию нужно
проводить отдельной согласованной операцией, синхронно обновив закрытый runtime.env
и MinIO identity, не раскрывая значения в журнале.
Само создание MinIO identity и применение policy выполняет release coordinator:
после запуска MinIO, до PHP, он запускает `minio-init` одноразовым Compose run.
Повтор release безопасно применяет ту же policy; существующего пользователя и его
пароля init не изменяет, отсутствующего создаёт из закрытого runtime.env.

Для первого закрытого запуска установить отдельно просмотренный
`docker/release/create-runtime.mjs` в `/srv/pizza/deploy-tools/` и выполнить
от deploy-пользователя после подготовки каталога shared (0700):

```sh
node /srv/pizza/deploy-tools/create-runtime.mjs /srv/pizza/shared 8080
stat -c '%a %U:%G %n' /srv/pizza/shared/runtime.env
```

Это отдельный операторский инструмент, не часть delivery bundle. CI запускает
только его тесты; deploy/coordinator/bootstrap генератор не вызывают. Он не
запускает Docker и не читает локальные env-файлы. Создаёт один runtime.env:
независимые случайные APP_KEY/JWT_SECRET/пароли, согласованные DB_*/POSTGRES_*
и loopback-доступ. APP_KEY — `base64:` + base64 от 32 случайных bytes.

Генератор требует принадлежащий текущему пользователю приватный каталог без
symlinks, записывает полный файл 0600 во временный каталог 0700 и публикует
через exclusive hard link с fsync. Существующий файл никогда не заменяет;
symlink или небезопасные права отклоняет. Существующий обычный файл 0600
текущего пользователя сохраняет без проверки правильности его содержимого.
Секреты не передаются через argv и не выводятся. При ошибке после публикации
файл уже может существовать: сначала проверить его наличие и права, не удалять
и не генерировать новые ключи вслепую.

До первого bootstrap проверить конфигурацию по таблице ниже через
`docker compose ... config --quiet` с runtime.env и manifest image references.
Сам bootstrap не создаёт runtime.env; без него первый запуск невозможен.
При повторном deploy используется тот же файл, генератор повторно не нужен.
Его повторный ручной запуск сохраняет существующий файл даже при другом порте;
это не инструмент изменения порта или ротации credentials. Не запускать
`key:generate`/`jwt:secret` для уже развёрнутого приложения.
Не выводить секреты в терминал, логи или аргументы команд.

Полный набор входных переменных runtime.env:

| Переменные | Согласование / назначение |
| --- | --- |
| `NGINX_PORT` | Loopback bind контейнера Nginx, например `127.0.0.1:8080`. |
| `APP_URL` | Внешний origin, например `https://anyapizza.ru`. Для закрытого запуска через туннель — локальный HTTP URL туннеля. |
| `TRUSTED_PROXY_IP` | Один IPv4/IPv6-адрес непосредственного TLS-прокси, видимый контейнерному Nginx как `$remote_addr`. Для прямого HTTP оставить пустым. |
| `APP_KEY`, `JWT_SECRET` | Постоянный Laravel AES-256 key (`base64:` + 32 bytes) и независимый случайный JWT secret |
| `DB_CONNECTION`, `DB_HOST`, `DB_PORT` | `pgsql`, `postgres`, `5432` — внутренний адрес, не VPS IP |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | В точности равны `POSTGRES_DB`, `POSTGRES_USER`, `POSTGRES_PASSWORD` |
| `POSTGRES_DB`, `POSTGRES_USER`, `POSTGRES_PASSWORD` | Инициализация нового PostgreSQL volume; смена env не меняет уже существующие роли/пароли |
| `REDIS_PASSWORD` | Один пароль для Redis, Laravel и migration isolation lock; host/port фиксированы Compose как `redis:6379` |
| `PRODUCTS_CACHE_TTL` | `3600`; основной cache остаётся database, только migration использует Redis |
| `RABBITMQ_USER`, `RABBITMQ_PASSWORD` | Compose передаёт те же credentials RabbitMQ и Laravel; host `rabbitmq`, port `5672`, vhost `/`, topology использует application defaults |
| `MINIO_ROOT_USER`, `MINIO_ROOT_PASSWORD` | Только MinIO server и одноразовый `minio-init`; не передаются PHP-FPM, Scheduler или workers |
| `MINIO_APP_USER`, `MINIO_APP_PASSWORD` | Случайные credentials app identity; Compose задаёт их как `AWS_ACCESS_KEY_ID`/`AWS_SECRET_ACCESS_KEY` только PHP-FPM и report-worker |
| `MINIO_BUCKET` | Bucket для отчётов и изображений; создаётся инфраструктурным `minio-init` |
| `MINIO_IMAGE`, `MINIO_MC_IMAGE` | Для production — согласованные ссылки по digest. При отсутствии переменных Compose использует локальные теги community-образов. |
| `POSTGRES_PORT`, `REDIS_PORT`, `RABBITMQ_PORT`, `RABBITMQ_MANAGEMENT_PORT`, `MINIO_PORT`, `MINIO_CONSOLE_PORT` | Только interpolation базового dev Compose; production удаляет все эти port mappings |

Compose фиксирует `APP_ENV=production`, `APP_DEBUG=false`, `LOG_CHANNEL=stderr`,
`AWS_DEFAULT_REGION=us-east-1`, `AWS_ENDPOINT=http://minio:9000`,
`AWS_USE_PATH_STYLE_ENDPOINT=true`. MAIL_* не передаются production Compose;
внешняя почта сейчас не настроена. PHP/nginx images приходят исключительно из
manifest. Production override отклоняет пустые обязательные параметры.
Bootstrap дополнительно сверяет DB_* с POSTGRES_* до создания ресурсов.

`minio-init` на каждом обычном `continue` вызывается coordinator до старта PHP.
Он динамически строит policy для заданного `MINIO_BUCKET`: ListBucket только с
`reports/` и `product-images/`; Get/Put/AbortMultipartUpload только внутри этих
префиксов; DeleteObject только для `product-images/*`. Он создаёт bucket, обновляет
одноимённую policy и прикрепляет её app identity. Root credentials доступны только
MinIO и этому одноразовому инфраструктурному контейнеру; PHP-FPM и report-worker
получают app credentials, Scheduler и outbox-worker S3 credentials не получают.
Операция сохраняет intent/completion receipt без значений credentials и завершается
до запуска приложения. Повтор после прерывания повторно применяет policy и создание
пользователя, если его нет; объекты не изменяются.

Для проверки реального runtime использовать coordinator check (после появления
state) либо `docker compose ... config --quiet`; никогда не печатать `config`,
`config --environment`, `docker inspect` или env целиком. Coordinator разбирает
Compose JSON внутри процесса, без вывода; launch/bootstrap `compose.json`
**содержит секреты** и хранится только в приватном state (0600/0700). Его нельзя
копировать в bundle, CI artifacts или диагностические вложения. Docker-admin
по своей природе может читать container environment; права deploy ограничивают
доступ к этому механизму, но не скрывают секреты от администратора Docker.

На пустом VPS bootstrap требует заранее доступных локально инфраструктурных
images: `postgres:15-alpine`, `redis:7-alpine`,
`rabbitmq:3.13-management-alpine` и собственные community MinIO/mc ниже.
Bootstrap использует `--pull never` для них; автоматически получает только
application digest images из manifest. Загрузку инфраструктуры согласовать отдельно,
проверить архитектуру и доступность; image IDs/RepoDigests сохранить в операторской
записи. Теги PostgreSQL/Redis/RabbitMQ остаются изменяемыми.

### Собственные community MinIO и mc (подготовка, не deploy)

Рецепты `docker/minio/Dockerfile.server` и `Dockerfile.mc` собирают локальные
сохранённые inputs через обязательные BuildKit named contexts. Внутри build нет
`git fetch`, сетевого разрешения Go modules или сетевой установки APK. Перед
сборкой оператор должен получить эти contexts из проверенного локального evidence;
обычный `docker build`/Compose build без named contexts намеренно не является
поддерживаемым способом сборки:

| Компонент | Официальный тег | Commit SHA |
| --- | --- | --- |
| [MinIO](https://github.com/minio/minio) | `RELEASE.2025-10-15T17-29-55Z` | `9e49d5e7a648f00e26f2246f4dc28e6b07f8c84a` |
| [mc](https://github.com/minio/mc) | `RELEASE.2025-08-13T08-35-41Z` | `7394ce0dd2a80935aded936b09fa12cbb3cb8096` |

Исходные архивы и Git metadata получены ранее и сохраняются вне checkout. Dockerfile
проверяет SHA-256 исходного архива, full commit из Git metadata и точные SHA-256
`go.mod`/`go.sum`; Go module cache проверяется `go mod verify` при `GOPROXY=off` и
`GOSUMDB=off`. APK contexts содержат только APK выбранных solver-транзакций и
`SHA256SUMS`; Dockerfile проверяет digest файла checksums и каждый APK. Индексы
v3.24/v3.22 ранее проверены подписью с key ID `6165ee59`. Сохранённый отчёт
`alpine-key-trust-20261101/REPORT.md` дополнительно связывает полный hash ключа
и его x86_64 signing role с официальным Alpine APKBUILD по проверенному HTTPS.
Это conventional Web PKI trust, не независимая offline certification; отсутствующие
исторические bytes v3.24 этим не восстанавливаются. Подлинность издателей OCI и MinIO также имеет ограничения из
сопроводительных evidence; MinIO commit/tag не подписаны.

Оба FROM предполагают **linux/amd64 manifest**, не index:

| База | Manifest digest |
| --- | --- |
| Docker Official Image `golang:alpine`, Go `1.27.3` | `sha256:bff16a94c0b4b6d9642581e2a3aa81beb3edb940b2f5a3aac1d22c6a68cb7747` |
| Docker Official Image `alpine:3.22` | `sha256:dc92f017beea8e7f43263073d717f7bc011228c95d5312e440deb4d035bb4eec` |

Локальные image IDs прошли MinIO image contract и isolated backup/restore tests
2026-10-31. Go toolchain закреплён digest-ом; `GOTOOLCHAIN=local`, `GOAMD64=v1` и
`CGO_ENABLED=0` исключают автоматическую замену toolchain и C toolchain. Build
выполняется с `--network=none`; базовые OCI inputs загружены из сохранённых layers.
Это подтверждает offline выполнение текущего recipe, но две независимые сборки не
сравнивались побитово. В APK payload для зафиксированных пакетов не обнаружены
отдельные license/notice файлы; выражения лицензий из `.PKGINFO` и отсутствие таких
текстов документированы в APK evidence. Образы включают upstream `LICENSE`,
`CREDITS` и `NOTICE`. Перед публикацией отдельно проверить полноту сторонних
уведомлений; это не юридическое заключение. Community upstream архивирован; своя
сборка не обеспечивает будущие security fixes.

Подготовить абсолютные пути к локальным contexts и выполнить только после отдельного
разрешения:

```sh
docker buildx build --pull=false --platform linux/amd64 --load \
  --build-context minio-source="$MINIO_SOURCE_CONTEXT" \
  --build-context minio-git="$MINIO_GIT_CONTEXT" \
  --build-context gomodcache="$GOMODCACHE_CONTEXT" \
  --build-context apk-build="$APK_BUILD_CONTEXT" \
  --build-context apk-runtime="$SERVER_APK_RUNTIME_CONTEXT" \
  -f docker/minio/Dockerfile.server \
  -t pizza-infra/minio-community:RELEASE.2025-10-15T17-29-55Z docker/minio
docker buildx build --pull=false --platform linux/amd64 --load \
  --build-context mc-source="$MC_SOURCE_CONTEXT" \
  --build-context mc-git="$MC_GIT_CONTEXT" \
  --build-context gomodcache="$GOMODCACHE_CONTEXT" \
  --build-context apk-build="$APK_BUILD_CONTEXT" \
  --build-context apk-runtime="$MC_APK_RUNTIME_CONTEXT" \
  -f docker/minio/Dockerfile.mc \
  -t pizza-infra/mc-community:RELEASE.2025-08-13T08-35-41Z docker/minio
MINIO_IMAGE_DOCKER_TEST=1 node --test docker/minio/images.test.mjs
BACKUP_DOCKER_TEST=1 \
  BACKUP_TEST_MINIO_IMAGE=pizza-infra/minio-community:RELEASE.2025-10-15T17-29-55Z \
  BACKUP_TEST_PHP_IMAGE="${LOCAL_PHP_IMAGE_ID:?Set the local PHP utility image ID}" \
  node --test docker/release/backup-docker.test.mjs
```

Первый тест проверяет оба health endpoints, server `/data` с read-only root,
запись в `/data` и `/tmp`, CA bundle, shell, штатный HOME без MC_CONFIG_DIR override,
повторное создание bucket и S3 запись/чтение. `/tmp` имеет nosuid,nodev, как в restore-test.
Второй проверяет настоящий offline backup/restore, включая версии объектов.
PHP utility image с ZipArchive/AWS SDK должен быть подготовлен отдельно.
Затем выполнить существующую изолированную bootstrap/recovery репетицию ниже
с локальными production PHP/Nginx digest images. Эти проверки не обращаются к VPS.
До их успеха совместимость новых образов с production не подтверждена.

Доставка — отдельная согласуемая операция. После проверок опубликовать образы
в собственный доверенный registry (например, project GitLab Registry), используя
новые непереиспользуемые tags. Получить RepoDigests **после публикации**, сохранить
их вместе с локальными image IDs, recipe revision, исходными SHA и build logs.
Финальные digests до сборки/публикации неизвестны; не подставлять вымышленные значения.
На VPS заранее получить обе точные digest references через read_registry access.
Не присваивать своим сборкам имена `minio/minio` или `minio/mc`.

Compose defaults — локальные имена сборок выше. Для production перед bootstrap
оператор отдельно добавляет две несекретные ссылки в уже существующий runtime.env:
`MINIO_IMAGE=<own-registry>/minio-community@sha256:<published-digest>` и
`MINIO_MC_IMAGE=<own-registry>/mc-community@sha256:<published-digest>`.
Существующие ключи/пароли не менять; генератор runtime повторно не вызывать.
Значения только из shell не дойдут до release Compose: `state.mjs` намеренно
отбрасывает такие overrides. Проверить `config --quiet` с реальным runtime и
image refs из application manifest; содержимое runtime не печатать.

Manifest по-прежнему содержит только PHP/Nginx. Новые имена инфраструктуры
проходят неизменённый checkCompose; build/bind mounts по-прежнему запрещены.
Bootstrap фиксирует локальные image IDs всех сервисов в приватном compose.json.
Backup сохраняет ID исходного MinIO; restore-test запускает именно его с
`--network=none --read-only`, writable `/data` и `/tmp`, временными root credentials.
Хранить этот образ в registry и отдельном `docker image save` архиве с SHA-256:
восстановление не должно зависеть от повторной сборки или существования upstream.
На новом хосте заранее восстановить тот же image ID; также нужны PostgreSQL,
PHP utility image, bundle, runtime и state/backup согласно recovery runbook.
Не удалять старый MinIO image и не обновлять storage image вместе с recovery.

### Публикация MinIO/mc для CI (отдельная разрешаемая операция)

CI не собирает и не публикует эти инфраструктурные образы автоматически. Перед
первым pipeline отдельно разрешить следующие действия в GitLab Registry:

1. Собрать оба рецепта для linux/amd64 по зафиксированным SHA выше, под новыми
   локальными tags. Сохранить recipe revision/полный diff, хеши Dockerfile, базовые
   digests, версии Go, build logs и image IDs. Уже проверенные image IDs повторно
   не пересобирать без причины. Сверить recipes, labels и бинарные версии;
   отсутствие исходных build logs/attestation явно записать как ограничение,
   не выдавать текущий snapshot за доказанное происхождение образа.
   Изменение любого рецепта, upstream
   commit или базы требует новых tags и повторных проверок. Побитовая
   воспроизводимость не доказана, хотя финальные APK inputs уже закреплены проверяемыми SHA-256.
2. Перед публикацией выполнить `docker/minio/images.test.mjs` с явными
   `MINIO_TEST_SERVER_IMAGE` / `MINIO_TEST_CLIENT_IMAGE` и
   `MINIO_IMAGE_DOCKER_TEST=1`, затем существующий изолированный backup/restore
   тест с тем же server image ID. При ошибке ничего не публиковать. Сохранить логи
   и неизменные проверенные IDs; существующие тома/production не использовать.
3. Выбрать два новых непереиспользуемых tags в репозиториях проекта:
   `$REGISTRY_IMAGE/minio-community` и `$REGISTRY_IMAGE/mc-community`.
   `REGISTRY_IMAGE` — реальное значение CI_REGISTRY_IMAGE из настроек проекта,
   не локальное имя и не пример hostname. В tag включить upstream release,
   recipe revision и уникальный build ID; проверить отсутствие tag в Registry.
   Ограничить запись и исключить tags из cleanup policy; при доступности настроить
   immutable/protected container tags. Не перемещать уже опубликованные tags.
4. Только после закрытия блокеров и отдельного разрешения публикации использовать
   `--publish` исправленного операторского инструмента, описанного ниже, с новой
   проверенной evidence. Существующие read_registry/write_registry credentials
   вводятся интерактивно и передаются только через память. Не выполнять ручные
   `docker tag`/`docker push` в обход журнала и проверок инструмента; не передавать
   credentials в build args/образ и не включать shell tracing.

   Сохранить реальные RepoDigests и соответствие проверенным image IDs, отдельно
   от OCI config digest/index/amd64 manifest. Если опубликован index, проверить его
   linux/amd64 descriptor. Сохранить исходники/лицензии и image save архив согласно
   требованиям восстановления выше. Digest нельзя вывести из имени локального tag.
5. Создать в GitLab Settings → CI/CD → Variables две **несекретные** переменные:
   `MINIO_CI_IMAGE` = полный опубликованный
   `CI_REGISTRY_IMAGE/minio-community@sha256:<actual-published-digest>` и
   `MINIO_MC_CI_IMAGE` = `CI_REGISTRY_IMAGE/mc-community@sha256:<actual-published-digest>`.
   Здесь CI_REGISTRY_IMAGE в значении заменить буквальным адресом проекта; не
   полагаться на nested variable expansion. Scope `*`, доступны branch/MR jobs
   (не protected-only), без masking. Не менять protected production secrets.
   Пустые переменные и tags вместо digest намеренно останавливают minio-images job.

Отдельный job minio-images сначала валидирует ссылки, затем получает оба digest images и запускает
существующий MinIO/mc contract test на локальном Docker daemon через Node tooling
image. Проверяются read-only server/client, health, CA/HOME, bucket-init и S3
запись/чтение. Ошибка блокирует backend tests, production integration и публикацию
production PHP/Nginx, но не сборку/публикацию служебного CI PHP image. Frontend,
release-checks и production-config имеют needs: []; PHP static jobs зависят только
от build, backend tests — от build и minio-images. Production integration/publish,
manifest и deploy сохраняют полный stage barrier без обходящих его needs. Helper
получает через stdin только публичный тест; Registry credentials не передаются.
Backend job использует `MINIO_CI_IMAGE` как service `minio`, PostgreSQL/RabbitMQ и
прежний `wait-services.php` (head/create bucket через AWS SDK), затем Laravel tests.
Production integration на своём runner заранее получает те же private digest
images и передаёт их Compose как MINIO_IMAGE/MINIO_MC_IMAGE; credentials остаются
в job, не в test helper. Application publish/manifest/protected-tag deploy gates
не изменены. Нужен linux/amd64 runner с доступным Docker daemon/socket.

Для same-project Registry предусмотрены существующие встроенные CI_REGISTRY_*
credentials и стандартная авторизация Runner для services по CI_JOB_TOKEN;
долгоживущий токен для CI заранее добавлять не требуется. Доступ не подтверждён:
в GitLab UI проверить, что Registry включён, runner доступен для unprotected
branch/MR refs, обе несекретные image variables имеют scope * и не protected-only,
а пользователь запуска имеет право чтения private images (как минимум Reporter).
Проверить отсутствие конфликтующего DOCKER_AUTH_CONFIG и настройки job-token
access; fork MR pipelines не считать автоматически авторизованными в Registry
родительского проекта и не выдавать им постоянные write credentials. Первый согласованный
pipeline после публикации ещё должен подтвердить фактический Runner access. См. [GitLab Registry authentication](https://docs.gitlab.com/user/packages/container_registry/authenticate_with_container_registry/)
и [private images/services](https://docs.gitlab.com/ci/docker/using_docker_images/).
Пока образы не опубликованы и обе переменные не настроены, CI-конфигурация
подготовлена, но новый pipeline не готов к успешному выполнению.

#### Локальная подготовка и единая финальная отправка

Операторский `publish.py`, его исходная версия, mock-тесты и результаты проверок
хранятся в приватном долговременном каталоге вне checkout и `/tmp`. Не включать
их вместе с image archives, runtime/credentials или build evidence в Git.
Исправленная версия хранится отдельно в приватном каталоге
`/home/tsimib/pizza-backend-artifacts/minio-publication-ready-20261101/`;
старые `publish.py`, операции, журналы, указатели и архивы не изменять.
Текущий инструмент имеет три явных режима (путь задаёт оператор):

```sh
# Offline: проверка двух закреплённых IDs/версий/recipes и резервное копирование.
python3 "$MINIO_PUBLICATION_TOOL" --prepare "$MINIO_PUBLICATION_STORAGE"
# Только после отдельного разрешения: сначала доставка source/notices package,
# затем образы. Для обоих режимов подтвердить Registry path и исключительное окно.
REGISTRY_PROJECT_CONFIRMED=registry.gitlab.com/jihannaxz1/pizza-backend \
REGISTRY_EXCLUSIVE_PUBLICATION=yes \
  python3 "$MINIO_PUBLICATION_TOOL" --publish-sources "$MINIO_PREPARED_EVIDENCE"
# Образы:
REGISTRY_PROJECT_CONFIRMED=registry.gitlab.com/jihannaxz1/pizza-backend \
REGISTRY_EXCLUSIVE_PUBLICATION=yes \
  python3 "$MINIO_PUBLICATION_TOOL" --publish "$MINIO_PREPARED_EVIDENCE"
```

`--prepare` не обращается к Registry и не запрашивает credentials. Он создаёт
новую операцию schema 4 с уникальным именем; старые schema 2/3 evidence и trial IDs
для публикации отклоняются. Закреплена финальная пара локальных IDs:

- MinIO: `sha256:2a4a6bdc196960d85ececed03cdd37faea0f2cb90ebc6fdc01fb03586f3a16f6`,
  BuildKit record `m1aamt8p0fzvo4h3vmn9wlojd`.
- mc: `sha256:0da104852e8288d0a15b377dfdfffc721173cde3730f65fbc92df5bd115da992`,
  BuildKit record `1zfou1x7hkdbooajguz3gkt05`.

Это локальные OCI index IDs, а не подтверждённые Registry references.
Инструмент экспортирует существующие records через `buildx history export`,
проверяет output digests, исходные blob digests provenance и побайтное совпадение
встроенных Dockerfile с текущими recipes. Он сохраняет исходный bundle, records,
status logs, расширенный provenance и извлечённые Dockerfile; затем связывает
output index с полным image archive и subject встроенной in-toto attestation с
linux/amd64 manifest. Параметры, dependencies и времена inline provenance сверяются
с расширенным BuildKit predicate. Сам predicate из build record не содержит subject:
его связь с образом проверяется через record output и архивную attestation.
Это локальная проверка целостности, не независимая подпись издателя; BuildKit
помечает resolvedDependencies неполными для локальных named contexts.
Инструмент сохраняет
архив с SHA-256, проверяет полный OCI-граф (index, manifests, configs, layers и
attestations) без `docker load`, записывает
версии, inspect/history, recipes, HEAD/diff и копию самого инструмента. Хранилище
принадлежит оператору, mode 0700; для чувствительных файлов используется umask 077.
`--publish` повторно проверяет backup/IDs/recipes, запрашивает существующие
credentials только в интерактивном терминале. GitLab password/token и scoped bearer
остаются в памяти; Docker Engine получает bearer через request-scoped
`X-Registry-Auth` по фиксированному Unix socket. Нет `docker login`, auth-файлов,
credential subprocess arguments или credential-bearing free-form logs. Проверяются
TLS, запрет redirects, daemon debug и insecure Registry configuration.
Оба режима фиксируют Docker daemon `/var/run/docker.sock`.

В новой evidence сохраняются результаты проверок и SHA-256 всех подготовленных
файлов; перед публикацией они перепроверяются вместе с OCI-графом и build records.
Проверяются LICENSE/NOTICE/CREDITS из фактических слоёв обоих образов относительно
сохранённых upstream материалов. Подготовлен отдельный закреплённый комплект
исходников и notices; точные результаты, способы доставки и окончательный порядок
действий приведены в [итоге подготовки MinIO/mc](MINIO-PUBLICATION.md).
Прежние общие лицензионные блокеры заменены проверкой конкретного dossier по
SHA-256, его image IDs, проверенным исходникам и notices. Исторические evidence
не переписываются. Независимая цифровая подпись — отдельное усиление, не новый
обязательный gate этой процедуры; существующие проверки provenance сохраняются.

**До первого push образов** обязателен source/notices package с равноценным доступом
для всех получателей образов. `--publish-sources` использует scoped package token
через интерактивный ввод, сохраняет неопределённый результат до PUT и проверяет
скачивание/хеш. Если пакет уже есть с тем же хешем, PUT не выполняется; иной хеш,
неясный 404, TLS/auth/redirect ошибка останавливают операцию. После сбоя PUT не
повторять автоматически. Для `--publish` credentials дополнительно требуют
`read_package_registry`: инструмент скачивает и сверяет source archive перед
первым push. Basic auth направляется только в фиксированный API проекта GitLab;
разрешённый signed redirect в `storage.googleapis.com` получает запрос без auth.
Ни source, ни image publication не выполняются в режиме `--prepare`.

Перед каждым push проверяется отсутствие тега; запись `push_started_result_unknown`
сохраняется атомарно **до** команды. После push проверяются digest реального remote
index, amd64 manifest/config digest, pull по digest, локальный image ID/RepoDigest
и неизменность тега. У этих образов Docker containerd store использует OCI index
как `.Id`; его нельзя сравнивать с config digest. Push сохраняет исходный index
и attestations, без `--platform`, который отбросил бы их. Даже если digest
локального index совпадёт с remote, Registry reference принимается только после
реального GET/проверки manifest bytes и успешного pull, а не из локального `.Id`.
Только успех обоих образов создаёт `ci-image-values.json`; GitLab variables инструмент
не меняет. Ошибка/прерывание сохраняет `stopped_requires_reconciliation`, состояния
каждого образа и уже полученные digests. Два push не атомарны; повторный запуск
этой операции запрещён автоматически. После сбоя отдельно разрешить read-only
сверку двух сохранённых тегов в Registry с ожидаемыми config IDs и проверку digest
pull: не повторять push и не удалять частично опубликованный образ вслепую.
После SIGKILL состояние перед push остаётся неопределённым; автоматический
повторный push запрещён. Auth-каталоги инструмент не создаёт.
Локальная блокировка предотвращает конкурирующее выполнение одной операции,
но исключительное окно/immutable tags по-прежнему нужны против других publishers.

Перед финальным commit завершить все правки и локальные проверки. Публикация
инфраструктуры и настройка двух CI-переменных требуют отдельных разрешений;
их следует завершить до финального Git push, который создаёт branch/MR pipeline.
Затем одним согласованным commit/push отправить полный набор исходников, тестов
и документации. Промежуточные commit/push и Git tags для подготовки не выполнять.

Production integration сначала запускает `archive-production-source.sh`: HEAD
должен совпадать с `CI_COMMIT_SHA`, все новые MinIO/CI-файлы должны отслеживаться,
tracked diff и untracked файлы запрещены. Ignored reports не мешают. Затем
`git archive HEAD` передаёт полный зафиксированный checkout. До финального commit
локальная рабочая директория намеренно не проходит gate; новые файлы не попадут
в архив старого HEAD. Не обходить это копированием произвольного dirty checkout.
Helper сверяет MinIO/mc digest references с полученным Compose перед сборкой.
Production release получает те же явно выбранные ссылки через существующий
runtime.env; application manifest остаётся PHP/Nginx. На существующем production
смена storage images требует отдельной операции, не входит в публикацию для CI.

После согласованного bootstrap открыть туннель с рабочей станции отдельным
операторским SSH-ключом с разрешённым forwarding:

```sh
ssh -o StrictHostKeyChecking=yes -o ExitOnForwardFailure=yes -N \
  -L 127.0.0.1:8080:127.0.0.1:8080 deploy@149.154.64.169
```

Открывать `http://127.0.0.1:8080`, проверять `/up` и `/api/products`. CI deploy
key с `restrict` не подходит для туннеля; не снимать его ограничения ради
проверки. Не настраивать forwarding/SSH/firewall автоматически. До первого
запуска проверить версию Docker Engine (для loopback publishing нужна 28+;
старые версии имели ограничение изоляции localhost в общей L2-сети;
[документация Docker](https://docs.docker.com/engine/network/port-publishing/)).
HTTP внутри SSH-туннеля не означает настроенный публичный HTTPS. Публичный
запуск требует отдельной проверки домена, DNS, TLS/renewal и ingress.

### Runtime для публичного HTTPS

Для новой публичной установки генератор принимает внешний HTTPS origin третьим
аргументом. Listener контейнерного Nginx остаётся привязанным к loopback:

```sh
node /srv/pizza/deploy-tools/create-runtime.mjs /srv/pizza/shared 8080 https://anyapizza.ru
```

Для существующего релиза генератор сохраняет `runtime.env` побайтно. В отдельно
согласованное окно, до начала новой release-операции, оператор меняет нужные
значения в существующем `/srv/pizza/shared/runtime.env`, сохраняя права 0600,
владельца и все ключи/пароли. Для `v1.0.5` исходный `APP_URL` был loopback, поэтому
публичный домен не входил в список Sanctum. Указать `APP_URL=https://anyapizza.ru`.
Compose передаёт его PHP, а новый PHP-контейнер при запуске собирает
`config:cache` из container environment. Изменение файла само по себе не меняет
environment работающего контейнера. Пересборка Laravel config в старом контейнере
прочитает его прежний environment. Применять изменение в штатном релизе.

На TLS ingress сохранять публичный Host и **перезаписывать** схему клиентского
запроса, например в HTTPS location host Nginx:

```nginx
proxy_set_header Host $http_host;
proxy_set_header X-Forwarded-Proto $scheme;
```

Контейнерный Nginx передаёт запрос PHP по FastCGI. Сверить фактический
`$remote_addr` контейнерного Nginx для запроса через ingress. При loopback
publish он может быть адресом Docker gateway. Указать проверенный адрес в
`TRUSTED_PROXY_IP`; Laravel доверяет от него только `X-Forwarded-Proto`.
Сохранить loopback bind и ограничить прямой доступ к внутреннему listener.
Если ingress не перезаписывает заголовок, сначала исправить ingress.
Оставить `TRUSTED_PROXY_IP` пустым для прямого HTTP/локальной разработки.

При включённом access log отправить публичный `GET /up?release-probe=<метка>`
с уникальной меткой и найти эту же запись через `docker logs --since 2m "$NGINX_CID"`
контейнерного Nginx. В стандартном access log первое поле — `$remote_addr`.
Сверить его с фактическим маршрутом от TLS ingress. При недоступном access log
подтвердить адрес средствами диагностики ingress в согласованном окне.

После релиза сверить в PHP эффективные `app.url`, наличие публичного host в
`sanctum.stateful` и адрес в `trustedproxy.proxies`. Не печатать конфигурацию
целиком. Проверить публичный HTTPS ответ каталога, включая `links.first` и
`meta.path`, и гостевой запрос с настоящим origin сайта:

```sh
curl -q -sS -o /dev/null -w '%{http_code}\n' \
  -H 'Accept: application/json' -H 'X-Pizza-Client: spa' \
  -H 'Referer: https://anyapizza.ru/' https://anyapizza.ru/api/me
```

Для запроса без cookie ожидается `401`. `403` означает отказ браузерной проверки до проверки
гостевой сессии. Дополнительно сверить `200` у `/`, загруженных SPA assets,
`/up` и `/api/products?page=1`. Пустой `data` допустим. Запрос `/api/me` со SPA-маркером
и только чужим `Origin` должен вернуть `403`. `GET /api/cart` без cookie и bearer
должен вернуть `401`. Здоровые внутренние сервисы не подтверждают эти внешние проверки.

Отдельно проверить в чистом браузерном профиле, что каталог открывается гостем
без ошибки сессии. При наличии товара его добавление и изменение количества
остаются локальными и переживают обновление страницы. Оформление должно открыть
вход. Перенос в аккаунт и отправка заказа меняют данные, выполняйте их на
изолированном стенде либо в рамках отдельно согласованного сценария.

### Проверка браузерной авторизации через публичный HTTPS

Используйте отдельный профиль браузера и утверждённую синтетическую учётную запись.
Проводите проверку после выпуска версии с браузерными сессиями.

1. Сверьте публичный HTTPS URL SPA с `APP_URL`. Host и порт должны совпадать.
   При стандартном HTTPS-порте используйте URL без явного `:443`. SPA и
   `/api` должны обслуживаться с одного origin.
2. Откройте SPA и начните вход или регистрацию. В Network подтвердите
   `GET /api/csrf-cookie` со статусом `204` перед отправкой формы.
   Проверьте наличие CSRF-cookie и атрибуты session cookie
   `Secure`, `HttpOnly`, `SameSite=Lax`, `Path=/` и host-only.
3. Зарегистрируйте синтетического пользователя или войдите под ним.
   Проверьте имя пользователя в интерфейсе и статус `200` для `GET /api/me`.
4. Обновите страницу через F5. Профиль должен восстановиться через `/api/me`.
5. Откройте тот же URL в новой вкладке того же профиля браузера.
   Убедитесь, что профиль доступен без повторного входа.
6. Выполните logout во второй вкладке и проверьте успешный `POST /api/logout`.
7. Вернитесь в первую вкладку и обновите страницу. Подтвердите `401` у
   `GET /api/me` и отсутствие доступа к корзине без повторного входа.
   Проверку повторной отправки старой cookie выполняйте автоматизированным
   тестом на изолированном стенде.

Фиксируйте только статусы, имена cookies и их атрибуты. Не переносите значения
cookies, токены, пароли, тела запросов или HAR в логи и отчёты.

### Доставка, первый bootstrap и повтор

CI сверяет Git-тег (включая annotated tag) с CI_COMMIT_SHA. Manifest сверяется
с IDs/digests из evidence **этого pipeline**. Файлы Compose/coordinator берутся
через `git show SHA:path` по фиксированному allowlist; произвольные image variables
не являются входом deploy. SHA-256 защищает целостность передачи по аутентифицированному
SSH, но не является отдельной цифровой подписью и не защищает от компрометации CI.

JSON bundle передаётся через stdin SSH, без tar/extract и без секретов. Сервер
проверяет checksum, identity, состав/хеши файлов, ограничения путей и ownership,
затем атомарно публикует `releases/TAG-PIPELINE_ID`. Пустой `.env` создаётся самим
адаптером только для совместимости интерфейса Compose; параметры берутся из
серверного runtime.env. Повтор доставки принимает только идентичные файлы.

При отсутствии `state.json` job оставляет проверенный bundle и **завершается
ошибкой без запуска сервисов**. Первый bootstrap всегда ручной. После проверки
bundle, проекта, runtime, Docker login и наличия infrastructure/tooling images
оператор от имени deploy-пользователя задаёт локальные переменные (не секреты):

```sh
STATE_DIRECTORY="$DEPLOY_ROOT/shared/state"
BACKUP_ROOT="$DEPLOY_ROOT/shared/backups"
RUNTIME_ENV="$DEPLOY_ROOT/shared/runtime.env"
COMPOSE_BUNDLE="$DEPLOY_ROOT/releases/$RELEASE_TAG-$RELEASE_PIPELINE_ID"
RELEASE_MANIFEST="$COMPOSE_BUNDLE/release.json"
sh "$COMPOSE_BUNDLE/docker/release/release.sh" bootstrap "$STATE_DIRECTORY" \
  "$RELEASE_MANIFEST" "$COMPOSE_BUNDLE" "$RUNTIME_ENV" "$PROJECT" "$BACKUP_ROOT"
```

PROJECT — постоянное имя нового Compose проекта, RELEASE_TAG/RELEASE_PIPELINE_ID —
идентификаторы доставленного релиза. Следовать ограничениям bootstrap ниже;
не регистрировать существующие данные вручную. После **успешного** bootstrap
установить его backup settings в фиксированный серверный путь:

```sh
install -m 600 "$STATE_DIRECTORY/bootstrap/backup-settings.json" \
  "$DEPLOY_ROOT/shared/backup-settings.json"
```

Повторить только deploy-job того же pipeline: coordinator проверит current и
readiness, не повторяя миграции. Не пересоздавать весь pipeline под тем же image
tag: существующий preflight публикации намеренно запрещает его перезапись.
Для следующего version-тега автоматический адаптер вызывает существующие
`backupRelease` → `continueRelease`, эквивалентные `release.sh backup` → `continue`.
Все прежние backup/restore-test, migration receipts, readiness и commit гарантии
сохраняются; `current` управляется только coordinator, symlink current не вводится.

### Ошибки и результат

- Успех job означает подтверждённое завершение coordinator/readiness. Проверить
  `release.sh status`, ожидаемый current/phase idle и внешний SPA/API по HTTPS.
  Доступность публичного DNS/HTTPS job дополнительно не доказывает.
- Ошибка до полной доставки/валидации не запускает coordinator. Частичный JSON
  отклоняется; staging-каталог не используется как релиз. Не удалять готовые releases
  и журналы; повторить job с теми же artifacts после исправления SSH/диска.
- После разрыва SSH не считать remote process остановленным. Проверить status/lock;
  повтор либо откажет из-за общей блокировки, либо продолжит сохранённые receipts.
- Ошибка backup блокирует миграции; ошибка миграции или readiness сохраняет
  состояние. Повтор не должен повторно запускать failed migration task.
- Job **никогда автоматически не вызывает rollback/recover**. До миграций возможен
  обычный rollback, после возможного изменения схемы — явный snapshot recovery
  согласно разделам ниже, с оценкой потери изменений после backup.
- После recovery обновить `shared/backup-settings.json` из restore/backup-settings.json
  согласно recovery runbook; для повтора самого recovery сохранить original settings.
- Manifest и publication evidence хранятся в GitLab artifacts 90 дней; releases,
  source bundles и backup на сервере сохраняются отдельно, без автоматического удаления.
  Для старого повтора с истёкшими artifacts требуется отдельная проверенная процедура,
  не обход валидации и не произвольная подстановка digest.

Локальная проверка (без SSH-соединений):

```sh
node --test docker/release/deploy-ssh.test.mjs
```
## Предусловия

- Linux, Node.js 24+, util-linux flock, Docker/Compose с поддержкой `!reset` и
  `!override`; доверенные PATH, Docker daemon и Compose bundle.

- Для обновления существующая установка зарегистрирована корректным `state.json`;
  project и current соответствуют реальным контейнерам и manifest. Новую пустую
  установку регистрирует `bootstrap` ниже. Adoption рабочей установки не поддерживается.
- Каталог состояния и backup root принадлежат оператору и имеют права 0700.
  State/config/journals имеют права 0600. Каталог состояния нельзя заменять:
  flock привязана к inode. Все команды используют один каталог и daemon.
- Bundle содержит публичный `.env` и три Compose-файла из нужного коммита;
  runtime.env и backup config хранятся отдельно. Согласованы DB_* / POSTGRES_*,
  MINIO_ROOT_* / AWS_*, APP_KEY и JWT_SECRET; секреты не выводить через compose config.
- PHP_IMAGE/NGINX_IMAGE поступают из проверенного release manifest с digest,
  а не из тегов. Сохранены локальные образы current и candidate, backup tooling
  images. Pull возможен только в prepare-backup на фазе prepared.
- Внешние writers остановлены организационно. Lock не блокирует ручной SQL,
  Docker, S3-клиенты или другие процессы. PostgreSQL и MinIO копируются при
  остановленных writers; Redis/RabbitMQ не входят в backup, очереди сохраняются
  в существующих томах. Нельзя очищать их как часть релиза.
- Production требует непустой APP_URL. Только release-migration использует
  CACHE_STORE=redis; cache store приложения и JWT blacklist не меняется.
  Redis готов до `migrate --isolated=75`: cache_locks в пустой БД не требуется.
  Все release-миграции используют тот же Redis/prefix; не запускать ручные
  миграции с другим cache store параллельно coordinator.

## Первая установка на пустом проекте

`bootstrap` — подготовка к тому же backup/continue coordinator, под общей FD 9 /
flock на всю команду. Это изменяющая операция, включая настоящие миграции.
Не использовать её для регистрации существующих данных или контейнеров.

Оператор заранее готовит проверенный manifest, Compose bundle того же коммита
(три Compose-файла и пустой `.env`, как при SSH-доставке) и заранее подготовленный
runtime.env **вне bundle/Git**, mode 0600.
Файл должен существовать, быть обычным файлом (не symlink и не каталог),
принадлежать пользователю, запускающему bootstrap (на VPS — `deploy`),
иметь право чтения владельцем и не иметь никаких прав для group/other.
Режимы 0000 и 0200 отклоняются. Рекомендуемый mode — 0600;
owner-only read mode 0400 также допускается. Используйте приватный каталог
и `umask 077` при подготовке; для первого закрытого запуска предусмотрен
`create-runtime.mjs` выше. Не пересоздавайте существующий runtime с новыми секретами.
Bootstrap проверяет только метаданные файла до первого Compose/Docker вызова
и любых Docker mutations, в том числе при повторе. Отсутствующий или небезопасный
файл, а также ошибка чтения метаданных завершают bootstrap с безопасным сообщением
о runtime file; путь, содержимое и исходная ошибка не выводятся.
Нужны все DB_*/POSTGRES_* параметры с одинаковыми database/user/password,
APP_KEY, JWT_SECRET, APP_URL, Redis/RabbitMQ/MinIO credentials и MINIO_BUCKET.
APP_URL — внешний URL со схемой; для HTTPS дополнительно требуется настроить
TLS/proxy. Непустой APP_URL сам по себе не доказывает доступность HTTPS.
Не выводить `docker compose config` без `--quiet` и содержимое runtime.env.

PROJECT — новое постоянное имя Compose проекта (строчные буквы/цифры, `_`, `-`).
STATE_DIRECTORY и BACKUP_ROOT — новые абсолютные пути на локальной файловой
системе; родительские каталоги принадлежат оператору. Не переиспользовать каталог
состояния другого проекта. Для одного проекта все команды и операторы обязаны
использовать один STATE_DIRECTORY. Не запускать Compose вручную параллельно.
Infrastructure/tooling images из bundle (PostgreSQL, Redis, RabbitMQ, MinIO и mc)
должны быть заранее доступны локально; bootstrap их не скачивает. Bootstrap
проверяет и получает PHP/Nginx по manifest digest перед созданием ресурсов,
фиксирует локальные image IDs всех сервисов в закрытом compose.json.

Только при первой подготовке каталогов (существующий путь вызовет отказ mkdir):

```sh
(
  set -eu
  umask 077
  : "${STATE_DIRECTORY:?}" "${BACKUP_ROOT:?}"
  mkdir -m 700 -- "$STATE_DIRECTORY"
  mkdir -m 700 -- "$BACKUP_ROOT"
)
```

Первый запуск и повтор после сбоя — **одна и та же команда**, с теми же файлами:

```sh
(
  set -eu
  umask 077
  sh docker/release/release.sh bootstrap "$STATE_DIRECTORY" \
    "$RELEASE_MANIFEST" "$COMPOSE_BUNDLE" "$RUNTIME_ENV" "$PROJECT" "$BACKUP_ROOT"
  sh docker/release/release.sh status "$STATE_DIRECTORY"
)
```

До первой мутации проверяются отсутствие state и всех контейнеров/томов/сетей
проекта, в том числе orphan volumes; external/custom storage не принимается.
Bootstrap journal привязывает project, manifest, bundle, конфигурацию и backup
root. Создаются остановленные application placeholders; стартуют только
PostgreSQL, Redis, RabbitMQ, MinIO и одноразовый minio-init. После health и создания
bucket проверяется отсутствие пользовательских таблиц/представлений/sequences
в PostgreSQL. Затем атомарно регистрируется state с current=null и создаётся
`$STATE_DIRECTORY/bootstrap/backup-settings.json` с IDs контейнеров и utility
image. Это регистрация исходного состояния, ещё не успешного релиза.

Далее обычный coordinator останавливает writers/MinIO, создаёт baseline backup
и выполняет изолированный restore-test. Обычный continue запускает единственный
журналируемый migration container, проверяет exit 0, поднимает зависимости/PHP,
readiness, workers и последним Nginx. Только после health/API current становится
manifest, previous остаётся null; cleanup и success receipt завершают команду.

Безопасные повторы и отказы:

- До state.json повтор bootstrap сверяет journal, созданные контейнеры и стартовые
  receipts; повторно не создаёт/не запускает наблюдённые ресурсы. После SIGKILL
  возможно завершить запись receipt по фактическому состоянию контейнера.
- После state.json bootstrap продолжает обычные backup/continue фазы. Полностью
  завершённый bootstrap повторяет health/недостающий cleanup, не backup и миграции.
- Ошибка backup блокирует миграции. Ошибка migration container сохраняется:
  повтор не перезапускает failed task. Ни current, ни success receipt не публикуются.
- При отказе dependency readiness ingress/workers ещё не запускаются; повтор
  после исправления внешней причины использует завершённую миграцию. Отказ
  финального API health может оставить Nginx запущенным, current не фиксируется.
- Смена manifest/runtime/bundle, исчезновение/замена/перезапуск контейнера,
  OOM, чужие ресурсы или непустая исходная БД требуют разбора, а не удаления
  journal/state, очистки БД или нового каталога состояния.

Bootstrap не делает автоматический rollback схемы. При failed/неоднозначной
миграции применяются правила recovery ниже; первого current ещё нет, старую
версию запускать нельзя. Для последующих обычных обновлений используйте
prepare-backup/backup/continue с BACKUP_CONFIG из bootstrap/backup-settings.json;
сохраняйте тот же state directory, project и рабочие тома. После нового релиза
старый bootstrap manifest повторно не допускается.

Адресные проверки bootstrap (без Docker daemon):

```sh
node --test docker/release/bootstrap.test.mjs
node --test docker/release/release.test.mjs docker/release/deploy.test.mjs
```

Полная проверка первой установки на новых изолированных Docker-ресурсах:

```sh
BOOTSTRAP_DOCKER_TEST=1 \
BOOTSTRAP_TEST_PHP_IMAGE="$PHP_IMAGE" \
BOOTSTRAP_TEST_NGINX_IMAGE="$NGINX_IMAGE" \
  node --test docker/release/bootstrap-docker.test.mjs
```

PHP_IMAGE/NGINX_IMAGE здесь — **уже имеющиеся локально digest references** формата
manifest с production PHP/Nginx. Тест не обращается к Registry и не собирает
образы; инфраструктурные images из Compose тоже нужны локально. Он создаёт
новые случайные project/volumes, synthetic runtime.env, loopback HTTP-порт,
запускает тот же bootstrap/backup/continue и реальный Laravel на пустой БД,
проверяет Redis mutex (конкурентный migrate возвращает 75), повтор без изменения
state и удаляет только свои ресурсы. Это проверка release-протокола на выбранных
images, а не доказательство свежей сборки текущего Git SHA или работы VPS.
Fake-тесты отдельно проверяют failed migration, отказ readiness, SIGKILL,
изменение конфигурации и общую блокировку.

## Команды и границы

Переменные ниже — заранее проверенные абсолютные пути; manifest относится к
candidate, включая rollback. Не менять файлы между командами. Перед действием:

```sh
sh docker/release/release.sh status "$STATE_DIRECTORY"
sh docker/release/release.sh check "$STATE_DIRECTORY" \
  "$RELEASE_MANIFEST" "$COMPOSE_BUNDLE" "$RUNTIME_ENV"
```

`check` проверяет только manifest/state/разрешённую Compose-конфигурацию;
он не доказывает доступность образов, корректность backup или health.

| Команда | Допустимый вход | Действия и подтверждённый результат |
| --- | --- | --- |
| `prepare-backup` | новая операция / prepared → quiesced | Проверки, pinned image acquisition, preflight, последовательная остановка writers; quiesced после exit 0 без OOM |
| `backup` | ранние фазы → backup_ready | Та же подготовка; PostgreSQL dump/globals и offline MinIO snapshot, hashes/TOC и изолированный restore-test |
| `continue` | backup_ready или фаза той же операции с launch journal | migrating → migrated → starting → verified → committed; атомарное обновление current/previous, затем release_succeeded receipt/event |
| `cancel-prepared` | prepared, есть current, совпадают identity кандидата и ожидаемая revision | idle; current/previous/data сохраняются, revision увеличивается, Docker не вызывается |
| `rollback` | backup_ready и есть current | rolling_back, запуск сохранённых проверенных контейнеров current, health; current/previous неизменны, operation очищается, rollback_succeeded |
| `rollback` | migrating / migrated / starting / verified | recovery_required, остановка проверенных writers; ненулевой код, без отката схемы и запуска прежней версии |

Для согласованной отмены используйте проверенный комплект кода, содержащий
`cancel-prepared`, и оригинальный manifest кандидата:

~~~sh
sh docker/release/release.sh cancel-prepared "$STATE_DIRECTORY" \
  "$RELEASE_MANIFEST" "$EXPECTED_REVISION"
~~~

Команда под общей блокировкой сверяет журналы по полной identity. Журналы
других операций сохраняются. Связанный с кандидатом журнал или неоднозначная
запись останавливают отмену. Перед публикацией state команда записывает
`prepared_cancelled` в файл `recovery-<identity>`. Старые версии deploy
видят этот путь как запрет продолжения. После прерывания повторите команду
с тем же manifest и исходной revision, затем проверьте `status`, прежние ID
релизов и результат проверки health.

Последовательность успешного релиза:

```sh
sh docker/release/release.sh prepare-backup "$STATE_DIRECTORY" \
  "$RELEASE_MANIFEST" "$COMPOSE_BUNDLE" "$RUNTIME_ENV" "$BACKUP_CONFIG" "$BACKUP_ROOT"
sh docker/release/release.sh backup "$STATE_DIRECTORY" \
  "$RELEASE_MANIFEST" "$COMPOSE_BUNDLE" "$RUNTIME_ENV" "$BACKUP_CONFIG" "$BACKUP_ROOT"
sh docker/release/release.sh continue "$STATE_DIRECTORY" \
  "$RELEASE_MANIFEST" "$COMPOSE_BUNDLE" "$RUNTIME_ENV" "$BACKUP_CONFIG" "$BACKUP_ROOT"
```

Выполнять следующую команду только после exit 0 и проверки ожидаемой фазы.
Backup включает prepare-backup, поэтому отдельная первая команда необязательна.
Уже committed candidate не останавливается повторным backup/prepare-backup.
Повтор continue проверяет health и завершает только недостающие receipts/cleanup.

Rollback — ветка обработки неудачи, **не шаг после успешного committed**:

```sh
sh docker/release/release.sh rollback "$STATE_DIRECTORY" \
  "$RELEASE_MANIFEST" "$COMPOSE_BUNDLE" "$RUNTIME_ENV" "$BACKUP_CONFIG" "$BACKUP_ROOT"
```

Успех: exit 0, соответствующий success event/receipt и подтверждённый текущий health.
Status после успешного релиза/rollback показывает idle; проверять также opaque ID
current. Исторический receipt сам по себе не подтверждает текущую работоспособность.
Девять сервисов должны быть healthy; дополнительно проверяются read-only DB/Redis/
RabbitMQ/S3 зависимости и JSON-каталог через Nginx. Worker health проверяет PID 1,
а не выполнение реальных jobs. Ingress запускается последним.

## Ошибка, SIGKILL и recovery_required

1. Зафиксировать exit code, status, IDs/images/exit/OOM/health контейнеров и журналы
   launch/recovery; сохранить исходный bundle/runtime и backup. Не публиковать secrets.
2. После SIGKILL перечитать state: rename мог завершиться до потери подтверждения.
   Повторять ту же команду с теми же аргументами; она проверяет receipts, backup и
   конфигурацию. Не удалять journal/intent, не менять revision/phase вручную.
3. Наличие recovery intent блокирует prepare-backup/backup/continue этого candidate,
   в том числе после успешного rollback. Для новой попытки нужен новый pipeline/manifest.
   Даже оборванная symlink intent/receipt означает неоднозначность и отказ.
4. Начиная с migrating считать схему потенциально изменённой, включая failed exit
   или отсутствие start receipt. Не запускать migrate повторно, migrate:rollback
   или старые writers. Незавершённый migration container автоматически не убивается:
   отдельно проверить, закончился ли процесс и какие изменения он применил.
5. В recovery_required повтор rollback продолжает только проверенную остановку
   writers и возвращает ошибку. Receipt recovery-required с причиной
   schema_may_have_changed означает подтверждённую остановку, а не восстановление.
   При изменённых/потерянных контейнерах или stop failure часть writers может
   работать: требуется их ручная изоляция после проверки принадлежности/состояния.
6. Оператор выбирает исправление схемы/совместимую версию либо явный snapshot
   recovery ниже. Не обходить recovery_required правкой state.json и не запускать
   прежние images на потенциально изменённой схеме.

Обычный restore-test PostgreSQL использует --no-owner --no-acl. Snapshot recovery
ниже дополнительно применяет globals, owners и ACL в новой изолированной cluster.
MinIO проверяется тем же локальным image ID
с запуском отдельного сервера и чтением сохранённых версий по S3 API. Это не проверка
переноса в другую MinIO-версию/topology. Поздний отказ запуска/rollback может оставить
часть готовых сервисов работающей; операция не транзакционна.

## Продолжение v1.2.2 при max_prepared_transactions=0

Порядок предназначен для остановки в `starting` после успешной миграции и создания
catalog-worker, до проекции каталога и запуска прикладных контейнеров. Применять
только после согласования окна, перезапуска PostgreSQL и продолжения deployment.
Запретить параллельные Retry, прямые Docker-команды и внешние подключения к БД
до конца проверки. Сохранить исходный контракт и проверенный backup. Дамп ролей
не содержит паролей. Отсутствие копии контракта в prepared-20261222T114128Z
остаётся риском при потере основного файла. Процедура читает основной контракт,
не создаёт копий и не вызывает provisioner.

### Подготовка проверенного комплекта

Выполнять из корня локальной рабочей копии в Bash после ревью и тестов.
Исходные зависимости берутся из Git-объекта релиза. Четыре файла продолжения
берутся из проверенного итогового коммита HEAD. Локальный временный каталог содержит
только код. На сервере создаётся отдельный закрытый каталог. Исходные
`releases`, `deploy-tools` и `shared` не заменяются. Не повторять установку
поверх существующего комплекта. Для повтора операции использовать тот же комплект.

```bash
set -euo pipefail
umask 077
sha=650481533eb197a5845afeda36153f06d539ac01
test "$(git rev-parse 'v1.2.2^{commit}')" = "$sha"
work=$(mktemp -d)
mkdir "$work/tools"
node --input-type=module -e 'import {bundleFiles} from "./docker/release/deploy-bundle.mjs"; for (const f of bundleFiles) if (/^docker\/release\/[^/]+\.(mjs|php|sh)$/.test(f)) console.log(f)' |
while IFS= read -r f; do
  git show "$sha:$f" > "$work/tools/${f##*/}"
done
for f in release.sh release-run.mjs release-runtime.mjs coordinator-docker.mjs; do
  git show "HEAD:docker/release/$f" > "$work/tools/$f"
done
(cd "$work/tools" && sh -n release.sh && node --input-type=module -e 'await import("./release-run.mjs")' && sha256sum * > SHA256SUMS)
tar -C "$work/tools" -cf "$work/tools.tar" .
sum=$(sha256sum "$work/tools.tar" | cut -d' ' -f1)
ssh -o StrictHostKeyChecking=yes -o IdentitiesOnly=yes -i "$HOME/.ssh/pizza_backend_deploy" deploy@tsimib20.fvds.ru \
  "set -eu; umask 077; cd /srv/pizza; mkdir -m 700 repair-v1.2.2-3232702736; cd repair-v1.2.2-3232702736; cat > tools.tar; echo '$sum  tools.tar' | sha256sum -c -; tar -xf tools.tar; sha256sum --quiet -c SHA256SUMS" < "$work/tools.tar"
```

### Проверка исходного состояния на VPS

Команды ниже запускать как deploy в Bash. Сохранить переменные на время операции.
При новом сеансе восстановить переменные и проверить status. Проверка ревизии 137
ниже относится только к ремонту в starting. stop/start выполняет только `repair-postgres`.
Проверить identity кандидата, принадлежность операции, исходный SHA и ревизию.

```bash
set -euo pipefail
umask 077
T=/srv/pizza/repair-v1.2.2-3232702736
B=/srv/pizza/releases/v1.2.2-3232702736
S=/srv/pizza/shared
ID=14b99fc15fb0a6cafa1908d19e16e33a11ce4e551cce84f1123b5e9099f1b778
J="$S/state/launch-$ID-134"
args=("$S/state" "$B/release.json" "$B" "$S/runtime.env" "$S/backup-settings.json" "$S/backups")
cd "$T"
sha256sum --quiet -c SHA256SUMS
sh release.sh status "$S/state"
node --input-type=module - "$S/state" "$B/release.json" "$ID" <<'NODE'
import {readState, identity} from './state.mjs'
import {readJson} from './backup-format.mjs'
const [dir,path,id] = process.argv.slice(2)
const state = readState(dir)
if (state.project !== 'pizza' || state.revision !== 137 || state.operation?.phase !== 'starting' ||
    state.current.git_sha !== '05175dcbeb08af082f406d9c180ef92be367ef72' ||
    identity(state.operation.manifest) !== id || identity(readJson(path)) !== id) process.exit(1)
NODE
```

### Ремонт под блокировкой

```bash
sh release.sh repair-postgres "${args[@]}"
sh release.sh status "$S/state"
test -f "$J/postgres-repair-verified.json"
```

Команда сверяет сохранённый план, Compose, образы, backup и migration receipt.
В журнале launch она фиксирует намерение, сохранённую настройку, чистую остановку
и результат проверки нового запуска. Единственная запись настройки БД —
`ALTER SYSTEM SET max_prepared_transactions = 1` в postgresql.auto.conf того же
кластера. После штатной остановки без принудительного SIGKILL запускается тот же
ID контейнера. Ожидаются health, фактическая единица, тот же кластер, БД, роли,
права, миграции, данные товаров, состояние каталога и три успешных входа.
Ожидаемый результат — `postgres_repair_verified`, по-прежнему `starting`, 137.
После обрыва проверить lock/status и повторить этот блок с исходными аргументами.
При конфликте, смене контейнера, повторном незапланированном рестарте или
отказе проверки остановиться. Не править план, StartedAt, state или receipts.

### Продолжение и проверка

Только после подтверждения ремонта и согласования запуска приложения.
При обрыве продолжения повторять `continue` тем же комплектом, сверив status
и identity. Разрешены исходная операция в starting/verified либо уже
зафиксированный current этого же кандидата. В последнем случае повтор проверяет
здоровье и завершает выдачу квитанции. Не повторять ремонт после запуска каталога.
Для этой операции каталог начинается с initialize и paused. Перед проекцией
фиксируется catalog-projection-intent. Штатный catalog:search-reindex --recover
подтверждает уже опубликованное поколение при обрыве до catalog-projected.
После переключения ветки сохранить теги v1.2.1 и v1.2.2 на прежних SHA.
Не заменять manifest, pipeline, digest образов или release directory новым HEAD.

```bash
test -f "$J/postgres-repair-verified.json"
sh release.sh continue "${args[@]}"
sh release.sh status "$S/state"
test -f "$J/release-succeeded.json"
docker ps -a --filter label=com.docker.compose.project=pizza --format '{{.Names}} {{.Status}}'
curl -fsS --max-time 15 -o /dev/null -w 'site %{http_code}\n' https://anyapizza.ru/
curl -fsS --max-time 15 https://anyapizza.ru/api/products | node -e 'if (!Array.isArray(JSON.parse(require("fs").readFileSync(0,"utf8")).data)) process.exit(1)'
```

Подтвердить `release_succeeded`, `idle`, revision 139, current равный ID,
previous равный исходному current, здоровые сервисы и HTTP 200 также извне.
GitLab job автоматически не меняет статус. Retry опубликованного job загружает
код из неизменяемого bundle, который не знает о записи перезапуска.
Не запускать его для «озеленения» pipeline. Хранить проверенный комплект,
исходные релизы, все журналы и резервные копии.

## Продолжение после повреждённого healthcheck Scheduler

Только для failed launch в фазе `starting` после завершённой миграции,
до начала запуска ingress. Сначала подтвердите identity исходной операции,
неуспешный healthcheck и отсутствие параллельных операций, включая прямые
Docker-команды. Используйте отдельно установленный и проверенный комплект
release tooling с командой ниже и **исходные** bundle, manifest, runtime и
backup settings незавершённого релиза. Подстановка нового manifest блокируется.

```sh
sh "$REVIEWED_TOOLS/release.sh" repair-scheduler-healthcheck "$STATE_DIRECTORY" \
  "$RELEASE_MANIFEST" "$COMPOSE_BUNDLE" "$RUNTIME_ENV" "$BACKUP_CONFIG" "$BACKUP_ROOT"
sh "$REVIEWED_TOOLS/release.sh" status "$STATE_DIRECTORY"
```

Команда проверяет сохранённый план и migration receipt. Она принимает только
точный повреждённый PHP healthcheck Scheduler с пропавшими переменными.
Затем она записывает отдельный intent, заменяет только контейнер Scheduler
тем же образом и настройками с исправленным healthcheck и продолжает
штатные проверки и запуск. Исходные plan, compose и receipts сохраняются.
Миграция повторно не запускается, snapshot не восстанавливается, брокер и
очереди не меняются. Файлы compose, включая отдельную модель исправления,
содержат runtime-конфигурацию и предназначены для закрытого журнала.

После прерывания повторяйте только эту команду с теми же аргументами, если
подтверждено прежнее состояние операции или её завершение. При отказе
из-за изменённого плана, контейнера или runtime сохраните evidence и
остановитесь. Новый релиз допускается после `release_succeeded`, `idle` и
проверки ожидаемого current. Результат завершённой команды относится к
исходному релизу, а следующий выпуск использует исправленный Compose.

## Snapshot recovery после возможного изменения схемы

Это **явная операция с потерей изменений после backup**, а не автоматический
image rollback. Поддержан failed upgrade с незавершённой operation и существующим
current. Успешный committed deploy и первая установка без прежнего current не
переинтерпретируются как failed upgrade: команда откажет. Для них нужен отдельный
согласованный сценарий, а не подмена manifest или revision.

Предусловия:

- Подтверждённый backup именно этой operation; сохранены его COMPLETE, metadata,
  postgres.dump, globals.sql и minio.zip. Сделайте дополнительную защищённую копию
  на другом диске/узле **до** recovery; не перемещайте единственный backup.
- Все внешние writers/cron/SQL/S3 доступы исключены. Migration container должен
  завершиться; работающую или неоднозначную миграцию recover не убивает и не повторяет.
- RabbitMQ vhost / не содержит ready/unacknowledged сообщений: очереди не входят
  в backup. Preflight откажет при непустых очередях. Разберите/сохраните сообщения
  вне рабочего vhost отдельно; не используйте purge ради прохождения проверки.
  Отправленные письма и другие внешние эффекты восстановление отменить не может.
- Сохранены original candidate bundle/runtime/BACKUP_CONFIG и bundle/runtime
  прежнего current, соответствующие его deployment_config.git_sha. SOURCE_BUNDLE
  содержит три Compose-файла и публичный .env, SOURCE_RUNTIME — закрытые настройки.
  DB identity совпадает с исходной cluster; Redis/RabbitMQ конфигурация не меняется.
- Поддерживается local PostgreSQL 15 layout /var/lib/postgresql/data, один
  application login role и стандартные tablespaces. NOLOGIN роли/ACL восстанавливаются.
  Дополнительные LOGIN роли требуют отдельной процедуры восстановления их паролей:
  globals не содержит passwords, поэтому этот случай блокируется в staging.
- Все exact image IDs backup и прежнего current доступны локально, достаточно
  места для новых PG/MinIO томов и изолированного restore-test. Нет автоматического
  удаления старых/частичных томов, backup или journals.

Сначала проверить статус и backup (BACKUP_PATH берётся из сохранённого launch/recovery plan):

~~~sh
(
  set -eu
  sh docker/release/release.sh status "$STATE_DIRECTORY"
  sh docker/release/backup.sh verify "$STATE_DIRECTORY" "$BACKUP_CONFIG" "$BACKUP_PATH"
  sh docker/release/backup.sh restore-test "$STATE_DIRECTORY" "$BACKUP_CONFIG" "$BACKUP_PATH"
)
~~~

Команда recovery, включая безопасный повтор **с теми же аргументами**:

~~~sh
(
  set -eu
  umask 077
  sh docker/release/release.sh recover "$STATE_DIRECTORY" \
    "$RELEASE_MANIFEST" "$COMPOSE_BUNDLE" "$RUNTIME_ENV" "$BACKUP_CONFIG" "$BACKUP_ROOT" \
    "$SOURCE_BUNDLE" "$SOURCE_RUNTIME"
  sh docker/release/release.sh status "$STATE_DIRECTORY"
)
~~~

RELEASE_MANIFEST относится к неудачному candidate; current берётся только из
проверенного state. Команда держит ту же FD 9/flock, что и deploy/bootstrap/rollback.
При отсутствии recovery intent сначала выполняется прежний quiesce с фиксацией
recovery_required. После проверки сохранённых launch/backup/config receipts
останавливается исходный PostgreSQL. Исходные PG/MinIO volumes не перезаписываются.

В новых томах одноразовые tasks восстанавливают globals и SQL dump с
--exit-on-error, owners и ACL. Пароль application role задаётся из SOURCE_RUNTIME
без вывода в логи; временный recovery admin получает NOLOGIN. MinIO восстанавливается
существующим ZIP helper с проверкой файлов, затем проверяется запуск и чтение S3
версий существующим restore verifier. Redis/RabbitMQ не откатываются и не очищаются.

После подтверждения обоих томов тот же create/start/health протокол запускает
PostgreSQL/MinIO и **images прежнего current**; проверяет migrate:status (без migrate),
dependencies, workers и API, поднимая ingress последним. Только затем атомарно
снимается recovery_required и сохраняется state.data с именами восстановленных
томов. current/previous при failed upgrade остаются прежними. Failed migration
container удаляется после фиксации; данные и журналы не удаляются.

Признаки завершения: exit 0, event recovery_succeeded, phase idle и ожидаемый
current, receipt restore/launch-N/recovery-succeeded.json и текущий healthy/API.
Restore journal находится в $STATE_DIRECTORY/recovery-<failed-release-id>/restore.
Наличие одного старого receipt не заменяет повторную проверку health.

Следующие релизы обязательно выполняются тем же coordinator и state directory:
checkCompose применяет state.data ко всем будущим release-моделям. Новый
BACKUP_CONFIG берётся из restore/backup-settings.json, поскольку IDs PG/MinIO
изменились. Для повтора **этого** recover нужны original BACKUP_CONFIG и исходные
аргументы, а не новый settings. Не запускайте make up-prod/ручной compose up:
они не читают state.data и могут подключить повреждённые исходные тома.

Ошибки и повторы:

- SIGKILL наблюдателя: повтор recover ждёт тот же task/проверяет его exit и journal.
  После успешного импорта повторный импорт не производится, даже при readiness failure.
- Подтверждённый failed restore task не запускается снова. Он и частичные тома
  сохраняются; isolated stage PG останавливается и пишется abandoned receipt.
  После исправления причины можно явно выбрать **следующую** попытку:

~~~sh
sh docker/release/release.sh recover "$STATE_DIRECTORY" \
  "$RELEASE_MANIFEST" "$COMPOSE_BUNDLE" "$RUNTIME_ENV" "$BACKUP_CONFIG" "$BACKUP_ROOT" \
  "$SOURCE_BUNDLE" "$SOURCE_RUNTIME" 2
~~~

- Новая попытка разрешена только после terminal failure + abandoned предыдущей
  и до promotion. Она использует новые тома и тот же неизменённый проверенный backup.
  Если task ещё работает, его состояние неоднозначно или контейнер исчез, не
  удалять journals и не перескакивать attempt: остановиться для ручного разбора.
- Readiness failure оставляет operation pending и current неизменным. Исправьте
  внешнюю причину и повторите ту же попытку; уже восстановленные данные не затираются.
  Часть сервисов может работать; запрет внешних writers сохраняется до успеха.
  При изменившихся контейнерах/сети/config/backup команда откажет, не угадывая замену.
- После SIGKILL на границе atomic state commit повтор проверяет новые контейнеры,
  завершает cleanup/receipt и не переключается обратно на исходные тома.

Не удаляйте единственную копию backup или оригинальные/частичные тома для освобождения
места. При ENOSPC сначала добавьте место либо перенесите посторонние данные; backup
root и operation paths во время операции неизменны. Очистка разрешается отдельно
после проверки завершения, новой резервной копии восстановленного состояния и
согласованного retention. Автоматической destructive очистки в recover нет.

Адресные проверки:

~~~sh
node --test docker/release/recovery.test.mjs docker/release/deploy.test.mjs
BACKUP_DOCKER_TEST=1 BACKUP_TEST_PHP_IMAGE="$LOCAL_PHP_IMAGE_ID" \
  node --test docker/release/backup-docker.test.mjs
RESTORE_QUEUES_DOCKER_TEST=1 node --test docker/release/restore-queues-docker.test.mjs
~~~

Полная изолированная репетиция на уже имеющихся локально production digest images:

~~~sh
BOOTSTRAP_DOCKER_TEST=1 RECOVERY_APP_DOCKER_TEST=1 \
BOOTSTRAP_TEST_PHP_IMAGE="$PHP_IMAGE" BOOTSTRAP_TEST_NGINX_IMAGE="$NGINX_IMAGE" \
  node --test docker/release/bootstrap-docker.test.mjs
~~~

Она создаёт новый project/volumes, выполняет bootstrap и backup, имитирует failed
upgrade изменением SQL-схемы/строки и S3 object после миграций, затем проверяет
recover, прежние данные SQL/S3, отсутствие новой схемы, повтор команды и volume
mapping следующего релиза. Fixture manifests синтетические; тест проверяет
release-код на выбранных images, не происхождение images из текущего Git SHA.
Все Docker-проверки используют собственные ресурсы, без production env/VPS.

## Локальный gate и проверки на будущем сервере

Локальный прогон с Docker backup/runtime (нужны уже имеющиеся tooling images).
Bootstrap/recovery приложения, RabbitMQ, MinIO images и worker fixtures включаются
отдельными флагами, перечисленными в соответствующих разделах.

```sh
BACKUP_DOCKER_TEST=1 RELEASE_RUNTIME_DOCKER_TEST=1 \
  node --test --test-concurrency=1 docker/release/*.test.mjs
```

Для проверок завершения worker и scheduler в Docker использовать локальный
immutable PHP image ID (в формате `sha256:…`):

```sh
BACKGROUND_TEST_IMAGE="$LOCAL_PHP_IMAGE_ID" QUEUE_WORKER_TEST_IMAGE="$LOCAL_PHP_IMAGE_ID" \
  node --test --test-concurrency=1 docker/release/background.test.mjs docker/release/queue-worker-image.test.mjs
```

Дополнительно: PHPStan, PHP-CS-Fixer/Rector dry-run, Composer validate, Compose config,
Laravel suites в изолированных сервисах, frontend npm test/build и production HTTP
checks. CI job release-checks запускает пятнадцать daemon-free test-файлов (bootstrap, state/manifest,
backup evidence, coordinator, continue, recovery intent/failures и fake MinIO), а также
JS/shell syntax. Published-manifest и `docker/minio/ci.test.mjs` проверяются frontend job; release PHP helpers
и scheduler проходят php -l в phpstan job. Node 24 Alpine job требует APK util-linux
и docker-cli-compose для flock/Compose config, но не Docker daemon/socket/DinD.
Временный каталог runner должен разрешать exec для тестовых fake adapters.
Реальные Docker restore/recovery/worker проверки и PHP protocol fixtures не входят
в этот gate; полный локальный набор по-прежнему необходим.
Fake lifecycle и Docker contract fixtures не доказывают полный реальный upgrade
Laravel с пользовательскими данными. Fresh image build отдельно требует доступных
base images/зависимостей; тест существующих image IDs не заменяет новую сборку.

После покупки VPS/домена отдельно проверить: ресурсы/архитектуру и диск/inodes,
Docker/Compose/flock/fsync на выбранном filesystem, SSH/доступы, firewall и отсутствие
публичных DB/Redis/RabbitMQ/MinIO портов, DNS, TLS/renewal и redirect, APP_URL/CORS,
Registry authentication и доступность digest-образов, secrets/permissions, clocks/timezone,
внешние health/логи/алерты, reboot/restart и длительность drain реальных jobs.
Нужны репетиция полного upgrade/recovery на репрезентативных данных, контроль
ролей/ACL и offsite encrypted backups, retention и измеренные RPO/RTO. Не выполнять
первый restore drill на единственной рабочей копии данных.


## Публичный стенд приёмки ЮKassa

Стенд использует самостоятельный Compose project `pizza-yookassa-acceptance`
и собственный том PostgreSQL. Production Compose в команды стенда не входит.
В режиме магазина `disabled` обычный клиент оформляет заказ без ключа.
Явный онлайн-запрос требует UUID и при отключённом провайдере получает 503.
Ни этот ответ, ни тайм-аут после отправки платежа не переводят заказ в оплаченный.

**Подготовка оператором**

1. Выделите тестовый сервер с Docker Compose v2, свободным TCP 443, доступом к
   реестрам образов и исходящим HTTPS к API ЮKassa. Направьте запись DNS A
   (и AAAA, только если настроен IPv6) своего тестового имени на этот сервер.
   Выпустите сертификат доверенного УЦ для этого имени, например через ACME
   DNS-01 с TXT-записью, указанной клиентом ACME. В отдельном защищённом
   каталоге разместите полную цепочку `fullchain.pem` и ключ `privkey.pem`.
   Монтируются готовые файлы, включая содержимое целей симлинков.
2. Из корня проверяемой версии проекта выполните `umask 077` и скопируйте
   `.env.yookassa.example` в новый приватный файл вне репозитория.
   Задайте переменной оболочки `STAND_ENV_FILE` абсолютный путь к нему.
   `STAND_HOST` — DNS-имя без схемы, `STAND_TLS_DIR` — абсолютный путь
   к каталогу сертификата, `STAND_TESTER_CIDR` — внешний адрес тестировщика
   с маской (например /32 для одного IPv4). Весь магазин доступен с этого
   адреса. Точный маршрут webhook принимает публичный POST.
3. Создайте уникальный UUID для `STAND_DB_MARKER` (`uuidgen`), отдельные
   пароли для администратора PostgreSQL и роли приложения, JWT-секрет из
   32 случайных байт в hex и Laravel APP_KEY в формате `base64:` с 32
   случайными байтами. Используйте менеджер секретов. В `STAND_SHOP_ID` и
   `STAND_SHOP_KEY` внесите реквизиты выделенного тестового магазина
   (`test_`). Шаблон содержит только имена полей.
4. После согласования запуска проверьте Docker context и убедитесь, что
   указанный проект и том `pizza-yookassa-acceptance_acceptance_db` ещё не
   используются. Выполните на выделенном сервере:

   ```sh
   stand() { docker compose -p pizza-yookassa-acceptance --env-file "${STAND_ENV_FILE:?}" -f docker-compose.yookassa.yml "$@"; }
   stand config --quiet
   stand build
   stand up -d --wait postgres
   stand run --rm php php artisan migrate --force
   stand run --rm php php artisan db:seed --class=CatalogSeeder --force
   stand up -d php nginx
   stand exec -T nginx nginx -t
   stand exec -T postgres psql -U postgres -d pizza_yookassa -c 'SELECT current_database(), pg_get_userbyid(datdba), shobj_description(oid, $$pg_database$$) FROM pg_database WHERE datname=current_database()'
   ```

   Инициализация на пустом томе создаёт роль `checkout_app` и устанавливает
   комментарий `pizza-yookassa-test:<UUID>`. PHP и Worker подключаются этой
   ролью к `pizza_yookassa`. Войдите тестовым покупателем по HTTPS и проверьте
   у `GET /api/orders/checkout-options` значения `online_payment_available=true`,
   `manual_checkout_available=false`. Для этого сценария используются товары
   без изображений, почтовые отправки и генерация файлов отчётов не требуются.
5. В личном кабинете выделенного тестового магазина откройте «Интеграция →
   HTTP-уведомления». Укажите `https://<STAND_HOST>/api/webhooks/yookassa`,
   заменив имя фактическим. Включите события `payment.succeeded`,
   `payment.canceled`, `payment.waiting_for_capture`. Оставьте Scheduler
   выключенным до завершения первого опыта, чтобы однозначно установить
   причину смены статуса. Обработчик проверяет статус через авторизованный GET
   к ЮKassa и сверяет магазин, внешний ID, UUID попытки, локальные ID, сумму,
   валюту и тестовый признак. Поля исходного POST не подтверждают оплату.
   [Проверка подлинности уведомлений ЮKassa](https://yookassa.ru/developers/using-api/webhooks)

**Два независимых результата приёмки**

- Webhook. Создайте заказ через SPA, убедитесь, что до оплаты статус
  `pending`, и оплатите тестовой картой. Для успеха без 3-D Secure подходит
  `5555 5555 5555 4444`, для отказа по недостатку средств —
  `5555 5555 5555 4600`. Введите будущий срок и тестовый CVC на странице
  оплаты. Зафиксируйте время, локальные ID, статус в кабинете, входящий POST
  с адреса ЮKassa и HTTP 200 (`stand logs nginx`), событие
  `Verified YooKassa notification applied.` для той же попытки
  (`stand logs php`) и единственные `succeeded`, `paid_at` в БД.
  Сверьте источник по актуальному списку IP ЮKassa. Отдельный GET по
  `stand exec -T php php artisan payments:reconcile ID` должен вернуть
  `succeeded` с прежним `paid_at`. В отчёт переносите только время,
  ID и статусы. [Тестовые карты и сценарии](https://yookassa.ru/developers/payment-acceptance/testing-and-going-live/testing#test-bank-card)
- Синхронизация. Временно отключите подписки в том же тестовом магазине.
  Оформите и оплатите **другой** заказ. До старта Scheduler проверьте пару
  `pending` в БД и `succeeded` в кабинете, отсутствие POST для опыта.
  Выполните `stand up -d report-scheduler`, `stand exec -T report-scheduler php artisan schedule:list`,
  `stand top report-scheduler` и `stand logs --since 10m report-scheduler`.
  Дождитесь минуты отбора и обработки `SyncYooKassaPayment`. Зафиксируйте
  `last_synced_at`, переход в `succeeded`, единственный `paid_at` и отсутствие
  входящего POST в этом интервале. Возобновите подписки. Локальная подмена
  ответа провайдера не подтверждает ни один из этих двух внешних результатов.
- Отказ и повтор. Для отдельного заказа с подтверждённым `canceled`
  повторите оплату из карточки заказа. Повтор одного запроса retry должен
  вернуть ту же замену. Сохраняются прежняя попытка, один заказ и максимум
  одна активная попытка. Для неизвестного результата используйте раздел
  ручной сверки ниже.

**Очистка оператором.** Сначала удалите подписки URL в тестовом магазине,
сохраните обезличенные результаты, сверьте Docker context, `stand ps -a` и
`docker volume inspect --format '{{index .Labels "com.docker.compose.project"}}' pizza-yookassa-acceptance_acceptance_db`.
Продолжайте только при метке `pizza-yookassa-acceptance` и согласованном
удалении данных этого прогона. Выполните `stand down --volumes`. Удалите
выделенные DNS-записи и отзовите ключ тестового магазина по завершении
использования. Удаление тома не изменяет историю в кабинете провайдера.

## Сверка зависших тестовых платежей ЮKassa

Команда сверки доступна в режиме `YOOKASSA_MODE=test` в изолированном
локальном окружении, в PHPUnit и на демосайте с явно включённым допуском.
Деморежим доступен зарегистрированным покупателям. Контур сверки принимает
только тестовые платежи.

Для локальной оплаты используйте отдельную PostgreSQL-базу и отдельную роль.
Владелец тестовой базы устанавливает комментарий
`COMMENT ON DATABASE "<имя тестовой БД>" IS 'pizza-yookassa-test:<UUID>'`.
Передайте тот же UUID в `YOOKASSA_TEST_DATABASE_MARKER` вместе с явным
`YOOKASSA_ISOLATED_TEST_ENVIRONMENT=true`. Проверяется комментарий реально
подключённой базы на соединении записи. Проверка требует одного соединения
для чтения и записи. Метка подтверждает разрешение владельца БД. При
клонировании базы проверьте комментарий и доступы до включения платежей.
В рабочей БД такую метку устанавливать нельзя.

### Как найти попытку

Используйте интерфейс администрирования или чтение базы через учётную запись
только для чтения. По номеру заказа подставьте параметр `:order_id` в запрос
и выберите конкретную строку `payments.id`. Один заказ может иметь несколько
попыток. Сверьте сумму, валюту и внешний идентификатор с обращением.

```sql
SELECT p.id, p.order_id, p.status, p.test, p.amount, p.currency,
       p.provider_payment_id, p.created_at, p.first_submitted_at,
       p.submission_locked_until, p.last_synced_at, p.next_sync_at,
       p.sync_queued_at, p.sync_stopped_at, p.sync_stop_reason, p.sync_stop_error, p.absence_confirmation,
       o.status AS order_status, o.paid_at
FROM payments p
JOIN orders o ON o.id = p.order_id
WHERE p.order_id = :order_id AND o.requires_online_payment
ORDER BY p.id;
```

- `pending` с пустым `first_submitted_at` означает, что запись о начале отправки
  отсутствует. Через 24 часа и 2 минуты от создания планировщик закрывает
  доказанно неотправленную попытку или оставляет `missing_first_submitted_at`
  для ручной сверки. Активная блокировка отправки откладывает проверку.
- `pending` с заполненным `sync_stopped_at` требует ручной сверки.
  `retries_exhausted` означает исчерпание попыток фоновой задачи, а
  `sync_stop_error` содержит безопасный код ошибки или тип исключения.
  `polling_window_elapsed` означает окончание семидневного окна опроса.
  `candidate_missing`, `multiple_candidates`, `search_incomplete`,
  `provider_state_unverified` и `insufficient_attempt_data` указывают,
  почему автоматическая проверка не смогла продолжить работу.
  У остановок, записанных до добавления диагностики, причина может быть
  пустой. Если журнал сохранился, ищите событие
  `YooKassa payment needs manual review.` по `payment_id`.
- Если `pending` долго остаётся в очереди или `next_sync_at` давно прошло,
  проверьте состояние Scheduler и Worker по инструкции ниже.

Изменения `orders.status`, `payments.status` или `paid_at` через SQL обходят
проверку ответа провайдера, блокировки и единое обновление заказа и платежа.
Используйте подтверждённый снимок провайдера через штатную сверку. Сохраняйте
в инциденте номер попытки, номер заказа, наблюдаемые статусы и коды ошибок.
Тело запроса, URL подтверждения и данные доступа для этого не нужны.

### Как запустить сверку

Из запущенного локального Compose-окружения, подставив локальный `payments.id`:

```bash
stand exec -T php php artisan payments:reconcile <payment_id>
```

На демосайте используйте `docker compose exec -T php` с параметрами текущего
релиза вместо `stand exec -T php`.

При известном внешнем ID команда делает GET платежа. При неизвестном
использует ограниченный поиск по времени первой отправки после окончания
окна поиска. Совпадение требует UUID попытки и обоих локальных ID. Даже для
единственного кандидата команда повторно проверяет ответ отдельного GET,
включая сумму, валюту, тестовый режим и магазин. Команда использует только
GET-запросы. Признак остановки сохраняется после сверки.

| Результат | Действие |
| --- | --- |
| `succeeded` | Проверьте подтверждённую тестовую оплату в админке. Исполнение тестового заказа заблокировано. Повтор сверки сохраняет исходный `paid_at`. Если оплаченный заказ отменён, передайте ответственному за платежи для решения по заказу и возврату. |
| `pending` | Платёж пока ожидает завершения. Сюда входит `waiting_for_capture`. Проверьте статус в кабинете тестового магазина и повторите сверку после изменения состояния. Для остановленной попытки фоновый опрос остаётся остановленным. Если ожидание продолжается или нужна обработка захвата, эскалируйте ответственному за платежи. |
| `canceled` | Зафиксируйте отмену попытки. Если заказ ещё доступен к оплате, покупатель может использовать штатный повтор оплаты для отменённой попытки. Команда сверки платёж не создаёт. |
| `provider_payment_not_found` | Проверьте магазин и внешний ID в кабинете. Для поиска по списку используется отдельный результат candidate_missing. Передайте инцидент ответственному за платежи, если списание возможно или данные расходятся. |
| `manual_review_required: candidate_missing` | В ограниченном окне нет однозначного соответствия. Попытка остаётся pending, резерв сохраняется. Запросите подтверждение у провайдера. |
| `closed_absent` | Подтверждение сохранено, попытка и заказ закрыты. Позиции сохранены и доступны для нового заказа. |
| `closed_unsubmitted` | Сохранено локальное подтверждение, что отправка не начиналась. Попытка и заказ закрыты, позиции остаются в корзине. |
| `manual_review_required: submission_unverified` | Локальных доказательств недостаточно. Попытка и резерв остаются для ручной сверки. |
| `manual_review_required: multiple_candidates` или `search_incomplete` | Поиск не доказал единственность. Передайте инцидент ответственному за платежи с идентификаторами кандидатов из кабинета и номером локальной попытки. |
| `manual_review_required: missing_first_submitted_at` или `insufficient_attempt_data` | Сверьте локальные данные. При отсутствии отметки отправки используйте `--close-unsubmitted`, если есть положительное локальное доказательство. Известный ID без времени отправки допускает GET, но проверка состояния завершится `provider_state_unverified`. |
| `manual_review_required: provider_state_unverified` | Сверка не прошла обязательные проверки или статус провайдера расходится с терминальным локальным статусом. Состояние платежа и заказа требует расследования. |
| `manual_review_required: deferred` | Дождитесь окончания активной отправки или, для неизвестного ID, окна в 24 часа и 2 минуты от начала первой отправки. Затем повторите команду. |
| `manual_review_required: test_environment_required` | Проверьте, что выбрано разрешённое тестовое окружение. |
| `provider_error: <код>` или `database_error` | При временном сбое повторите сверку после восстановления. Ошибку конфигурации, повторяющийся отказ, некорректный ответ или ошибку базы передайте разработчику. |
| `local_payment_not_found` или `invalid_payment_id` | Уточните локальный целочисленный ID тестовой попытки онлайн-заказа и окружение. |

Для закрытия попытки без внешнего ID получите от поддержки тестового магазина
подтверждение, что **платёж с этим ключом идемпотентности не создавался**.
Укажите магазину UUID попытки и интервал отправки. Пустой список, скриншот
или отсутствие webhook сами по себе недостаточны. После истечения 24 ч 2 мин
оператор с консольным доступом выполняет следующую команду, подставляя ID
попытки и идентификатор подтверждения поддержки (до 80 ASCII-символов):

```sh
stand exec -T php php artisan payments:reconcile "$PAYMENT_ID" --confirmed-absent="$PROVIDER_CASE_ID"
```

Команда заново проверяет привязку к магазину и тело исходного запроса,
перечитывает страницы списка и под блокировками повторно проверяет состояния.
При `closed_absent` заказ переходит в `cancelled`, попытка в `canceled`,
номер подтверждения сохраняется в `payments.absence_confirmation`. Корзина
освобождается с сохранением позиций. Оформление продолжается новым заказом.
Повтор команды идемпотентен. При конфликте с поздним GET-подтверждённым
успехом сверяйте журнал `YooKassa state conflicts with a terminal local payment.`
и кабинет, передайте случай ответственному за платежи до новых списаний.
Откат миграции к схеме, требующей внешний ID у каждой закрытой попытки,
будет остановлен PostgreSQL при наличии таких записей.

После истечения окна поиска `payments:sync` закрывает доказанно неотправленные
попытки, включая ранее остановленные с причиной `missing_first_submitted_at`.
При `first_submitted_at IS NULL` оператор также может выполнить
`php artisan payments:reconcile <payment_id> --close-unsubmitted`. Команда
проверяет под блокировкой явный признак `submission_started=false`, состояние
неоплаченного тестового заказа и попытки, отсутствие внешнего ID, отметки
отправки, аренды и другой активной или успешной попытки. Значение `false`
записывается при подготовке. Перед POST приложение в одной транзакции
записывает `true`, время начала отправки и аренду. Отправка, пришедшая после
закрытия, увидит отменённую попытку. Команда сохраняет основание
`local_unsubmitted` и освобождает корзину без удаления позиций. Повтор безопасен.
Старые записи с `submission_started IS NULL`, истёкшая аренда и отсутствие
webhook не доказывают, что отправка не начиналась. Оставляйте такие попытки
для ручной сверки.

Код выхода 0 соответствует `succeeded`, `pending`, `canceled`, `closed_absent`
и `closed_unsubmitted`. Код 2
означает некорректный ID, код 1 — остальные результаты, требующие действий.

Для старых платежей без корректного `metadata.attempt_id` в ЮKassa совпадение
по числовым ID, сумме или времени не разрешает привязку. Сохраните записи
как есть и передайте инцидент ответственному за платежи для сверки по данным
кабинета и разработки решения. Не выставляйте `first_submitted_at` задним
числом и не подставляйте внешний ID через SQL.

### Проверка Scheduler и Worker без записи данных

С теми же параметрами Compose, которые использует текущий релиз, проверьте
`docker compose ps report-scheduler` и последние журналы
`docker compose logs --tail 100 report-scheduler`. Healthcheck проверяет PID 1
`scheduler.php` и наличие дочернего `queue:work --queue=payments`.
Проверьте расписание командой
`docker compose exec -T report-scheduler php /var/www/app/artisan schedule:list`.
В базе через учётную запись только для чтения сравните длину и возраст
имеющейся очереди `jobs` с `queue = 'payments'` и проверьте число записей
`failed_jobs` по той же очереди. Существующий backlog и повторяющиеся ошибки
требуют эскалации. При пустой очереди эти проверки подтверждают наличие
процессов и расписания. Проверку выполнения реальной задачи можно провести
только на уже поступивших задачах. Для диагностики не запускайте
`schedule:run`, `payments:sync`, дополнительный воркер или `queue:retry`.

### Восстановление после остановки Worker

На изолированном стенде после устранения причины остановки восстановите
штатный процесс из раздела тестовой оплаты README. Job, зарезервированная
в момент аварии, снова доступна через `database.retry_after` (по умолчанию
90 секунд от резерва). Тайм-аут job составляет 55 секунд, а блокировка
сверки попытки длится 75 секунд. Следите за обработкой одной существующей
задачи и изменениями `last_synced_at` и `sync_queued_at`. Если job потеряна,
планировщик может перевыдать резерв через 24 часа, при наличии места в очереди.
Job со старым резервом пропускает сверку. Для срочной сверки отдельной
попытки используйте `payments:reconcile` после окончания активной отправки.
Если GET подтверждает только `pending`, оставьте попытку для дальнейшей
сверки. Для остановок по неоднозначному поиску используйте таблицу решений
выше. Ручное изменение резервов и массовый `queue:retry` для этого не нужны.

## Приёмка платежей после deployment

Для `anyapizza.ru` используется общая БД с логической изоляцией. Подготовьте
аккаунт покупателя для проверки и настройте закрытые параметры релиза:

- Сохраните `APP_ENV=production` и `APP_DEBUG=false`.
- Укажите `YOOKASSA_MODE=test` и `YOOKASSA_DEMO_TEST_CHECKOUT=true`.
  После применения онлайн-оплата доступна зарегистрированным покупателям.
- Задайте `APP_URL` и `YOOKASSA_PUBLIC_BASE_URL` равными
  `https://anyapizza.ru`. Задайте `YOOKASSA_RETURN_URL` на том же origin.
- Передайте `YOOKASSA_SHOP_ID` и `YOOKASSA_SECRET_KEY` одного тестового магазина.
  Настройте в нём HTTP-уведомления на
  `https://anyapizza.ru/api/webhooks/yookassa` для `payment.succeeded`,
  `payment.canceled` и `payment.waiting_for_capture`.

Перед включением деморежима сделайте из PHP-окружения один авторизованный GET
`/v3/payments?limit=1` к официальному API. Сохраните только HTTP-статус и
безопасный код ошибки. При `401 invalid_credentials` остановите приёмку и
проверьте пару реквизитов в кабинете тестового магазина. При `200` примените
настройки по процедуре ниже.

### Применение настроек деморежима к работающему релизу

До начала приёмки согласуйте порядок включения и отключения допуска.
Меняйте `shared/runtime.env` в согласованное окно до начала операции.
Compose читает этот файл при создании контейнеров `php` и
`report-scheduler`. Стартовый скрипт собирает кэш Laravel из окружения новых
контейнеров. Изменение файла, перезапуск существующего контейнера и
пересборка кэша внутри него оставляют прежнее окружение контейнера.

Штатный способ применить настройки — новый релиз, который пересоздаёт оба
сервиса. Координатор пропускает повтор уже применённого релиза. Отдельной
штатной команды координатора для применения только `runtime.env` нет.
Если требуется применить настройки в рамках текущего релиза, согласуйте
отдельную эксплуатационную операцию по пересозданию обоих сервисов с
Compose-файлами, образами текущего релиза и обновлённым `runtime.env`.
До нового релиза или такой операции действует прежняя конфигурация.

После применения проверьте эффективный режим в PHP и `report-scheduler`
по шагу 2 ниже. Войдите в SPA обычным аккаунтом и проверьте
`GET /api/orders/checkout-options`. При действующих настройках оба флага
`manual_checkout_available` и `online_payment_available` равны `true`.
При расхождении остановите приёмку.

### Проверки после применения конфигурации

Выполните с параметрами Compose **текущего production-релиза**. После деплоя
сверьте SHA и pipeline нового релиза. После отдельно согласованного
пересоздания сервисов сверяйте SHA и pipeline текущего релиза.

1. В выводе `sh docker/release/release.sh status "$STATE_DIRECTORY"`
   сверьте SHA, pipeline, состояние `idle` и успешный release receipt.
   Команда `docker compose exec -T php php /var/www/app/artisan migrate:status`
   должна показать `2026_12_06_000000_add_payment_submission_evidence` как выполненную.
2. Из PHP-контейнера выведите только эффективное окружение приложения, режим
   и признаки наличия настроек. Повторите запрос для
   `report-scheduler`, заменив имя сервиса в команде. Ожидайте `demo_checkout_enabled=true`
   и `test_reconciliation_allowed=true` только при включённом деморежиме.
   Доступность обоих способов проверьте отдельным входом в SPA.

   ```sh
   docker compose exec -T -w /var/www/app php php <<'PHP'
   <?php
   require 'vendor/autoload.php';
   $app = require 'bootstrap/app.php';
   $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
   $mode = config('yookassa.mode');
   $result = [
       'production_environment' => $app->environment('production'),
       'mode' => in_array($mode, ['disabled', 'test', 'live'], true) ? $mode : 'unknown',
       'demo_checkout_enabled' => App\Modules\Order\Domain\TestPaymentEnvironment::usesDemoCheckout(),
       'test_reconciliation_allowed' => $mode === 'test'
           && App\Modules\Order\Domain\TestPaymentEnvironment::allowsReconciliation(),
   ];
   foreach (['shop_id', 'secret_key', 'public_base_url', 'return_url', 'api_base_url',
       'timeout', 'connect_timeout', 'test_database_marker', 'isolated_test_environment'] as $key) {
       $value = config('yookassa.' . $key);
       $result[$key . '_configured'] = $value !== null && $value !== '';
   }
   echo json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
   PHP
   ```
3. Выполните GET с проверкой TLS и без вывода тела. Ожидается `405`,
   а заголовок `Allow` должен содержать `POST`. Это проверка публичного
   маршрута. Подтверждение доставки берите из уже поступивших POST.

   ```sh
   curl -sS --max-time 10 -o /dev/null -D - \
     https://anyapizza.ru/api/webhooks/yookassa | awk 'tolower($0) ~ /^(http\/|allow:)/'
   ```
4. Для Scheduler сопоставьте `schedule:list` с меткой фактического запуска
   `payments:sync` за полную наблюдаемую минуту в журнале `report-scheduler`.
   В режиме `disabled` ожидается пропуск по условию. Деморежим в `test`
   сверяет существующие попытки.
5. Для Worker проверьте наличие дочернего процесса очереди `payments` и
   по существующей безопасной тестовой job сопоставьте начало и завершение,
   уменьшение очереди и итог сверки. При пустой очереди или при
   заблокированной тестовой сверке отметьте обработку платежа как
   неподтверждённую. Для отдельного доказательства сверки оплатите другой
   тестовый заказ с временно отключённой доставкой в кабинете тестового
   магазина. Подтвердите `succeeded`, `paid` и изменение `last_synced_at`
   без входящего POST, затем восстановите доставку.
6. Из read-only подключения выполните агрегаты ниже. Сравните два
   наблюдения и отдельно проверьте старые резервы и рост `failed_jobs`.

   ```sql
   SELECT count(*) AS queued,
          count(reserved_at) AS reserved,
          to_timestamp(min(created_at)) AS oldest_job,
          to_timestamp(min(reserved_at)) AS oldest_reservation
   FROM jobs WHERE queue = 'payments';
   SELECT count(*) AS failed, max(failed_at) AS last_failure
   FROM failed_jobs WHERE queue = 'payments';
   ```
7. Для повторной доставки используйте только уже имеющиеся записи
   HTTPS-прокси и кабинета тестового магазина. Сверьте несколько входящих
   POST и ответы `200` для одного события. По конкретному заказу сравните
   `paid_at`, число `succeeded`, количество попыток и внешний ID с ранее
   сохранённым наблюдением через запрос из раздела «Как найти попытку».
   При отсутствии исторических данных оставьте проверку открытой.
8. Просматривайте отфильтрованные события по времени, HTTP-статусу, имени
   команды или job и коду ошибки. Поля `Authorization`, cookies, JWT,
   credentials, тела платежей, URL подтверждения, `jobs.payload`,
   `failed_jobs.payload` и `failed_jobs.exception` исключите из выгрузок.
9. Снимите распределение зависших попыток. Для конкретной строки используйте
   read-only запрос по номеру заказа из раздела сверки.

   ```sql
   SELECT p.sync_stop_reason, count(*) AS attempts,
          count(*) FILTER (WHERE p.first_submitted_at IS NULL) AS missing_submission_timestamp,
          count(*) FILTER (WHERE p.sync_queued_at <= now() - interval '24 hours') AS stale_reservations,
          min(p.created_at) AS oldest_attempt
   FROM payments p JOIN orders o ON o.id = p.order_id
   WHERE p.status = 'pending' AND p.test AND o.test_order
   GROUP BY p.sync_stop_reason ORDER BY p.sync_stop_reason;
   ```

Для успешного браузерного сценария войдите обычным аккаунтом, выберите
тестовую оплату, оплатите тестовой картой и вернитесь на сайт.
По локальным ID сопоставьте внешний POST, ответ `200`, событие
`Verified YooKassa notification applied.` и итоговые `succeeded`, `paid`
и `paid_at`. Отдельно проверьте заказ без онлайн-оплаты обычным аккаунтом
и один повтор после отменённой попытки. Исполнение тестового заказа должно
быть запрещено, а позиции тестовых заказов отсутствовать в отчётах.

Перед завершением приёмки сверьте открытые попытки и резервы корзин, пока
действует деморежим. Ссылки на оплату, уже выданные провайдером, могут ещё
действовать. После сверки примените `YOOKASSA_MODE=disabled` и
`YOOKASSA_DEMO_TEST_CHECKOUT=false` тем же порядком. Проверьте эффективный
режим в обоих сервисах и обычное оформление в SPA.

### Отдельный сквозной тест на изолированном стенде

После явного запуска оператором используйте отдельную БД, тестовый аккаунт
и тестовый магазин из [инструкции README](../../README.md#тестовая-оплата-через-юkassa-этап-13).
Оформите заказ и оплатите успешной тестовой картой. Сверьте возврат в SPA,
исходящий GET, входящий webhook и состояния `succeeded` / `paid`.
Повторите доставку того же события на стенде и проверьте один успешный платёж,
неизменившиеся UUID попытки и `paid_at`. Попытка перевести заказ в сборку
должна быть отклонена. В отдельном заказе пройдите отказ или отмену платежа,
затем повторите оплату. Должны сохраниться тот же заказ, отменённая попытка
и ровно одна новая попытка. Отдельно проверьте обработку существующей задачи
Worker по GET, когда webhook для выбранной попытки ещё отсутствует.
