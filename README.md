# Codex Runtime Core

`codex-runtime` — это ядро рантайма для Codex-ботов, работающее через `Router`.

## Что делает репозиторий

- забирает входящие события из `Router`
- ставит runtime-задачи в очереди и обрабатывает их
- запускает `codex` или `claude` (см. [PROVIDERS.md](./PROVIDERS.md))
- хранит состояние рантайма на локальном диске
- поднимает и удерживает фоновые воркеры

## Зона ответственности

Ядро отвечает за:

- чтение входящих событий из `Router`
- обработку `manager-queue`
- запуск `codex`
- связь `runtime_session_id -> codex_session_id`
- команды управления вроде `/stop`, `/reset`, `/session`, `/model`, `/provider`, `/login`, `/kill`
- выпуск отложенных задач в `manager-queue`
- исходящие семантические payload'ы для границы с транспортом

## Требования

- Linux
- PHP 8.1 или новее
- PHP-расширение `curl`
- `composer`
- `codex.bin` или `claude.bin` в `PATH` — как минимум для `provider.default` (см. [PROVIDERS.md](./PROVIDERS.md#доступность-провайдера))
- `logger` в `PATH`
- доступный экземпляр `Router`
- валидный `Router` core token

## Быстрая установка

```bash
git clone <repo-url>
cd Core
composer install
mkdir -p ~/.codex-users-core
cp config/config.example.php ~/.codex-users-core/config.php
php bin/run-core.php
```

## Bundled skills

`Core` может хранить project-scoped skill source внутри `skills/`.

При старте `bin/run-core.php` должен:

- определить runtime `CODEX_HOME`
- проверить bundled skills из проекта
- скопировать их в `<CODEX_HOME>/skills/`, если skill отсутствует или содержимое отличается

Source of truth для таких skills находится внутри дерева проекта, а runtime-копия считается производной.

## Обязательная настройка

По умолчанию `php bin/run-core.php` ищет конфиг в:

```text
~/.codex-users-core/config.php
```

Если нужно, путь к конфигу можно передать первым аргументом.

Для запуска Core в конфиге нужно задать:

- `router.base_url`
- `router.core_token`
- `codex.cwd`, если `codex` должен запускаться из другого каталога

`codex.bin` по умолчанию равен `codex`, а `manager_queue.max_workers` — `1`.

## Авторизация провайдеров без консоли

Авторизация выполняется отдельно для каждого провайдера и только в private chat:

- для Router ingress тип чата читается только из канонического
  `command.meta.chat_type`, куда `CoreEventSource` без изменения помещает
  `meta` входящего события, созданные transport gateway;

- `/login` сначала проверяет наличие `codex.bin` и `claude.bin` в `PATH`, затем показывает статус обоих провайдеров и команды авторизации;
- `/login codex` сначала проверяет `codex.bin` в `PATH`, затем выполняет `codex login status`; для неавторизованного Codex запускается `codex login --device-auth` без runtime session variables;
- URL и one-time code Codex отправляются в private chat; после подтверждения в браузере Core ожидает завершения CLI;
- `/login claude` сначала проверяет `claude.bin` в `PATH`, затем выполняет `claude auth status --json`; для неавторизованного Claude запускается `claude auth login --claudeai` без runtime session variables;
- OAuth URL Claude отправляется в private chat с кнопкой `Отмена`; следующее обычное текстовое сообщение в этом private chat считается OAuth code и не передаётся агенту;
- при получении code ожидание завершается до проверки авторизации; при ошибке новый flow запускается повторной командой `/login claude`;
- кнопка `Отмена` завершает OAuth-процесс без видимой пользователю команды;
- признак ожидания хранится в shared runtime state, а сам Claude OAuth process — в памяти `control_watcher`; после его рестарта продолжить старый flow нельзя;
- новый flow не запускается, если провайдер уже авторизован;
- отсутствие бинарника, некорректный вывод CLI, ненулевой exit code и истечение timeout сообщаются явно; другой провайдер не подставляется;
- `codex.device_auth_timeout_seconds` и `claude.oauth_timeout_seconds` по умолчанию равны `930`;
- credentials хранятся только в локальных каталогах CLI Linux-пользователя Core; Router и Transport их не получают.

## Подключение 1С

- `/1c` работает только в private chat и не принимает аргументов.
- Для Router ingress private chat определяется по
  `command.meta.chat_type=private`.
- Core вызывает `POST /api/v1/core/transport-enrollment-code` с пустым JSON
  object и возвращает пользователю одноразовый код и время его действия.
- Код предназначен для ввода в настройках расширения «Гоша ИИ». Он не является
  transport token и не хранится в Core.
- Ошибка Router сообщается пользователю явно; команда не передаётся агенту.

## Подключение MCP provider

- `/mcp` работает только в private chat и не принимает аргументов.
- Core вызывает `POST /api/v1/core/provider-enrollment-code` с пустым JSON
  object и возвращает пользователю одноразовый код и время его действия.
- Код вводится в настройках standalone MCP provider (например, расширения
  Chrome). Он не является provider token и не хранится в Core.
- Ошибка Router сообщается пользователю явно; команда не передаётся агенту.

Голосовые функции и отправка файлов опциональны. Их параметры не
блокируют запуск Core:

- `transcription.api_key` и `transcription.model` нужны для расшифровки входящего голоса;
- `speech.model`, `voice_response.default_voice` и
  `voice_response.allowed_voices` нужны для голосовых ответов;
- `file_exchange.base_url` и `file_exchange.token` нужны для
  `send_document`, `send_image` и голосовых ответов.

При обращении к ненастроенной функции Core не должен падать:
входящий пользователь получает понятное сообщение, а MCP tool возвращает
агенту ошибку с перечнем недостающих параметров.

`storage.root` менять не обязательно. По умолчанию он равен:

```text
~/.codex-users-core/var
```

Шаблон конфига лежит в [config/config.example.php](./config/config.example.php).

При старте `bin/run-core.php` сам:

- проверяет наличие и читаемость конфига
- валидирует обязательные `router.base_url` и `router.core_token`
- проверяет PHP-зависимости и нужные команды в `PATH`
- создает локальную runtime-структуру каталогов под `storage.root`

Shim-команды из `bin/shims` берут `storage.root` из того же конфига.
`bin/starter.sh` явно добавляет `--dangerously-bypass-approvals-and-sandbox` к каждому `codex exec`; этот контракт не зависит от конфига Codex.

Shim `timeout` принимает штатный GNU-duration и команду. Длительность
должна быть больше нуля и не больше 30 секунд. Допустимы суффиксы
`s`, `m`, `h` и `d`; дробное значение разрешено. Значение без суффикса
считается секундами. Невалидная или большая длительность отклоняется до
постановки задачи в `exec-queue`; молчаливого обрезания нет. Опции GNU `timeout`
через shim не поддерживаются.

## Запуск

В foreground:

```bash
php bin/run-core.php
```

Пример unit-файла для `systemd`:

- [systemd/codex-runtime-core.service](./systemd/codex-runtime-core.service)

## Smoke-проверки

```bash
php smoke/minimal-config-surface.php
php smoke/runtime-storage-layout.php
php smoke/doctor-ready-config.php
```

## Runtime layout

- очереди, логи, state и pid-файлы живут под `storage.root`
- `storage.root` по умолчанию — `~/.codex-users-core/var`
- состояние ядра лежит в `var/state`
- lock-файлы и pid-файлы воркеров лежат в `var/run`
- очереди ядра:
  - `manager-queue`
  - `control-queue`
  - `scheduled-queue`

## Managed-процессы

`start --name <name> -- <command...>` запускает процесс с уникальным
маркером владения и сохраняет маркер рядом с PID/PGID. PGID
сохраняется только после того, как `setsid` создал группу с PGID, равным
PID запущенного launcher-процесса. Унаследованная группа вызывающего Core-
процесса не считается managed-группой.

`stop <name>` посылает сигнал только если маркер в окружении живого процесса
точно совпадает с сохранённым. Отсутствующий или несовпадающий маркер —
ошибка; PID/PGID в этом случае не сигналируется. Если маркер PID совпал,
но сохранённый PGID не совпадает с текущим PGID процесса, `stop` сигналирует
только проверенному PID и не трогает чужую группу.

### Слоты manager worker

Число одновременно запущенных `manager_worker` ограничивается параметром
`manager_queue.max_workers` с дефолтом `1`. Каждый экземпляр до чтения очереди
должен атомарно занять один из файловых слотов
`<storage.root>/run/manager-worker-slot-<N>.lock`. Слот удерживается открытым
file lock на протяжении всей жизни worker и автоматически освобождается при
завершении процесса. Дескриптор slot-lock закрывается при `exec`, поэтому
запущенные worker-ом `codex` и tool-процессы не наследуют владение слотом.

Если свободного слота нет, новый экземпляр не читает и не изменяет очередь и
завершается штатно. В runtime-log фиксируются события `Manager worker slot
acquired`, `Manager worker capacity reached` и `Manager worker slot released`
с номером слота, PID и настроенным пределом. При `max_workers = 1` сохраняется
последовательная обработка одним manager worker; это начальный безопасный режим
для проверки новой модели ограничения.

После извлечения события из очереди worker запускает новый экземпляр
`manager_worker` до начала длительной обработки. Новый экземпляр самостоятельно
пытается занять слот: при наличии свободного слота он становится дежурным, при
достигнутом `max_workers` сразу завершается. Общий PID-файл для manager workers
не используется; основной supervisor определяет наличие manager worker по
занятым slot-lock.

Manager queue остаётся файловой. Перед переносом события из `new` в `running`
worker обязан захватить отдельный lock его `runtime_session_id`. Занятая сессия
пропускается без ошибки, поэтому другой worker может взять следующее доступное
событие другой сессии. Перенос `new -> running` является конкурентной попыткой:
если файл уже забрал другой worker, поиск продолжается без ошибки обработки.

Получив сессию, worker удерживает её lock и после первого события забирает все
следующие доступные события той же сессии в порядке приоритета и времени. Только
после опустошения очереди этой сессии lock освобождается.

Связь `runtime_session_id -> codex_session_id` изменяется только транзакционно
под lock manager-state. Активные процессы Codex регистрируются отдельным файлом
на каждый `runtime_session_id`; `/stop` читает и сигналирует только процесс
сессии, из которой пришла команда.

## Команда `/kill`

Аварийный перезапуск ядра из чата, без входа на сервер.

- `/kill` (допустим суффикс `@botname`, лишний текст после команды запрещён: `/kill now` — обычное сообщение агенту не становится, а отклоняется ответом `kind=system` `Команда /kill не принимает аргументов.`).
- Core отправляет `kind=system`: `Ядро завершается по /kill. systemd перезапустит его через несколько секунд.`, затем посылает `SIGKILL` главному процессу из его pid-файла (`background.bot_pid_file`, по умолчанию `<storage.root>/run/core-main.pid` — тот же, что пишет `MainProcessGuard`).
- `SIGKILL` выбран намеренно: unit `codex-core@.service` имеет `Restart=on-failure`, а завершение по `SIGTERM` systemd считает штатным и не перезапускает. При остановке главного процесса systemd (`KillMode=control-group`) завершает и все дочерние процессы ядра, включая запущенные `codex`/`claude`.
- Права root не нужны: главный процесс принадлежит тому же пользователю.
- Отсутствующий или нечисловой pid-файл, неживой процесс или ошибка `posix_kill` — ответ `kind=system` `Не удалось завершить ядро: <причина>.`; ядро продолжает работу.
- Перед `SIGKILL` Core атомарно записывает `<storage.root>/state/kill-notice.json`: `{"runtime_session_id": "<сессия, где был /kill>", "requested_at": <unix time>}`.
- При старте `ControlWatcher`, если этот файл есть, Core отправляет в ту же сессию `kind=system`: `Ядро снова доступно после /kill (перезапуск занял N с).` и удаляет файл. Некорректный файл — запись `ERROR` в лог и удаление файла без сообщения.
- Без systemd (ручной запуск) ядро после `/kill` не перезапускается; уведомление придёт при следующем ручном запуске.

## Граница исходящих сообщений

Ядро может выпускать только такие outbound payload'ы:

- `final`
- `commentary`
- `transcript`
- `heartbeat`
- `status`
- `warning`
- `system`
- `document`
- `voice`

Как именно они рендерятся и доставляются, решает внешний transport-слой.

Контракт режимов `text`/`voice`, текстовых предохранителей, Luna-классификации
и `kind=voice` определён в [VOICE_RESPONSES.md](./VOICE_RESPONSES.md).

## Контроль лимитов Codex

Core читает ChatGPT-лимиты через JSON-RPC метод `account/rateLimits/read`
процесса `codex app-server`.

- transport-команда `/limits` не передаётся в manager queue; Core отвечает
  outbound-сообщением `kind=system` с остатком 5-часового и недельного окон и
  временем их сброса;
- ответы transport-команд `/reset` и `/session` также отправляются как
  `kind=system`;
- остаток окна вычисляется как `100 - usedPercent`;
- каждое окно отображается моноширинной полосой из 20 символов: `█` показывает
  оставшуюся долю, `░` — использованную; количество заполненных сегментов
  округляется до ближайших 5 процентов;
- название окна, полоса с процентом и время сброса выводятся отдельными строками;
- разные окна и тариф разделяются пустыми строками;
- время сброса показывается относительно текущего времени как
  `Сброс через <интервал>`; для наступившего времени выводится `Сброс сейчас`;
- только после каждого отправленного Core outbound-сообщения `kind=final` Core заново
  читает лимиты;
- после `kind=system`, включая `/limits`, Core лимиты повторно не проверяет и
  `kind=warning` не отправляет;
- если остаток 5-часового окна строго меньше
  `limits.primary_remaining_warning_percent` (по умолчанию `5`) или остаток недельного окна строго
  меньше `limits.secondary_remaining_warning_percent` (по умолчанию `1`), Core отправляет следом
  отдельное outbound-сообщение `kind=warning`;
- отсутствующее окно не участвует в проверке соответствующего порога;
- ошибка запуска `codex app-server`, ошибка JSON-RPC, преждевременное завершение
  процесса или некорректная структура ответа считаются ошибкой операции и не
  маскируются;

## Выбор модели

Раздел описывает провайдер `codex`. Модели провайдера `claude` и команда
`/provider` описаны в [PROVIDERS.md](./PROVIDERS.md).

`codex.model` в конфиге Core задаёт модель по умолчанию. Если параметр
отсутствует или пуст, Core использует `gpt-5.6-sol` и не считает это ошибкой
конфигурации. Core передаёт эффективную модель в каждый вызов `codex exec`
через `--model`.

- `/model` без аргумента показывает эффективную модель текущей
  runtime-сессии и список моделей из `codex debug models --bundled`;
- каждая модель в списке выводится как копируемая inline-code команда
  `` `/model <slug>` ``;
- строка для конфиговой или резервной default-модели дополнительно
  помечается текстом ` (default)` за закрывающим обратным апострофом;
- `/model <slug>` проверяет `slug` по текущему списку Codex и сохраняет
  override только для текущего `runtime_session_id`;
- override применяется со следующего turn, в том числе при `codex exec resume`;
- если override нет, используется `codex.model`, а при его отсутствии — `gpt-5.6-sol`;
- Core не изменяет `config.toml` Codex;
- ошибка запуска `codex debug models --bundled`, некорректный JSON или
  пустой список моделей считаются ошибкой операции.

Состояние override хранится отдельно от mapping `runtime_session_id -> codex_session_id`
в `session_models[runtime_session_id]`. `/reset` не удаляет model override.

Минимальная конфигурация:

```php
'codex' => [
    'model' => 'gpt-5.6-sol',
],
'limits' => [
    // 'primary_remaining_warning_percent' => 5,
    // 'secondary_remaining_warning_percent' => 1,
],
```

### Локальные MCP tools

Core подключает к каждому `codex exec` локальный STDIO MCP-сервер `bin/mcp-server.php`.
Сервер публикует tools:

```text
get_core_environment()
send_document(path: string, caption?: string)
send_image(path: string, caption?: string)
set_response_delivery(mode: "text"|"voice", scope: "once"|"persistent")
```

- `get_core_environment` — read-only источник истины о конкретном запущенном
  Core и правилах работы агента внутри него;
- описание `get_core_environment`, которое агент получает уже в `tools/list`,
  обязано начинаться с самостоятельного краткого описания среды: агент работает
  внутри однопользовательского Core, сообщения приходят через внешний transport
  по единому протоколу, конкретный канал и исходная форма сообщения неизвестны,
  а попадание команды в штатный shim, очередь или фон является ожидаемым
  выполнением, а не неожиданной ошибкой;
- описание tool обязано требовать вызов `get_core_environment` перед ответом или
  действием, зависящим от устройства runtime, shim-команд, фоновых исполнителей,
  scheduler, managed-процессов, файловой доставки или возможностей установки;
- `get_core_environment` не принимает аргументов и возвращает одновременно
  человекочитаемый текст и `structuredContent`;
- ответ `get_core_environment` строится при каждом вызове по фактическому config,
  environment и state текущего Core и содержит:
  - тип runtime и transport-neutral границу;
  - эффективного и доступных провайдеров текущей runtime-сессии;
  - рабочий каталог, домашний каталог, корень Core, `storage.root` и runtime-log;
  - доступность файловой доставки, транскрибации и голосовых ответов без выдачи
    секретов и значений токенов;
  - фактически установленные shim-команды и точный контракт каждой из них;
  - правила фонового `codex exec`, `schedule`, `start`, `stop`, `timeout` и
    запрещённого `sleep`;
  - правило доставки локальных файлов через MCP tools;
- Core не предоставляет отдельный in-process API субагентов. В Codex-сессии с
  установленными `CODEX_SID` и `RUNTIME_SID` команда `codex exec ...` через shim
  ставит отдельного фонового Codex-исполнителя в очередь, немедленно возвращает
  job id, а готовый результат позже возвращается в исходную runtime-сессию.
  `codex exec resume <текущий CODEX_SID> ...` запрещён. Если `CODEX_SID` нет,
  shim проксирует вызов настоящему `codex` синхронно и не называет его фоновой
  задачей;
- `schedule --when '<datetime or +7 days>' '<prompt>'` создаёт одноразовую
  отложенную задачу текущей runtime-сессии; результат приходит в неё после
  выполнения;
- `start --name <name> [--cwd <dir>] [--pid-file <file>] -- <command...>`
  запускает долгоживущий managed-процесс, а `stop <name>` останавливает только
  процесс с подтверждённым marker владения. Эти команды не предназначены для
  управления самим Core;
- `timeout <duration> <command...>` принимает длительность больше нуля и не
  больше 30 секунд; `sleep` всегда отклоняется и направляет агента к `schedule`;
- постановка shim-команды в очередь или фон с сообщением о job id считается
  завершённым штатным запуском. Агент не должен повторять тот же запуск,
  подменять его другим бинарником или вручную перехватывать выполнение;
- server-level `instructions` обязано в первых предложениях сообщать тот же
  базовый контракт среды и требовать `get_core_environment` для
  environment-dependent работы;
- пользователь не имеет доступа к локальной файловой системе компьютера агента;
- локальный путь или Markdown-ссылка на локальный файл не передаёт файл пользователю и не может заменять вызов tool;
- `send_document` обязателен для передачи пользователю любого локального файла, кроме изображений JPEG, PNG и WEBP;
- `send_image` обязателен для передачи пользователю локальных JPEG, PNG и WEBP;
- `set_response_delivery` переключает текстовый и голосовой режим ответа: `scope=once` действует только для текущего финального ответа, `scope=persistent` — для текущего и последующих ответов;
- описание каждого tool описывает только его собственное назначение.
- `path` — абсолютный путь к читаемому regular file.
- `caption` — необязательная подпись.
- runtime-session берётся только из `RUNTIME_SID`; tool не принимает адресата.
- файл загружается в `file_exchange.base_url` с Bearer-токеном `file_exchange.token`.
- после загрузки Core отправляет в Router `kind=document`, пустой или равный `caption` текст и ровно одно attachment.
- attachment содержит `file_id`, `url`, `name`, `mime` и `size_bytes` из фактического файла/ответа файлообменника.
- любая ошибка проверки, загрузки или Router delivery завершает tool ошибкой.
- `send_image` принимает только JPEG, PNG и WEBP размером не больше 10 МБ.
- после загрузки `send_image` отправляет в Router `kind=image` с тем же форматом attachment.

### MCP tools транспорта

Перед чтением MCP-запросов STDIO-сервер прогревает список tools транспорта
для текущего `RUNTIME_SID`. Ключ кэша — точное значение `RUNTIME_SID`: Router
гарантирует отдельный runtime session для каждого binding/opaque. Кэш общий для
последовательных MCP-процессов. TTL задаётся `transport_tools.cache_ttl_seconds`,
по умолчанию 600 секунд. Пустой корректный список также кэшируется.

При cache miss один MCP-процесс захватывает session lock, повторно проверяет кэш,
заранее регистрирует ожидание и отправляет через Router:

```json
{"runtime_session_id":"...","kind":"tool","text":"","attachments":[],"meta":{"type":"list","request_id":"..."}}
```

Остальные MCP-процессы этой session не создают дублирующий `list`, а ждут
освобождения lock и читают заполненный кэш. Таймаут ответа на `list` задаётся
`transport_tools.list_timeout_seconds`, по умолчанию 5 секунд. Таймаут, невалидный
ответ или коллизия с локальным tool журналируются, не кэшируются и дают
только локальные tools.

`meta.tools` — массив MCP `Tool`. Каждый tool обязан иметь непустые строковые
`name`, строковый `description` и object `inputSchema`; остальные MCP-поля сохраняются
непрозрачно и без переименования. `tools/list` возвращает сначала локальные, затем
транспортные tools. Любая коллизия имени отклоняет весь транспортный список.
Для `inputSchema.type=object` Core гарантирует, что пустой или отсутствующий `properties`
будет выдан MCP-клиенту как JSON object `{}`, а не array `[]`. Нормализация повторяется
после чтения кэша, так как PHP associative JSON decode не различает `{}` и `[]`.

Вызов известного транспортного tool отправляет:

```json
{"runtime_session_id":"...","kind":"tool","text":"","attachments":[],"meta":{"type":"call","request_id":"...","name":"tool_name","arguments":{}}}
```

Пустые MCP `params.arguments` всегда передаются транспорту как JSON object `{}`. JSON array `[]`
на этой границе недопустим: по контракту MCP `arguments` — object.

Таймаут ответа задаётся `transport_tools.call_timeout_seconds`, по умолчанию 50 секунд.
`meta.result` — полный MCP `CallToolResult` без обёртки. `meta.error` со строковыми
`code`, `message` и необязательным `data` возвращается как `CallToolResult`: `isError=true`,
а полный JSON объекта error помещается в текстовый `content`. Неизвестное имя
отклоняется локально и не отправляется Router.

Входящий `kind=tool` никогда не становится manager event и не запускает turn. Core
сопоставляет ответ по `runtime_session_id + request_id`. Неизвестные, чужие, поздние,
дублированные и некорректные ответы журналируются, отбрасываются и не блокируют
ingress cursor. Протухшие ожидания удаляются.

Core не задаёт Codex `startup_timeout_sec` и `tool_timeout_sec`. Codex запускает MCP-сервер
без `enabled_tools`, с `default_tools_approval_mode="approve"` и без per-tool approval settings.

Для `ManagerWorker` это значит следующее:

- `user_message`, `scheduled_prompt` и `background_result` во время `codex->run(...)` стримят промежуточные чанки как outbound `commentary`
- после завершения каждого такого turn финальный текст уходит отдельным outbound `final`
- для `background_result` отличается только prompt-builder и текст fallback-ответа при пустом результате
- после успешного распознавания каждого входящего `voice` объединённый текст распознавания сначала уходит отдельным outbound `transcript`, а затем тот же текст вместе с непустой подписью передаётся в `codex` как пользовательское сообщение
- transport сам решает, как представить `transcript`; исходное голосовое сообщение повторно не прикладывается

### MCP tools provider'ов

Provider — standalone MCP-источник tools tenant'а, зарегистрированный в Router
(см. Router `CONTRACT.md`, «Tool Provider»). Его tools доступны каждой runtime
session Core.

- При старте STDIO-сервер, после прогрева tools транспорта, один раз вызывает
  `GET /api/v1/core/providers`. Кэша нет: список отражает online provider'ов на
  момент старта MCP-сервера.
- Каждый tool provider'а публикуется под именем `<provider name>__<tool name>`;
  остальные поля tool не меняются, кроме нормализации пустого `properties`
  (как для tools транспорта).
- `tools/list` возвращает локальные, затем транспортные, затем tools
  provider'ов в порядке ответа Router.
- Если имя tool provider'а совпадает с локальным, транспортным или ранее
  добавленным tool, весь список этого provider'а отбрасывается и журналируется;
  остальные списки не затрагиваются.
- Ошибка или таймаут `GET /api/v1/core/providers` журналируется и даёт список
  без tools provider'ов. Таймаут — `provider_tools.list_timeout_seconds`,
  по умолчанию 5 секунд.

Вызов tool provider'а:

- Core регистрирует ожидание в `TransportToolStore` по `RUNTIME_SID` и новому
  `request_id`, затем вызывает `POST /api/v1/core/provider-call` с
  `runtime_session_id`, `provider_id`, `request_id`, исходным `name`, `arguments`
  (всегда JSON object) и `timeout_seconds = provider_tools.call_timeout_seconds`
  (по умолчанию 60).
- Ответ приходит ingress event'ом `kind=tool` и принимается тем же
  `TransportToolStore::acceptResponse`, что и ответы транспорта.
- `409 reason=provider_offline` от Router немедленно возвращает
  `CallToolResult` с `isError=true` и error `{"code":"provider_offline",...}`.
- Любая другая ошибка Router — `isError=true` с `code=provider_call_failed`.
- Отсутствие ответа до `call_timeout_seconds` — `isError=true` с
  `code=provider_timeout`.
- `meta.result` и `meta.error` превращаются в `CallToolResult` так же, как для
  tools транспорта.

## Входящие вложения

`CoreEventSource` преобразует событие Router во внутреннее событие Core со
следующим корневым контрактом:

```json
{
  "router_event_id": 501,
  "type": "user_message",
  "priority": 50,
  "session_id": "...",
  "text": "...",
  "kind": "message",
  "attachments": [],
  "meta": {}
}
```

- `router_event_id` содержит исходный `event_id` Router;
- `session_id` содержит исходный `runtime_session_id` Router;
- `kind`, `attachments` и `meta` переносятся из события Router без изменения
  структуры;
- `meta` не содержит служебные поля Core, вложенные `router_meta` или
  `ingress_meta`;
- `source`, `source_instance_id` и `router_kind` во внутреннем событии
  отсутствуют;
- `session_id`, `kind` и `attachments` читаются только из корня события, без
  fallback на `meta`.

HTTP-клиент границы с Router ограничивает установление соединения
`router.connect_timeout_seconds` (по умолчанию 15) и полный запрос
`router.request_timeout_seconds` (по умолчанию 40). Оба значения — положительные
числа секунд, дробные допустимы. Таймаут соединения не может быть больше
таймаута запроса. Таймаут запроса обязан быть строго больше
`router.core_events_wait_seconds`, чтобы не обрывать исправный long poll;
нарушение любого из правил — ошибка конфигурации при создании клиента.
Пауза перед повтором после недоступности Router задаётся
`router.retry_unavailable_after_seconds` (по умолчанию 15).

Если входящее событие `user_message` содержит непустой корневой
`attachments`, `Core` должен скачать вложения локально и передать их в `codex`
как часть пользовательского prompt.

Формат такой:

```text
Вот файл(ы):
- <информация о вложении 1>
- <информация о вложении 2>

<исходный текст пользователя>
```

Каждое не-voice вложение обязано содержать канонический URL `https://files.ioannidis.ru/<file_id>`.
Core скачивает его до запуска `codex` через `https://files.ioannidis.ru/<file_id>?download=1` с HTTP-заголовком `Referer: https://files.ioannidis.ru/` и сохраняет в `<storage.root>/attachments/<runtime_session_id>/`.
Имя каталога обязано точно совпадать с `runtime_session_id`, полученным от Router. Идентификаторы с символами вне `[A-Za-z0-9._-]` отклоняются.
Имя файла строится из `file_id` и безопасного варианта `attachment.name`, чтобы одноимённые файлы разных вложений не перезаписывали друг друга.
В prompt первым полем вложения передаётся `local_path` к читаемой локальной копии. Исходный `url` при наличии `local_path` в prompt не передаётся, чтобы Codex не воспринимал локальный путь и ссылку как два разных файла. Поля `type`, `name`, `mime`, `size_bytes`, `source`, `expires_at` сохраняются как дополнительная информация.
Локальная копия не удаляется после turn и остаётся доступной последующим сообщениям того же диалога.
Невалидный URL или ошибка скачивания явно завершают обработку события ошибкой; fallback на исходный URL запрещён.

Если `attachments` пустой, prompt должен остаться обычным пользовательским текстом без служебного блока.
Если `attachments` непустой, входящее событие считается валидным даже при пустом `text`.

## Транскрибация аудио

Транскрибация — ответственность `Core`, а не transport-слоя.

Для входящего `user_message` транскрибируются только вложения с точным `type=voice`.
Вложения с `type=audio` и любым другим типом не передаются в transcriber и продолжают обрабатываться общим attachment prompt.

Каждое voice-вложение обязано содержать канонический URL `https://files.ioannidis.ru/<file_id>`.
Core скачивает файл только через `https://files.ioannidis.ru/<file_id>?download=1` с HTTP-заголовком `Referer: https://files.ioannidis.ru/`, сохраняет его во временный файл с расширением из `attachment.name`, передаёт локальный путь в `AudioTranscriberInterface` и удаляет временный файл после успешной транскрибации или ошибки.
Невалидный URL, ошибка скачивания или ошибка транскрибации явно завершают обработку события ошибкой; fallback на исходный URL или игнорирование voice-вложения запрещены.
Перед переводом такого события в `failed` Core отправляет в его runtime-session текст: `Не удалось расшифровать голосовое сообщение. Проверьте transcription.api_key и повторите отправку.`
Текст внутренней ошибки и API key пользователю не передаются.

Транскрипции нескольких voice-вложений объединяются в исходном порядке через пустую строку.
Если исходный `text`/caption непустой, он добавляется после транскрипций через пустую строку без потери содержимого.
Voice-вложения после транскрибации не включаются в общий attachment prompt; остальные вложения форматируются существующим `AttachmentPromptFormatter` перед полученным текстом.

`AudioTranscriberInterface::transcribe(string $file_path): string` принимает путь к локальному читаемому аудиофайлу и возвращает непустую строку распознанного текста.
Нечитаемый файл, ошибка API, невалидный ответ или пустая транскрипция должны явно завершаться ошибкой.

Реализация `GptAudioTranscriber` вызывает `POST /v1/audio/transcriptions` как `multipart/form-data` с полями `file` и `model`.
Настройки берутся из персонального конфига однопользовательского `Core`:

```php
'transcription' => [
    'api_key' => '',
    'model' => 'gpt-transcribe',
],
```

Ключ не передаётся в `Router`, transport или runtime-события.

## Границы проекта

- краткое описание проекта: [PROJECT.md](./PROJECT.md)
