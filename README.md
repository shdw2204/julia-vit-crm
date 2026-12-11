# Julia Vit CRM v0.9.1

CRM для репетитора Julia Vit. Модульный монолит на PHP 8.4, CodeIgniter 4 и MySQL 8.0. В интерфейсе используются Tailwind CSS, Alpine.js и обычный JavaScript.

В проект входят авторизация и управление аккаунтами, карточки учеников и контакты представителей, внутренние заметки, справочники, персональные подготовки и общие группы с историей участия. Календарь преподавателя доступен по адресу `/teacher/calendar`. В v0.9 добавлены ручной учёт поступлений Robokassa, распределение между подготовками, пакеты и журнал списаний.

## Учебные модули

- [Уведомления](docs/operations/NOTIFICATIONS.md) охватывают события календаря, финансов, обучения и безопасности.
- [Домашние задания](docs/operations/HOMEWORK.md) поддерживают назначение ученикам и группам, проверку и историю попыток.
- [Успеваемость](docs/operations/PROGRESS.md) включает журнал результатов, шкалы оценивания и сравнение периодов.
- [Обратная связь](docs/operations/FEEDBACK.md) включает отзывы о занятиях, рекомендации и обсуждения с историей исправлений.

- [Учебные планы](docs/operations/LEARNING_PLANS.md) поддерживают версии программ, назначения ученикам и группам, индивидуальное прохождение и сроки.

- [Аналитика](docs/operations/ANALYTICS.md) объединяет учебные и финансовые показатели в отчётах преподавателя с экспортом CSV.

## Аудит и готовность к выпуску

- [Отчёт, карта модулей и результаты](docs/audit/AUDIT_REPORT.md)
- [Матрица функционала и ограничения](docs/audit/FUNCTIONAL_MATRIX.md)
- [Блокеры и проверки staging](docs/audit/RELEASE_READINESS.md)

## Локальный запуск

1. Установите PHP 8.4 с расширениями `intl`, `mbstring`, `mysqli`, `curl` и `xml`, Composer 2 и MySQL 8.0.16 или новее. Для проверки схемы требуется `pdo_mysql`.
2. Выполните `composer install`. Готовые CSS включены в проект. Для пересборки основных стилей используйте `npm install` и `npm run build:css`. Стили календаря находятся в отдельном файле `public/assets/css/calendar.css`.
3. Скопируйте `.env.example` в `.env`. Укажите отдельную тестовую базу MySQL, URL приложения, часовой пояс календаря и параметры отправки email. Сохраните `database.default.DBDriver = MySQLi` и проверьте UTC-сессию командой `php spark crm:db-session-check`.
4. Выполните `php spark migrate:status` и `php spark migrate` на тестовой базе. Для обновления существующей базы соблюдайте порядок из раздела «Миграции и обновление» в документации календаря.
5. Создайте первый аккаунт преподавателя через `php spark crm:create-teacher`. Команда читает `CRM_TEACHER_EMAIL` и `CRM_TEACHER_PASSWORD`. Для входа нужен одноразовый код по email.
6. Для локального запуска выполните `php spark serve`. Document root веб-сервера должен указывать на `public/`, а PHP должен иметь права записи в `writable/`.

Для ежедневного продления серий настройте запуск `php spark crm:calendar-extend` по расписанию. Параметры, порядок обновления и сценарии проверок описаны в [документации календаря](docs/architecture/CALENDAR_v0.8.md).

Для ежедневной сверки финансов, разморозки и фиксации истечений настройте `php spark crm:finance-check`. При обновлении до v0.9 нужна миграция 017 с правом создания триггеров на MySQL. Подробности и порядок тестового обновления описаны в [документации финансов](docs/architecture/FINANCE_v0.9.md).

## Повторный аудит v0.9.1

Личный часовой пояс выбирается в **Настройки**. Преподаватель также настраивает единый часовой пояс дат финансового учёта. Миграция 018 сохраняет исходные зоны существующих рабочих интервалов и календарных событий.

- [Воспроизводимые проверки, миграция и часовые пояса](docs/operations/V0.9_AUDIT.md)
- [Оставшиеся проверки на хостинге](docs/operations/V0.9_HOSTING.md)
- [Диагностика MySQLi и безопасное развёртывание](docs/operations/UTC_SESSION_DEPLOYMENT.md)

## Архитектурная документация

- [Авторизация](docs/architecture/AUTH_MODULE_v0.2.md)
- [Управление аккаунтами](docs/architecture/ACCOUNT_MANAGEMENT_v0.3.md)
- [Карточки учеников](docs/architecture/STUDENT_CARDS_v0.4.md)
- [Персональные подготовки и общие группы](docs/architecture/PREPARATIONS_GROUPS_v0.6.md)
- [Календарь](docs/architecture/CALENDAR_v0.8.md)
- [Финансовый модуль](docs/architecture/FINANCE_v0.9.md)

[Владение данными и диагностика миграции 024](docs/architecture/DATA_OWNERSHIP.md)

[Системные настройки](docs/architecture/SYSTEM_SETTINGS.md) · [Журнал действий](docs/architecture/AUDIT_LOG.md) · [Приватные файлы](docs/architecture/FILE_STORAGE.md) · [Резервирование](docs/operations/BACKUP_RESTORE.md)
