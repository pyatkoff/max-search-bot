# AnyTour · точное чтение девяти Telegram-постов

1 декабря 2026 года. Подготовлен локальный режим наблюдения для #1566. Он возвращает текущий native TVID, версию записи, состояние токена и журналы занятости для девяти уже найденных MID большого канала. Пять MID PR1790 исключены. Исторические TVID для /1779 и /1789 указаны как подсказки к проверке. [Пары из журнала](https://github.com/pyatkoff/max-search-bot/issues/1566#issuecomment-7020347939)

## Основа и граница подключения

Исходный PHP-читатель #1566 закреплён на `7418f91ecd21c41699d8e4cc4b612cab9415ad8a`, blob `11bedea9497a21cd9a8c77a1835e86930be675c7`. Действующий workflow принимает максимум пять строк и требует положительный `hotel_id` с точной публикацией малого канала. Для этой девятки нужен отдельно проверенный режим существующего workflow. Подстановка произвольных TVID в текущий формат даст другой вопрос к реестру. [Ограничения workflow](https://github.com/pyatkoff/max-search-bot/blob/7418f91ecd21c41699d8e4cc4b612cab9415ad8a/.github/workflows/read-1566-telegram-46-20261123.yml#L63) · [Штатная нативная проекция](https://github.com/pyatkoff/max-search-bot/blob/7418f91ecd21c41699d8e4cc4b612cab9415ad8a/tools/direct_demand/operations/read-1566-telegram-46-20261123.php#L575)

`assemble-telegram-native-nine.py` собирает PHP из закреплённого читателя и точного `telegram-native-nine-request.json` с SHA-256 `4683ad9879754795a43ae79e2bdcf58fc79bd8deea06c641084d27fed2010693`. Он проверяет blob, границу основного блока и форматы аргументов. Для подключения действующий владелец использует те же установочные и SSH-проверки, передаёт в сборку подтверждённые `APPLICATION_SHA`, `REPOSITORY_SHA` и настоящий `GITHUB_RUN_ID`, проверяет исходники пакета и запускает код по штатному каналу только для чтения. Текст собирается на runner. PHP проверяет текущий корень приложения, фактический `HEAD` и нагрузку, затем использует MySQL `READ ONLY`, `REPEATABLE READ` и лимит SQL 600 мс. [Подтверждение принятого приложения](https://github.com/pyatkoff/max-search-bot/blob/7418f91ecd21c41699d8e4cc4b612cab9415ad8a/.github/workflows/read-1566-telegram-46-20261123.yml#L116) · [Текущий способ сборки читателя](https://github.com/pyatkoff/max-search-bot/blob/7418f91ecd21c41699d8e4cc4b612cab9415ad8a/.github/workflows/read-1566-telegram-46-20261123.yml#L230)

## Приёмка отчёта

- Аутентифицировать оригинальный run и job, совпадение установленного APP и SHA утверждённого пакета. Сверить девять MID в исходном порядке, `operation=telegram_main_hotel_missing_tvid_observation_v1` и `scope_read_complete=true`. Отдельные строки с граничными статусами остаются наблюдениями, общий обрыв виден по `scope_read_complete=false`.
- Для каждого MID различать отсутствие публикации, резервацию без версии, `hotel_id_state=missing`, существующий TVID, удержание и недоступную проекцию. `native_structure_matches_missing_hotel_id` означает, что текущая нативная структура похожа на пригодную для восстановления. Для допуска требуются свежая публичная кнопка, точный отель, отсутствие дублей, проверка актуального состояния редактора и отдельная приёмка ROUTE.
- В отчёте остаются только хеши кнопок, подписей и фото. `production_writes=provider_requests=provider_writes=bot_starts=0`, `write_admission=false`, `route_status=not_checked`. Отчёт нельзя использовать как пакет APPLY.

## Локальная проверка

`php -l telegram-native-nine-observation.php` проверяет синтаксис. `php test-telegram-native-nine.php` проверяет девять синтетических ответов штатного читателя, повторы MID, продолжение после отказа одной строки и защиту от выдачи токена. Сборка и `php -l` проверены на точном неизменённом PHP-читателе. Реальный запуск потребует согласованного внедрения отдельного режима в действующий workflow.
