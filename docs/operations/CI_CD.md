# CI/CD Julia Vit CRM

## Проверки PR

`CI / PHP 8.4 / MySQL 8.0` запускается для PR в `main` и при push в ветки. После первого успешного прогона включите этот check в ruleset ветки `main`. Раннер использует PHP 8.4, Composer 2, зависимости из `composer.lock` и MySQL 8.0.46. Ключ кэша Composer включает хеш lock-файла. CI проверяет workflows и Shell, валидирует Composer, проверяет PHP, загрузку CodeIgniter и конфигурацию `App`.

Календарь, финансы и HTTP выполняются в трёх схемах с отдельным случайным пользователем и случайным паролем. На сервисе MySQL задан глобальный пояс `+05:00`, приложение должно получить `+00:00` с обоими поддерживаемыми написаниями драйвера. Тесты покрывают миграции с нуля, DST, финансовые транзакции, гонку списаний, HTTP-авторизацию и изоляцию данных учащихся. При ошибке доступен очищенный лог `crm-ci-diagnostics` на семь дней.

Полный аудит обновлений, восстановления и ограниченных прав `TRIGGER` выполняется отдельно через `tests/audit/run.sh` на изолированной MySQL. Подготовьте ZIP версий v0.8 и v0.9 из проверенных исходников и синтетические записи из тестового набора. Храните эти архивы вне репозитория и передайте их путями согласно [инструкции аудита](V0.9_AUDIT.md). Для CI всегда используйте синтетические данные.

## Настройка выпуска

В Settings → Environments создайте отдельные окружения `staging` и `production`. Для каждого разрешите только `main`, включите Required reviewers, Prevent self-review и запретите административный обход. Workflow сверяет правила выбранного окружения и подтверждение независимого reviewer для этого же окружения. Если правило недоступно на тарифе приватного репозитория или API его не возвращает, выбранная цель остаётся заблокированной. [Правила GitHub Environments](https://docs.github.com/actions/deployment/targeting-different-environments/managing-environments-for-deployment)

| Область | Staging | Production |
|---|---|---|
| Repository variable | `CRM_STAGING_DEPLOY_ARMED` | `CRM_DEPLOY_ARMED` |
| Environment variables | `CRM_STAGING_SSH_HOST`, `CRM_STAGING_SSH_USER`, `CRM_STAGING_SSH_PORT` | `CRM_SSH_HOST`, `CRM_SSH_USER`, `CRM_SSH_PORT` |
| Environment secrets | `CRM_STAGING_SSH_KEY`, `CRM_STAGING_SSH_KNOWN_HOSTS` | `CRM_SSH_KEY`, `CRM_SSH_KNOWN_HOSTS` |

Используйте разные SSH-учётные записи и ключи. Known hosts каждого окружения сверяйте по доверенному каналу. Порт по умолчанию 22. Переменная выбранной цели должна иметь значение `yes` после её отдельной настройки. Для проверки staging достаточно настроить только staging-переменную. Workflow не подставляет production-значения при отсутствии staging-секретов.

После подготовки staging по [инструкции Sprinthost](SPRINTHOST_DEPLOYMENT.md) выберите `Actions → Deploy Sprinthost → Run workflow`, ветку `main`, цель `staging`, полный SHA успешного push CI и режим `dry-run`. После проверки dry-run запросите независимое подтверждение нового запуска для `release`. После сбоя запустите новый dispatch для нового подтверждения. Список фактических проверок приведён в [отчёте staging](STAGING_TEST_REPORT.md).

- Провал CI до smoke-тестов виден в логе соответствующего шага. При провале smoke скачайте очищенный артефакт.
- Ошибка `Get an environment` означает, что workflow не может подтвердить настройку защиты. Проверьте Environment, план и доступ API.
- При отказе SSH проверьте пользователя, порт и отпечаток ключа хоста по доверенному каналу.
- При несовпадении базы или схемы остановите выпуск и проверьте локально `.env`, `backup.cnf` и историю миграций.
