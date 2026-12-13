# std-tables-transfer — перенос таблиц БД между окружениями

- **Namespace:** `std\tablesTransfer`
- **Путь:** `modules/std-tables-transfer`
- **Тип:** master
- **Зависимости:** `mysqldump`/`mysql`, `ssh`, опц. `docker`; `std-files-transfer` (перенос дампа); `std\log`; ядро (`app()->getEnvConfig`); `Carbon`.

## Назначение

Перенос выбранных **таблиц MySQL** из одного окружения (source) в другое (target): дамп на источнике → перенос файла → импорт на цели → очистка. Обычно вызывается вручную/через командный центр (категории «Телепортаторы»).

## Узел `main` (`-/controllers/main.php`)

### `__create()`

Аналогично `std-files-transfer`: принимает `direction` (`"source target"`) либо `source`/`target`; проверяет, что обе заданы и **не совпадают**; при ошибке — лог `std/tables_transfer` + `lock()`.

### `run()`

Параметры: `tables` (список таблиц), опц. `source_database`/`target_database` (имя соединения из `mysql/connections`, по умолчанию `default`).

Конвейер (для обеих сторон учитывается `docker/use`, `app/root`, `docker/services/php/root`, `env/user@env/host`):

1. **Дамп (source):** `mkdir -p` каталога дампа → `mysqldump --single-transaction --skip-lock-tables -h.. -u.. -p.. <db> <tables>`:
   - если source удалённый — дамп пишется через `wrapper` (docker exec и/или ssh);
   - если локальный — `mysqldump ... | tail +2 > <file>` (обход ошибки `Unknown command "-"`).
2. **Перенос файла:** `\std\filesTransfer~:run` (`source`, `target`, `paths = [<dump file>]`) — `rsync`/ssh (см. [std-files-transfer](../std-files-transfer/README.md)).
3. **Импорт (target):** `mkdir -p` → `mysql -h.. -u.. -p.. <db> < <file>` (при удалённой цели — через docker/ssh).
4. **Очистка:** `rm <file>` на источнике и на цели.

Путь дампа: `tmp/<nodeId>/<db>/<md5(tables)>.sql`. Обёртки: `wrapDocker()` (`docker exec -i <app>_php ...`), `wrapSsh()` (`ssh user@host '<cmd>'`).

Возвращает:
```php
['source'=>..., 'target'=>..., 'tables'=>[...],
 'duration'=>'N s', 'start_datetime'=>..., 'end_datetime'=>...]
```

Все команды логируются (`logs/std/tables_transfer`).

## Использование

- Командой: `['\std\tablesTransfer main:run', ['source'=>'td3:local','target'=>'td3:prod','tables'=>['table1','table2']]]`.
- В UI — из командного центра (категории «Телепортаторы», направления `local → prod/crm/dev/...`), где `direction` задаёт пару окружений.

## Роль в телепортаторе (планируется)

`std-tables-transfer` — движок переноса «набора таблиц». В будущем его будет вызывать **универсальный телепортатор** (см. [`ROADMAP.md`](../../app/ROADMAP.md)): набор таблиц + список окружений, доступных для записи (источник — любой) + коллбэки до/после (метод контроллера или `#handler`).

## Замечания и предосторожности

- **Выполняет shell-команды** и импорт в БД — это destructive-операция для целевых таблиц. Запускать осознанно; пароли прокидываются в командную строку (`-p<pass>` из `mysql/connections`) — учитывай видимость в `ps`/логах.
- Требует наличия `mysqldump`/`mysql` (в контейнере/на хосте), `ssh` и настроенных окружений в конфиге.
- `mysqldump`/`mysql` вызываются с `--skip-ssl`: клиент MariaDB 11.4+ по умолчанию включает SSL с проверкой сертификата, а у БД в docker сертификат самоподписанный (`Certificate verification failure: The certificate is NOT trusted`). Если сервер требует шифрование — флаг нужно убрать/заменить на `--ssl-verify-server-cert=0`.
- Коды возврата команд логируются (`exit code N`); при пустом дампе срабатывает `test -s` — иначе пайп с `tail` скрывал провал `mysqldump`.
- Метод `getAppRoot(\ewma\remoteCall\Remote ...)` ссылается на `\std\tablesTransfer~remote:getAppRoot`, которого в модуле **нет** — легаси/задел (сейчас не используется).
- Пара вспомогательных приватных методов `st`/`et` — тайминги (не задействованы в `run`).
- Нет моделей/схем/UI — только контроллер `main`.

## 0.3.2

- `--skip-ssl` для `mysqldump`/`mysql` (MariaDB client 11.4+ проверяет самоподписанный сертификат).
- Коды возврата shell-команд логируются; пустой дамп определяется через `test -s`.

## 0.3.1

- Контейнер для `docker exec` — `<app>_<env>_php` (как `${APP_NAME}_php`).
- `duration` приводится к int.
