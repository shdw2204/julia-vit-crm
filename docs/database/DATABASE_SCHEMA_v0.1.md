# DATABASE_SCHEMA.md

## CRM преподавателя --- базовая спецификация базы данных

**Версия:** 0.1\
**Статус:** проект черновой спецификации базового слоя\
**СУБД:** MySQL 8.0 / InnoDB\
**Кодировка:** utf8mb4\
**Время:** UTC\
**Приложение:** PHP 8.4 / CodeIgniter 4

## 1. Назначение

Документ описывает фундаментальные сущности CRM: аккаунты, карточки
учеников, контакты, предметы, направления, подготовки и группы. Это
спецификация для последующей реализации миграций, а не готовая миграция
CodeIgniter 4.

## 2. Общие правила

-   Все таблицы используют InnoDB и `utf8mb4`.
-   Моменты времени хранятся в UTC; календарные даты без времени --- в
    `DATE`.
-   Первичные ключи --- `BIGINT UNSIGNED`.
-   Пароли хранятся только в виде стойкого хеша.
-   Минимальная длина пароля при регистрации --- 10 символов.
-   Email подтверждается до активации аккаунта.
-   Блокировка аккаунта и архивация карточки ученика --- разные
    состояния.
-   Ученик может существовать без аккаунта.
-   Персональные данные ученика хранятся в `students`, а не дублируются
    в `users`.
-   Исторические и используемые сущности не удаляются физически.
-   Для бизнес-операций используются транзакции и сервисные проверки.
-   Денежные суммы и финансовые таблицы будут описаны в отдельном
    разделе; дробное количество занятий запрещено.

## 3. Словари состояний

`users.status`: `pending`, `active`, `rejected`, `blocked`, `archived`.

`students.status`: `active`, `archived`.

`preparations.status`: `active`, `paused`, `completed`, `archived`.

`student_groups.status`: `forming`, `active`, `paused`, `completed`,
`archived`.

`group_memberships.status`: `active`, `ended`.

Блокировка аккаунта не равна архивации. При переводе ученика между
группами старая запись членства закрывается, новая создаётся.

## 4. Таблицы

### 4.1. `users` --- аккаунты и авторизация

Назначение: аккаунты преподавателя и учеников. Персональные данные
ученика в этой таблице не дублируются.

  ----------------------------------------------------------------------------------------------------------------------
  Поле                  Тип MySQL                                                    NULL              Назначение
  --------------------- ------------------------------------------------------------ ----------------- -----------------
  `id`                  `BIGINT UNSIGNED`                                            Нет               Первичный ключ

  `email`               `VARCHAR(254)`                                               Нет               Нормализованный
                                                                                                       email

  `password_hash`       `VARCHAR(255)`                                               Нет               Хеш пароля

  `role`                `ENUM('teacher','student')`                                  Нет               Роль

  `status`              `ENUM('pending','active','rejected','blocked','archived')`   Нет               Состояние

  `email_verified_at`   `DATETIME(6)`                                                Да                Подтверждение
                                                                                                       email

  `last_login_at`       `DATETIME(6)`                                                Да                Последний вход

  `timezone`            `VARCHAR(64)`                                                Нет               IANA timezone;
                                                                                                       начальное
                                                                                                       значение
                                                                                                       `Europe/Moscow`

  `created_at`          `DATETIME(6)`                                                Нет               Создание

  `updated_at`          `DATETIME(6)`                                                Нет               Изменение

  `blocked_at`          `DATETIME(6)`                                                Да                Время блокировки

  `archived_at`         `DATETIME(6)`                                                Да                Время архивации
  ----------------------------------------------------------------------------------------------------------------------

Ограничения: `PRIMARY KEY (id)`, `UNIQUE (email)`,
`INDEX (role, status)`. Пароль проверяется на длину не менее 10 символов
до хеширования. Для преподавателя предусмотрен дополнительный код на
email; резервные коды не используются.

### 4.2. `students` --- карточки учеников

Назначение: центральная сущность CRM. Карточка может быть создана
преподавателем до регистрации ученика.

  Поле            Тип MySQL                     NULL   Назначение
  --------------- ----------------------------- ------ --------------------
  `id`            `BIGINT UNSIGNED`             Нет    Первичный ключ
  `user_id`       `BIGINT UNSIGNED`             Да     Связанный аккаунт
  `full_name`     `VARCHAR(255)`                Нет    ФИО
  `birth_date`    `DATE`                        Да     Дата рождения
  `phone`         `VARCHAR(32)`                 Да     Телефон ученика
  `status`        `ENUM('active','archived')`   Нет    Состояние карточки
  `created_by`    `BIGINT UNSIGNED`             Нет    Кто создал
  `created_at`    `DATETIME(6)`                 Нет    Создание
  `updated_at`    `DATETIME(6)`                 Нет    Изменение
  `archived_at`   `DATETIME(6)`                 Да     Архивация

Ограничения: `PRIMARY KEY (id)`, `UNIQUE (user_id)`,
`INDEX (status, full_name)`. FK `user_id → users.id` и
`created_by → users.id`, оба с `ON DELETE RESTRICT`. `user_id` допускает
`NULL`, поэтому ученик может существовать без аккаунта.

### 4.3. `student_contacts` --- родители и представители

Назначение: несколько контактных лиц и один основной представитель.

  Поле             Тип MySQL           NULL   Назначение
  ---------------- ------------------- ------ ------------------------
  `id`             `BIGINT UNSIGNED`   Нет    Первичный ключ
  `student_id`     `BIGINT UNSIGNED`   Нет    Ученик
  `full_name`      `VARCHAR(255)`      Нет    Имя контакта
  `relationship`   `VARCHAR(100)`      Да     Степень родства
  `phone`          `VARCHAR(32)`       Да     Телефон
  `email`          `VARCHAR(254)`      Да     Email
  `comment`        `VARCHAR(500)`      Да     Примечание
  `is_primary`     `BOOLEAN`           Нет    Основной представитель
  `created_at`     `DATETIME(6)`       Нет    Создание
  `updated_at`     `DATETIME(6)`       Нет    Изменение

FK `student_id → students.id`, `ON DELETE RESTRICT`; индекс
`INDEX (student_id)`. Не более одного основного контакта на ученика:
реализовать через generated column
`primary_student_id = IF(is_primary = 1, student_id, NULL)` и
`UNIQUE (primary_student_id)` либо транзакционную проверку.

### 4.4. `student_notes` --- внутренние заметки

  Поле            Тип MySQL                     NULL   Назначение
  --------------- ----------------------------- ------ ----------------
  `id`            `BIGINT UNSIGNED`             Нет    Первичный ключ
  `student_id`    `BIGINT UNSIGNED`             Нет    Ученик
  `created_by`    `BIGINT UNSIGNED`             Нет    Автор
  `title`         `VARCHAR(255)`                Да     Заголовок
  `content`       `TEXT`                        Нет    Текст
  `is_pinned`     `BOOLEAN`                     Нет    Закрепление
  `status`        `ENUM('active','archived')`   Нет    Состояние
  `created_at`    `DATETIME(6)`                 Нет    Создание
  `updated_at`    `DATETIME(6)`                 Нет    Изменение
  `archived_at`   `DATETIME(6)`                 Да     Архивация

Индексы: `INDEX (student_id, status, is_pinned, created_at)`. FK на
ученика и автора. Заметки архивируются, а не удаляются из обычного
интерфейса.

### 4.5. `student_profile_history` --- история изменений карточки

  Поле              Тип MySQL           NULL   Назначение
  ----------------- ------------------- ------ -----------------
  `id`              `BIGINT UNSIGNED`   Нет    Первичный ключ
  `student_id`      `BIGINT UNSIGNED`   Нет    Ученик
  `changed_by`      `BIGINT UNSIGNED`   Нет    Автор изменения
  `old_values`      `JSON`              Нет    Старые значения
  `new_values`      `JSON`              Нет    Новые значения
  `change_reason`   `VARCHAR(500)`      Да     Причина
  `created_at`      `DATETIME(6)`       Нет    Дата

Индексы: `INDEX (student_id, created_at)`. История неизменяема для
обычных пользователей.

### 4.6. `subjects` --- предметы

  Поле           Тип MySQL                     NULL   Назначение
  -------------- ----------------------------- ------ -------------------------
  `id`           `BIGINT UNSIGNED`             Нет    Первичный ключ
  `name`         `VARCHAR(150)`                Нет    Название
  `slug`         `VARCHAR(160)`                Нет    Системный идентификатор
  `color`        `CHAR(7)`                     Да     Цвет
  `icon`         `VARCHAR(100)`                Да     Иконка
  `sort_order`   `INT UNSIGNED`                Нет    Порядок
  `status`       `ENUM('active','archived')`   Нет    Состояние
  `created_at`   `DATETIME(6)`                 Нет    Создание
  `updated_at`   `DATETIME(6)`                 Нет    Изменение

Ограничения: `UNIQUE (slug)`, `INDEX (status, sort_order)`. Начальная
запись --- «Химия». Используемые предметы архивируются, а не удаляются.

### 4.7. `directions` --- направления подготовки

Поля: `id BIGINT UNSIGNED PK`, `name VARCHAR(100)`,
`slug VARCHAR(100) UNIQUE`, `sort_order INT UNSIGNED`,
`status ENUM('active','archived')`, `created_at DATETIME(6)`,
`updated_at DATETIME(6)`.

Начальные записи --- ЕГЭ и ОГЭ. Используемые направления архивируются, а
не удаляются.

### 4.8. `subject_direction_rules` --- разрешённые сочетания

  Поле             Тип MySQL           NULL   Назначение
  ---------------- ------------------- ------ ----------------
  `id`             `BIGINT UNSIGNED`   Нет    Первичный ключ
  `subject_id`     `BIGINT UNSIGNED`   Нет    Предмет
  `direction_id`   `BIGINT UNSIGNED`   Нет    Направление
  `is_allowed`     `BOOLEAN`           Нет    Разрешено
  `created_at`     `DATETIME(6)`       Нет    Создание
  `updated_at`     `DATETIME(6)`       Нет    Изменение

Ограничения: `UNIQUE (subject_id, direction_id)`, FK на справочники.
Изменение правила не должно автоматически нарушать уже созданные
подготовки.

### 4.9. `preparations` --- подготовки учеников

  --------------------------------------------------------------------------------------------------------
  Поле              Тип MySQL                                          NULL              Назначение
  ----------------- -------------------------------------------------- ----------------- -----------------
  `id`              `BIGINT UNSIGNED`                                  Нет               Первичный ключ

  `student_id`      `BIGINT UNSIGNED`                                  Нет               Ученик

  `subject_id`      `BIGINT UNSIGNED`                                  Нет               Предмет

  `direction_id`    `BIGINT UNSIGNED`                                  Нет               Направление

  `exam_year`       `SMALLINT UNSIGNED`                                Нет               Год экзамена

  `format`          `ENUM('individual','group')`                       Нет               Формат

  `status`          `ENUM('active','paused','completed','archived')`   Нет               Состояние

  `started_at`      `DATE`                                             Да                Начало

  `ended_at`        `DATE`                                             Да                Завершение

  `created_by`      `BIGINT UNSIGNED`                                  Нет               Автор

  `created_at`      `DATETIME(6)`                                      Нет               Создание

  `updated_at`      `DATETIME(6)`                                      Нет               Изменение

  `archived_at`     `DATETIME(6)`                                      Да                Архивация
  --------------------------------------------------------------------------------------------------------

FK на `students`, `subjects`, `directions`, `users`; индексы
`INDEX (student_id, status)` и
`INDEX (subject_id, direction_id, exam_year)`. Формат только
индивидуальный или групповой. Сочетание предмета и направления
проверяется по `subject_direction_rules`.

Для запрета дублирующих активных подготовок использовать generated
columns, которые содержат ключевые значения только при
`status='active'`, и составной UNIQUE-индекс. Точный DDL проверить на
целевой версии MySQL.

Для составной связи с членством предусмотреть `UNIQUE (id, student_id)`.

### 4.10. `student_groups` --- группы

  -------------------------------------------------------------------------------------------------------------------
  Поле               Тип MySQL                                                    NULL              Назначение
  ------------------ ------------------------------------------------------------ ----------------- -----------------
  `id`               `BIGINT UNSIGNED`                                            Нет               Первичный ключ

  `preparation_id`   `BIGINT UNSIGNED`                                            Нет               Подготовка

  `name`             `VARCHAR(150)`                                               Нет               Название

  `color`            `CHAR(7)`                                                    Да                Цвет

  `max_members`      `SMALLINT UNSIGNED`                                          Да                Максимум
                                                                                                    участников

  `status`           `ENUM('forming','active','paused','completed','archived')`   Нет               Состояние

  `created_at`       `DATETIME(6)`                                                Нет               Создание

  `updated_at`       `DATETIME(6)`                                                Нет               Изменение

  `archived_at`      `DATETIME(6)`                                                Да                Архивация
  -------------------------------------------------------------------------------------------------------------------

FK `preparation_id → preparations.id`; `INDEX (preparation_id, status)`;
`UNIQUE (id, preparation_id)` для составного FK из `group_memberships`.

### 4.11. `group_memberships` --- история участия

  Поле               Тип MySQL                  NULL   Назначение
  ------------------ -------------------------- ------ -------------------
  `id`               `BIGINT UNSIGNED`          Нет    Первичный ключ
  `group_id`         `BIGINT UNSIGNED`          Нет    Группа
  `preparation_id`   `BIGINT UNSIGNED`          Нет    Подготовка
  `student_id`       `BIGINT UNSIGNED`          Нет    Ученик
  `status`           `ENUM('active','ended')`   Нет    Состояние участия
  `joined_at`        `DATETIME(6)`              Нет    Начало
  `left_at`          `DATETIME(6)`              Да     Окончание
  `created_by`       `BIGINT UNSIGNED`          Нет    Автор
  `created_at`       `DATETIME(6)`              Нет    Создание

Составные внешние ключи: -
`(group_id, preparation_id) → student_groups(id, preparation_id)`; -
`(preparation_id, student_id) → preparations(id, student_id)`.

Индексы: `INDEX (student_id, joined_at)`, `INDEX (group_id, status)`.

Запрет двух активных членств одного ученика в разных группах одной
подготовки: generated column
`active_student_id = IF(status='active', student_id, NULL)` и
`UNIQUE (preparation_id, active_student_id)`.

При переводе ученика старая запись закрывается (`ended`, `left_at`),
новая создаётся. История не переписывается.

## 5. Связи базового слоя

``` text
users
 ├── students (необязательная связь аккаунта)
 ├── student_notes
 ├── student_profile_history
 └── авторство операций

students
 ├── student_contacts
 ├── student_notes
 ├── student_profile_history
 ├── preparations
 └── group_memberships

subjects ── subject_direction_rules ── directions

students ── preparations
preparations ── student_groups
preparations ── group_memberships
student_groups ── group_memberships
```

## 6. Бизнес-ограничения и транзакции

1.  Создание подготовки: проверить разрешённое сочетание предмета и
    направления, активные дубликаты и принадлежность ученика.
2.  Создание группы: разрешено только для подготовки с форматом `group`.
3.  Добавление ученика в группу: проверить, что подготовка принадлежит
    ученику, формат групповой, группа допускает участие и лимит не
    превышен.
4.  Перевод между группами: в одной транзакции закрыть старое членство и
    создать новое.
5.  Перевод между группами не меняет `preparation_id`; пакеты и баланс
    остаются привязанными к подготовке.
6.  При смене формата обучения создаётся новая подготовка;
    автоматический перенос баланса между разными подготовками запрещён.
7.  Архивация ученика не удаляет подготовки, группы, контакты, заметки и
    историю. Отмена будущих занятий и закрытие участия выполняются
    отдельными сервисами.
8.  Используемые предметы, направления, подготовки и группы физически не
    удаляются.

## 7. Последовательность миграций CodeIgniter 4

1.  `users`
2.  `students`
3.  `student_contacts`
4.  `student_notes`
5.  `student_profile_history`
6.  `subjects`
7.  `directions`
8.  `subject_direction_rules`
9.  `preparations`
10. `student_groups`
11. `group_memberships`

Отдельными последующими миграциями добавляются `user_sessions`,
`login_attempts`, `auth_email_codes`, `email_change_requests` и журнал
решений по аккаунтам.

## 8. Требует отдельного уточнения

-   Полный состав полей карточки ученика.
-   Сценарии регистрации и привязки аккаунта к существующей карточке.
-   Модель сеансов и одноразовых email-кодов.
-   Нормализация и проверка телефонов.
-   Точный DDL generated columns и составных FK после проверки на
    целевой версии MySQL.
-   Политика хранения и удаления персональных данных с учётом применимых
    требований законодательства.

## 9. Критерии готовности

Базовый слой готов к реализации, когда миграции создают все 11 таблиц,
ограничения проверены автоматическими тестами, ученик может существовать
без аккаунта, аккаунт безопасно привязывается к карточке, нельзя создать
дублирующую активную подготовку или два активных членства в группах
одной подготовки, а история переводов и архивации сохраняется.
