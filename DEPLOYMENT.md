# Первый выпуск производственного дашборда

Сначала разверните **Test** на Linux с PHP-FPM 8.5 и MySQL 8. После приёмки повторите последовательность для **Production**. Команды установки рассчитаны на Debian-подобную раскладку, пользователя Nginx `www-data` и MySQL на том же сервере. Сверьте имена служб и пути пакетов на целевом дистрибутиве. Подготовьте внутренние DNS-имена, сертификаты и их CA. Test ограничьте доступом команды приёмки.

## 1. Собрать пакет

Для независимой поставки этапа 6 передайте сценарию ревизию `c29c7cf` вместо `HEAD`. Эта редакция обходится без миграции этапа 7. Порядок перехода на управление через MoonShine приведён в разделе 6.

Используйте Linux той же архитектуры, PHP CLI 8.5, Composer 2 и Node, удовлетворяющий `engines.node` из `package-lock.json`. Сборочной машине нужен доступ к источникам зависимостей и шрифтов. Третий параметр — проверенный пустой оригинал ОПиМ, который хранится отдельно от Git. Сценарий проверяет его SHA-256.

```bash
bash resources/deploy/build-release.sh HEAD ./dist /approved/ОПиМ.xlsx
```

Пакет собирается из указанного коммита, `composer.lock` и `package-lock.json`. В него входят production `vendor`, Vite, ресурсы MoonShine, локальные шрифты, геометрия карты, миграции, справочники, четыре проектных XLSX и пустой оригинал ОПиМ. Локальные книги `KPI.xlsx`, `Оборудование.xlsx`, `ДДС.xlsx` и XLS служат образцами и остаются у владельцев. Перенесите архив и файл `.sha256` по доверенному каналу. На сервере Node и сетевые обращения Composer не нужны. [Команды Composer](https://getcomposer.org/doc/03-cli.md)

## 2. Проверить сервер и разместить файлы

```bash
php8.5 -v
php8.5 -m
php-fpm8.5 -i | grep -E 'PHP Version|PDO drivers|LDAP Support|Zip|OpenSSL'
php8.5 -r 'foreach (["pdo_mysql","ldap","zip","dom","xml","mbstring","fileinfo","openssl","pcntl"] as $ext) { if (!extension_loaded($ext)) { fwrite(STDERR, "$ext missing\n"); $missing = true; } } exit((int) ($missing ?? false));'
mysql --version
nginx -V 2>&1 | grep http_perl_module
systemctl is-active php8.5-fpm nginx supervisor cron
command -v mount.cifs
```

Включите пакетный модуль `ngx_http_perl_module` в Nginx, если он динамический. Для FPM нужны `pdo_mysql`, LDAP, ZIP, DOM/XML и расширения из проверки Composer. `pcntl` требуется CLI-воркерам. Синхронизируйте системные часы и обеспечьте запас места для загрузок, временных файлов и резервных копий. [Модуль Nginx Perl](https://nginx.org/en/docs/http/ngx_http_perl_module.html) · [Настройки PHP-FPM](https://www.php.net/manual/en/install.fpm.configuration.php)

Выполняйте блок в Bash от `root`. Задайте точное имя полученного архива. Для Production выберите `account=dashboard` и `environment=production`. Для Test используйте отдельные имена из примера.

```bash
account=dashboard-test
environment=test
archive=/transfer/dashboard-REPLACE.tar.gz
base=/srv/$account
storage=$base/shared/storage

(cd "$(dirname "$archive")" && sha256sum -c "$(basename "$archive").sha256") || exit 1
groupadd --system "$account"
groupadd --system "$account-report"
useradd --system --gid "$account" --groups "$account-report" --no-create-home --shell /usr/sbin/nologin "$account"
usermod -aG "$account-report" www-data

commit=$(tar -xOzf "$archive" RELEASE-COMMIT)
[[ $commit =~ ^[a-f0-9]{40}$ ]] || exit 1
release=$base/releases/$commit
install -d -m 0755 "$base/releases" "$base/shared"
mkdir -- "$release" || exit 1
tar --no-same-owner -xzf "$archive" -C "$release" || exit 1
chmod -R go-w "$release"
install -d -m 0750 -o "$account" -g "$account" "$release/bootstrap/cache"
mv "$release/storage/app/excel-templates" "$release/excel-templates"
rmdir "$release/storage/app" "$release/storage"

install -d -m 0751 -o "$account" -g "$account" "$storage" "$storage/app" "$storage/framework"
install -d -m 0750 -o "$account" -g "$account" "$storage/logs" \
  "$storage/app/private" "$storage/app/private/tmp" \
  "$storage/framework/cache" "$storage/framework/cache/data" "$storage/framework/sessions" "$storage/framework/views"
install -d -m 0755 -o "$account" -g "$account" "$storage/app/public"
install -d -m 2770 -o "$account" -g "$account-report" "$storage/framework/report-windows"
chmod 2770 "$storage/framework/report-windows"

test ! -e "$base/shared/.env" || exit 1
install -m 0640 -o "$account" -g "$account" "$release/resources/deploy/$environment.env.example" "$base/shared/.env"
ln -sT "$base/shared/.env" "$release/.env"
ln -sT "$storage" "$release/storage"
ln -sT "$release" "$base/current"
ln -sT "$base/current/excel-templates" "$storage/app/excel-templates"
ln -sT "$storage/app/public" "$release/public/storage"
cd "$release"
PATH=/usr/bin:/bin php8.5 /usr/local/bin/composer check-platform-reqs --no-dev
```

Укажите фактический путь к Composer PHAR. У каждой среды свои БД, пользователи, `APP_KEY`, cookie, cache, storage, FPM-сокет, Cron и группы Supervisor. Внутри среды FPM, Artisan, Cron и оба воркера работают одним Unix-пользователем. Nginx входит в отдельную группу блокировок и читает публичные файлы. Держите `report-windows` на локальном файловом разделе. PHP и Perl должны брать `flock` на одном inode.

## 3. Создать чистую БД и администратора

Из административного клиента MySQL `sudo mysql` выполните блок для нужной среды. Для Production замените `dashboard_test` на `dashboard_production` во всех SQL-командах этого раздела и в примерах резервирования. Для удалённой БД укажите IP сервера приложения в учётной записи MySQL и согласуйте TLS подключения.

```sql
CREATE DATABASE dashboard_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'dashboard_test'@'127.0.0.1' IDENTIFIED BY RANDOM PASSWORD;
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES
  ON dashboard_test.* TO 'dashboard_test'@'127.0.0.1';
```

Внесите выданный пароль непосредственно в `shared/.env` с правами `0640`. Укажите фактический `APP_URL`. Оставьте загрузку прототипов, LDAP, фоновые ручные импорты и SMB выключенными. Проверьте подключение и имя схемы перед миграцией.

```bash
artisan() { sudo -u "$account" /usr/bin/php8.5 -d "sys_temp_dir=$storage/app/private/tmp" "$base/current/artisan" "$@"; }
mysql --protocol=TCP -h 127.0.0.1 -u dashboard_test -p dashboard_test -e 'SELECT DATABASE(), VERSION()'
artisan key:generate --force --no-interaction
chown root:"$account" "$base/shared/.env"
artisan migrate --force --no-interaction
artisan db:seed --class=ReleaseReferenceSeeder --force --no-interaction
artisan migrate:status --no-interaction
artisan config:cache --no-interaction
artisan view:cache --no-interaction
```

В чистой БД ожидаются 23 подразделения, 13 подразделений оборудования, 3 роли, 5 блокировочных записей реестров, 57 групп и 167 постоянных показателей KPI, 2 пустые справки ОПиМ и структура ДДС с пустыми суммами. Состав докладчиков задан в `config/meeting_reports.php`. В `users`, `moonshine_users`, `sessions`, `jobs`, `failed_jobs`, `register_import_runs`, `import_source_states`, `quality_act_records`, `ssz_rows`, `engine_register`, `attendance_history_facts`, `entry_safety_events` и `emergency_tasks` до первого входа и ввода ожидается 0 строк. Для проверки выполните `SELECT COUNT(*) FROM имя_таблицы` в целевой схеме. Миграции `2026_12_14_135128`, `2026_12_15_072544`, `2026_12_15_083414` должны иметь статус `Ran`.

```bash
artisan moonshine:user --username=release-admin --name='Администратор выпуска'
```

Введите новый пароль в скрытом запросе. Команда MoonShine в этой конфигурации создаёт локальную базовую учётную запись. В административном клиенте MySQL назначьте роль и убедитесь, что изменена одна строка. Выпустите временные DDL-права после инициализации. [Команда MoonShine](https://getmoonshine.app/en/docs/4.x/advanced/commands)

```sql
USE dashboard_test;
UPDATE moonshine_users SET moonshine_user_role_id = 1
  WHERE login = 'release-admin' AND auth_source = 'local' AND moonshine_user_role_id = 3;
SELECT ROW_COUNT();
SELECT login, auth_source, moonshine_user_role_id FROM moonshine_users WHERE login = 'release-admin';
REVOKE CREATE, ALTER, DROP, INDEX, REFERENCES ON dashboard_test.* FROM 'dashboard_test'@'127.0.0.1';
```

## 4. Включить Nginx, FPM и Cron

Подготовьте `/etc/nginx/tls/$account.crt` и `$account.key` с сертификатом для своего DNS-имени. Пример использует `domain=dashboard-test.local` для Test, а `domain=dashboard.local` для Production. Добавляйте общий конфиг Perl один раз. Обе среды используют один экземпляр модуля и отдельные каталоги блокировок.

```bash
domain=dashboard-test.local
install -d -m 0755 /etc/nginx/dashboard
install -m 0644 "$release/resources/nginx/ReportWindow.pm" /etc/nginx/dashboard/ReportWindow.pm
install -m 0644 "$release/resources/nginx/report-window.conf" /etc/nginx/conf.d/dashboard-report-window.conf
sed -e "s|dashboard\.local|$domain|g" -e "s|/srv/dashboard/|$base/|g" \
    -e "s|/run/php/dashboard.sock|/run/php/$account.sock|g" \
    -e "s|dashboard-reports.log|$account-reports.log|g" \
    -e "s|/tls/dashboard\.|/tls/$account.|g" \
    "$release/resources/nginx/dashboard.conf" > "/etc/nginx/sites-available/$account.conf"
ln -s "/etc/nginx/sites-available/$account.conf" "/etc/nginx/sites-enabled/$account.conf"

sed "s/dashboard/$account/g" "$release/resources/php-fpm/dashboard.conf" > "/etc/php/8.5/fpm/pool.d/$account.conf"
php-fpm8.5 -t
systemctl reload php8.5-fpm
nginx -t
systemctl reload nginx
sudo -u www-data test -w "$storage/framework/report-windows"
sudo -u www-data test ! -r "$storage/app/private"

for queue in imports integrations; do
  sed "s/dashboard/$account/g" "$release/resources/supervisor/dashboard-$queue.conf" > "/etc/supervisor/conf.d/$account-$queue.conf"
done
supervisorctl reread
supervisorctl update
supervisorctl status
sed "s/dashboard/$account/g" "$release/resources/cron/dashboard" > "/etc/cron.d/$account"
chmod 0644 "/etc/cron.d/$account"
artisan schedule:list --no-interaction
artisan dashboard:close-daily-reports --no-interaction
artisan dashboard:maintain-imports --no-interaction
artisan dashboard:import-source --status --no-interaction
curl --fail --cacert /approved/internal-ca.pem "https://$domain/up"
```

Запустите `bash "$release/tests/Feature/report-ingress.sh"` на Test от непривилегированного пользователя. Тест использует отдельные сокеты и каталог, обычно занимает около минуты. Nginx регистрирует `DASHBOARD_RECEIVED_AT` перед буферизацией и передаёт `DASHBOARD_REPORT_WINDOW` и `DASHBOARD_REQUEST_ID` через FastCGI. Сверьте 09:00 МСК, поздний запрос и параллельное закрытие по отдельному журналу `$account-reports.log`. Перед установкой `REPORTING_LAUNCH_DATE` внесите утверждённые рабочие и нерабочие дни, включая следующий рабочий день, через «Календарь предприятия». Назначьте подразделениям права и формы по утверждённой матрице, затем повторите сценарий сохранения и закрытия явки в Test.

## 5. Принять вход, ручные импорты и очереди

Для ДДС до обновления приложения согласуйте миграцию `2026_12_16_061457_create_cash_flow_versions_table` и резервную копию. После миграции проверьте наличие таблицы `cash_flow_versions`. Она хранит прежние состояния годового отчёта, включая финансовые суммы. Согласуйте срок хранения истории и ограничьте доступ к её резервным копиям. Откат приложения не требует удаления этой таблицы.

На стенде Test проверьте [контрольные суммы и даты ДДС](manufacturing-dashboard.md#ддс--рабочие-книги-финансовой-службы), повторную загрузку и отсутствие новой редакции при совпадении. Для исправления выберите рабочий формат и месяц. Полная замена годового шаблона допускает очистки. В поставку не включайте локальные финансовые книги и тестовые копии. Для ДДС не нужны настройки сетевых каталогов, воркеров или расписания.

1. Откройте `/admin/login` через HTTPS и войдите локальным администратором. Проверьте пустые разделы, шаблоны, CSS, шрифты и карту с отключённым интернетом. Для проверки LDAP заполните `LDAP_HOST`, `LDAP_BASE_DN`, `LDAP_USERNAME`, `LDAP_PASSWORD`, настройте доверие систем CA и выставьте `LDAP_ENABLED=true`. Для LDAPS используйте `LDAP_SSL=true`, `LDAP_TLS=false`, для StartTLS `LDAP_SSL=false`, `LDAP_TLS=true` с согласованным портом. Выполните `artisan config:cache --no-interaction` и перезагрузите FPM. Проверьте успешный вход базового пользователя, отказ с неверным паролем, назначенные права и доступность локального входа при недоступном LDAP. Для Production включите LDAP после допуска.
2. В Test с выключенными `*_IMPORT_ASYNC` загрузите согласованные контрольные книги через «Импорт данных». Проверьте повтор, ошибочную строку, журнал и доступ модератора. Для ССЗ загрузите книгу 12,9 МиБ и книгу больше 16 МиБ. Проверьте предпросмотр и публикацию Карты, синхронные Доклады и ДДС. Для остальных форм предел 8 МиБ.
3. Выполните `supervisorctl start "$account-imports"`. В Test включайте по одному `EQUIPMENT_IMPORT_ASYNC`, `KPI_IMPORT_ASYNC`, `OPIM_IMPORT_ASYNC`, `SSZ_IMPORT_ASYNC`. После каждой правки выполните `artisan config:cache --no-interaction` и `artisan queue:restart --no-interaction`. Проверьте новую попытку, завершение задания, запись журнала и отсутствие остатка в `jobs` и приватном `imports`. Параметры `imports` равны 600 с, `integrations` 120 с, `retry_after` 720 с. Оставьте `DB_QUEUE_CONNECTION` пустым, чтобы транзакция регистрации и `jobs` использовали одну БД. Для принятых воркеров переведите `autostart` в `true`, выполните `supervisorctl reread` и `supervisorctl update`, затем проверьте состояние.

## 6. Монтировать CIFS и включать SMB по одному источнику

Получите имя общей папки, каталог, точное имя книги и способ передачи готового файла у владельца. Подготовьте отдельную точку на среду и источник. Пример для оборудования Test использует `root`-файл с полями `username`, `password` и при необходимости `domain`.

```bash
mountpoint=/mnt/$account/equipment
credentials=/etc/dashboard-cifs/$account-equipment.credentials
install -d -m 0700 /etc/dashboard-cifs
install -d -m 0755 "/mnt/$account"
install -d -m 0700 "$mountpoint"
test ! -e "$credentials" || exit 1
install -m 0600 /dev/null "$credentials"
sudoedit "$credentials"
mount -t cifs //approved-fileserver/equipment-test "$mountpoint" \
  -o "ro,vers=3.1.1,nosuid,nodev,noexec,uid=$(id -u "$account"),gid=$(id -g "$account"),file_mode=0400,dir_mode=0500,credentials=$credentials"
findmnt --mountpoint "$mountpoint"
sudo -u "$account" test -r "$mountpoint/Оборудование.xlsx"
```

Для постоянного монтирования перенесите согласованную запись в `/etc/fstab` с `_netdev` и `noauto`, проверьте `mount <точка>` и предусмотрите её запуск перед стартом принятых воркеров. Повторите конфигурацию с отдельными каталогами Test и Production.

```dotenv
SMB_IMPORT_ENABLED=true
SMB_EQUIPMENT_ENABLED=true
SMB_EQUIPMENT_DIRECTORY=/mnt/dashboard-test/equipment
SMB_EQUIPMENT_FILENAME="Оборудование.xlsx"
SMB_EQUIPMENT_READY=rename
SMB_EQUIPMENT_STABLE=true
```

`rename` означает атомарное переименование полной книги. Для `marker` нужен соседний `<имя>.xlsx.ready` с SHA-256 той же версии. При `STABLE=true` первая проверка ждёт второе наблюдение через настроенный интервал. Допустимые суффиксы переменных `INTERVAL`, `YEAR` для оборудования, KPI и ОПиМ, `MODE=skip`, `MAX_BYTES` до 8 МиБ или до 16 МиБ для ССЗ. Официальное включение Production дополнительно требует `SMB_IMPORT_ALLOW_PRODUCTION=true`.

```bash
artisan config:cache --no-interaction
artisan queue:restart --no-interaction
supervisorctl start "$account-integrations:*"
artisan dashboard:import-source equipment --no-interaction
artisan dashboard:import-source equipment --status --no-interaction
```

Сверьте состояние и журнал импорта до включения `kpi`, `opim`, затем `ssz`. В Test воспроизведите повтор той же книги, обрыв и восстановление CIFS. Для остановки отключите флаг источника или общий флаг, обновите кеш и перезапустите процессы. Зарегистрированную приватную копию обрабатывает `imports`. Возобновляйте неудачную попытку через `dashboard:import-source <источник> --retry` после устранения причины. [Параметры CIFS](https://man7.org/linux/man-pages/man8/mount.cifs.8.html)

### Этап 7. Управление через MoonShine

1. Сначала примите изменение на Test. Для рабочей схемы получите отдельное согласование и сделайте резервную копию по разделу 7. В окне обновления остановите поступление новых проверок, дождитесь завершения заданий `integrations` и остановите старые воркеры этой среды. Этап 6 не распознаёт режим проверки без публикации. Не смешивайте версии HTTP и воркеров и не передавайте старой версии оставшиеся задания этапа 7.
2. Примените `2026_12_15_110757_add_automation_to_import_source_states_table` обычной командой `artisan migrate --force --no-interaction` из нового релиза. Сверьте список ожидающих миграций до запуска. Миграция добавляет два допускающих NULL поля в `import_source_states` и пустую таблицу `import_source_actions`. Перенос данных не нужен. При чистой установке этапа 7 она уже входит в общий запуск миграций.
3. Переключите код, обновите кеш конфигурации и запустите воркеры новой редакции до открытия панели. Глобальный и индивидуальный допуски SMB, отдельное разрешение Production, каталог, файл, период, режим и готовность остаются в окружении. При отсутствии оперативных настроек действуют значения этапа 6. Если источник уже разрешён, он продолжит работать. Для чистого старта оставьте флаги выключенными.
4. Администратор открывает «Импорт данных → Автоматизация». Для разрешённого источника задайте переключатель и интервал от 1 до 1440 минут, нажмите «Сохранить». Изменения читаются из БД при постановке и выполнении без перезапуска Supervisor. При отключении старые проверки теряют право зарегистрировать книгу. Уже зарегистрированные локальные попытки завершает `imports`.
5. «Проверить источник» ставит задание `integrations` без публикации. При двух наблюдениях выдержите интервал. «Обновить статусы» перечитывает БД. «Запустить импорт» запускает штатную проверку и передаёт новую готовую версию в `imports`. «Повторить неуспешный импорт» соответствует `--retry` для текущей книги. Сверьте получение копии и итог публикации по отдельности, откройте попытки и журнал. В `import_source_actions` сверяйте автора, время UTC, код источника, действие, UUID проверки или старые и новые настройки.
6. Проверьте очередь и окончательные ошибки. Ожидающие задания включают отложенные повторы, возраст считается от создания записи в `jobs`. Проверяйте Supervisor и Cron отдельно. При возврате на этап 6 сначала отключите SMB в окружении, завершите обработку очередей новой версией и остановите её воркеры. Старый код игнорирует оперативные запреты в БД. Оставьте аддитивные поля и историю на месте.

### Этап 8. Качество из MSSQL

1. На Test проверьте `2026_12_15_130348_add_mssql_quality_sync_fields` и представьте миграцию к согласованию перед применением на рабочей схеме. Она добавляет время и дату планового запуска, период попытки, исходную дату и реквизиты сопоставления позиции, хеш содержания и состояние источника. Резервируйте MySQL и приватный storage вместе. Оставьте `QUALITY_SYNC_ENABLED=false` и `QUALITY_SYNC_ALLOW_PRODUCTION=false` до разрешения владельца и приёмки.
2. Установите для PHP 8.5 CLI совместимый `pdo_sqlsrv`, unixODBC и Microsoft ODBC Driver 18 по инструкции Microsoft для дистрибутива. Проверьте драйверы под пользователем воркера. FPM обслуживает только панель и регистрирует задания в MySQL. [Поддерживаемые версии](https://learn.microsoft.com/en-us/sql/connect/php/microsoft-php-drivers-for-sql-server-support-matrix) · [Установка драйверов](https://learn.microsoft.com/en-us/sql/connect/php/installation-tutorial-linux-mac)

   ```bash
   sudo -u "$account" php8.5 --ri pdo_sqlsrv
   sudo -u "$account" php8.5 -r 'exit(in_array("sqlsrv", PDO::getAvailableDrivers(), true) ? 0 : 1);'
   odbcinst -q -d
   ```

3. После получения разрешения для Test задайте `QUALITY_DB_HOST`, `QUALITY_DB_PORT`, `QUALITY_DB_DATABASE=KSO_DBF`, `QUALITY_DB_USERNAME` и `QUALITY_DB_PASSWORD` в защищённом `.env`. Используйте отдельную учётную запись с допуском на выполнение `dbo.P_GETBRAK`. Подтвердите с DBA отсутствие побочных записей у процедуры. Сохраните `QUALITY_DB_ENCRYPT=yes` и `QUALITY_DB_TRUST_SERVER_CERTIFICATE=false`. Добавьте CA сервера в системное доверие, проверьте совпадение имени подключения с сертификатом. По умолчанию вход ограничен 5 с, запрос — 45 с, выгрузка — 10 000 позиций. [Параметры PDO_SQLSRV](https://learn.microsoft.com/en-us/sql/connect/php/connection-options)
4. Включите `QUALITY_SYNC_ENABLED=true` на Test, обновите `artisan config:cache --no-interaction` и перезапустите оба воркера. Они используют одну очередь `database` и общий приватный локальный storage этой среды. В «Импорт данных → Автоматизация → Качество — MSSQL» задайте короткий согласованный период и нажмите «Проверить подключение». Сверьте число полученных строк и отсутствие публикации в журнале. Проверьте `EXEC` с двумя включительными границами, завершающий код процедуры, чтение пустого результата и диагностику обрыва. Успешная проверка не меняет дату последней синхронизации.
5. На изолированной копии MySQL сверяйте контрольные итоги за день и календарный год по числу записей, актов и сумме `KOL`. Проверьте исходные поля группировки `V_BRAK` с DBA, повтор ключа в годовой выборке, устойчивость ключа между выгрузками, ручные совпадения, изменение ключа и позднее добавление. Подтвердите смысл `CEXV` и `OPOBN`, единицу и допустимый диапазон `KOL`, правила отсутствующих значений и дату перехода. После синхронизации повторите период и проверьте журнал, историю, дашборд, исчезнувшие ключи и сохранность исправлений. Воспроизведите отказ и повтор обеих очередей, последующее удаление приватного снимка и независимую работу SMB и закрытия явки.
6. После приёмки отдельно разрешите Production. По умолчанию плановый запуск ставится в очередь в 03:00 МСК, при занятости — при первой свободной минуте того же дня. При отключении из MoonShine незавершённая попытка теряет право публикации. Для возврата к предыдущему коду отключите источник, завершите обработку очередей текущей версией и оставьте аддитивную схему с историей на месте.

## 7. Резервирование и откат

Назначьте окно вдали от закрытия явки. Остановите поступление запросов через `artisan down --no-interaction`, согласуйте остановку Cron **этой среды**, выключите новые интеграции и дождитесь активных запросов и заданий. Проверьте очередь и журнал. Остановите включённые программы Supervisor этой среды. Снимите согласованную пару БД и storage.

```bash
umask 077
backup=/secure-backups/$account/$(date -u +%Y%m%dT%H%M%SZ)
mkdir -p "$backup"
readlink -f "$base/current" > "$backup/release-path"
mysqldump --protocol=TCP -h 127.0.0.1 -u dashboard_test -p \
  --single-transaction --no-tablespaces --set-gtid-purged=OFF dashboard_test > "$backup/database.sql"
tar -C "$base/shared" -czf "$backup/shared.tar.gz" .env storage
```

Храните копию вместе с прежним пакетом и конфигурациями служб в защищённом месте. Проверьте её в отдельной БД и каталоге с ограниченным доступом.

```bash
restore=$(mktemp -d "$base/shared/restore.XXXXXXXX")
mysql -e 'CREATE DATABASE dashboard_test_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;' || exit 1
mysql dashboard_test_restore < "$backup/database.sql" || exit 1
tar -xzf "$backup/shared.tar.gz" -C "$restore"
mysql dashboard_test_restore -e 'SELECT COUNT(*) FROM migrations; SELECT COUNT(*) FROM jobs;'
test -r "$restore/.env" && test -d "$restore/storage/app/private"
```

Для обновления заново разместите пакет, привяжите его к существующим `.env` и `storage`, временно выдайте DDL-права при необходимости и выполните миграции из нового каталога перед переключением. Для совместимого отката укажите `release=$(cat "$backup/release-path")`. Если прежний код требует прежней схемы, согласуйте потерю записей после даты копии, проверьте очередь, предоставьте пользователю среды права на восстановленную схему и пропишите её в `.env`. В том же окне переключите приватный storage на восстановленный каталог, сохранив текущее состояние отдельно. Проверьте соответствие прав, ссылки шаблонов, выключенные интеграции и статусы попыток до возобновления запросов. [MySQL mysqldump](https://dev.mysql.com/doc/refman/8.0/en/mysqldump.html)

```bash
ln -sT "$release" "$base/current.next"
mv -Tf "$base/current.next" "$base/current"
systemctl reload php8.5-fpm
artisan config:cache --no-interaction
artisan queue:restart --no-interaction
artisan up --no-interaction
```

Восстановите Cron и ранее принятые программы Supervisor. Повторите проверку HTTPS, входа, сроков явки и очереди перед возвратом внешних источников.
