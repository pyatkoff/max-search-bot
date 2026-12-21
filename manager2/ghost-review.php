<?php
// The canonical manager session belongs to /manager/. This shell issues no cookies.
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'; object-src 'none'");
?><!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title>Оценка подсказок · AnyTour</title>
  <link rel="stylesheet" href="assets/ghost-review.css?v=<?=filemtime(__DIR__.'/assets/ghost-review.css')?>">
  <script defer src="../manager/assets/manager-http-client.js"></script>
  <script defer src="../manager/assets/manager-time.js"></script>
  <script defer src="assets/ghost-review.js?v=<?=filemtime(__DIR__.'/assets/ghost-review.js')?>"></script>
</head>
<body>
  <header>
    <a class="brand" href="./">Any<span>Tour</span></a>
    <a href="./">В кабинет менеджера ↗</a>
  </header>
  <main>
    <div class="intro">
      <div>
        <p class="eyebrow" id="mode">Ghost</p>
        <h1 tabindex="-1">Оценка подсказок</h1>
      </div>
      <p class="progress" id="progress"></p>
    </div>
    <noscript>Для проверки подсказок включите JavaScript.</noscript>
    <p id="status" role="status" aria-live="polite">Проверяем доступ…</p>
    <button id="refresh" type="button" hidden>Обновить список</button>
    <div id="work"></div>
  </main>

  <template id="vote-template">
    <form class="card" autocomplete="off">
      <fieldset>
        <legend>Как бы вы поступили?</legend>
        <p class="hint">Оцените подсказку по диалогу до ответа Сола. Коллеги проверят её независимо.</p>
        <div class="choices"></div>
      </fieldset>
      <label id="reason-field" hidden>Основная причина
        <select name="reason"><option value="">Выберите причину</option></select>
      </label>
      <label>Комментарий <span class="optional">(необязательно)</span>
        <textarea name="comment" rows="3" maxlength="1000" placeholder="Что получилось или что стоит исправить?"></textarea>
      </label>
      <details>
        <summary>Предложить свой вариант</summary>
        <label>Как ответить туристу
          <textarea name="improvement" rows="3" maxlength="1000"></textarea>
        </label>
      </details>
      <p class="hint">Без имён и контактов. Оценку увидит владелец, турист ничего не получит.</p>
      <button class="primary" type="submit">Сохранить оценку</button>
    </form>
  </template>
</body>
</html>
