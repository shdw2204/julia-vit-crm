# CI/CD Julia Vit CRM

## Проверки PR

`CI / PHP 8.4 / MySQL 8.0` запускается для PR в `main` или `codex/ci-sprinthost-release` и при push в ветки. После первого успешного прогона включите этот check в ruleset ветки `main`. Раннер использует PHP 8.4, Composer 2, зависимости из `composer.lock` и MySQL 8.0.46. Ключ кэша Composer включает хеш lock-файла. CI проверяет workflows и Shell, валидирует Composer, проверяет PHP, загрузку CodeIgniter и конфигурацию `App`.

Сценарии выполняются в изолированных синтетических схемах со случайным пользователем и паролем. На сервисе MySQL задан глобальный пояс `+05:00`, приложение должно получить `+00:00` с обоими поддерживаемыми написаниями драйвера. Тесты покрывают чистую установку и обновления заполненных схем, DST, финансовые транзакции и конкурирующие списания, авторизацию, изоляцию ролей, приглашения, подписанные тестовые оплаты, согласованное резервирование и пробное восстановление. Chromium проверяет ширину страниц на пяти размерах. При ошибке доступен очищенный лог `crm-ci-diagnostics` на семь дней.

Полный аудит обновлений, восстановления и ограниченных прав `TRIGGER` выполняется отдельно через `tests/audit/run.sh` на изолированной MySQL. Для CI всегда используйте синтетические данные.

## Важное ограничение GitHub Free

Репозиторий остаётся **private**. На GitHub Free для private-репозитория недоступны GitHub Environments, environment secrets/variables, deployment branch rules и required reviewers. Поэтому deploy workflow намеренно **не использует** `environment:`, API Environments или API approvals. Нельзя считать старые staging environment secrets действующими: перенесите значения в Repository secrets и Repository variables.

Это не полноценное независимое подтверждение вторым человеком. Вместо него используется явный ручной запуск `workflow_dispatch`, обязательная строка подтверждения `TARGET:MODE`, выключатель `CRM_STAGING_DEPLOY_ARMED=yes`, точное совпадение полного SHA с текущим `main`, успешный push CI для этого SHA и повторная проверка SHA перед SSH. Такой механизм защищает от случайного запуска, но не заменяет независимого reviewer. Production должен оставаться выключенным до отдельной настройки.

## Настройки GitHub Actions

Откройте Settings → Secrets and variables → Actions.

### Repository secrets

| Secret | Назначение |
|---|---|
| `CRM_STAGING_SSH_KEY` | Полный приватный OpenSSH-ключ staging, включая BEGIN/END |
| `CRM_STAGING_SSH_KNOWN_HOSTS` | Проверенная строка known_hosts для SSH-сервера staging |
| `CRM_SSH_KEY` | Production-ключ; не добавлять, пока production не готов |
| `CRM_SSH_KNOWN_HOSTS` | Production known_hosts; не добавлять, пока production не готов |

### Repository variables

| Variable | Значение |
|---|---|
| `CRM_STAGING_SSH_HOST` | `141.8.192.109` |
| `CRM_STAGING_SSH_PORT` | `22` |
| `CRM_STAGING_SSH_USER` | `kozer1234` |
| `CRM_STAGING_DEPLOY_ARMED` | `yes` только на время осознанной работы со staging; иначе `no` |
| `CRM_DEPLOY_ARMED` | Не создавать или оставить `no` до отдельного решения по production |
| `CRM_SSH_HOST`, `CRM_SSH_PORT`, `CRM_SSH_USER` | Не создавать до отдельной настройки production |

Секреты и переменные, ранее добавленные в Environments `staging` или `production`, на GitHub Free в private-репозитории не доступны workflow. После проверки переноса их можно удалить из Environments; сами Environments не используются.

## Ручной запуск staging

1. Убедитесь, что в Repository secrets и Repository variables присутствуют staging-значения из таблиц выше.
2. Откройте Actions → Deploy Sprinthost → Run workflow.
3. Выберите branch `main`, target `staging`, режим и полный SHA текущего `main`, для которого прошёл push CI.
4. В поле confirmation введите точное сочетание:
   - `staging:dry-run`
   - `staging:initialize-staging`
   - `staging:prepare-migration`
   - `staging:release`
5. Начинайте с `dry-run`. `initialize-staging` требует согласованного окна обслуживания и остановленных записей staging. `release` разрешён только после проверки layout, резервной копии и восстановления.
6. Workflow проверяет CI, SHA, флаг активации и подтверждение до подключения. Перед SSH SHA `main` проверяется повторно. Для нового запуска после изменения `main` нужно заново выбрать актуальный SHA и ввести подтверждение.

Для production используются отдельные repository secrets/variables и строка `production:MODE`, но не включайте `CRM_DEPLOY_ARMED=yes` и не добавляйте production credentials до отдельной проверки.

## Ограничения безопасности

Строка подтверждения — защита от случайного клика, а не независимое одобрение. Любой, кто имеет право менять workflow и запускать Actions с доступом к repository secrets, потенциально может инициировать выпуск. Защищайте доступ к репозиторию, включите 2FA и branch protection/ruleset для `main`, требуйте CI и review PR. SSH host key должен быть получен и проверен по доверенному каналу. На Sprinthost оба сайта используют один Unix-аккаунт, поэтому компрометация этого аккаунта остаётся риском для production.

- Провал CI виден в логе соответствующего шага. При провале smoke скачайте очищенный артефакт `crm-ci-diagnostics`.
- При отказе SSH проверьте пользователя, порт и отпечаток ключа хоста по доверенному каналу.
- При несовпадении базы или схемы остановите выпуск и проверьте локально `.env`, `backup.cnf` и историю миграций.
