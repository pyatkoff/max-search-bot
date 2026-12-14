<?php
declare(strict_types=1);
// Template-only; browser admission always belongs to /manager/manager3-preview.php.
if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404); exit;
}
function manager3Render(string $css, string $js, ?string $readerCss = null, ?string $readerJs = null): void
{
    $live = $readerCss !== null && $readerJs !== null;
    if (!$live && PHP_SAPI !== 'cli') throw new RuntimeException('manager3_reader_unavailable');
    $escape = static fn(string $s):string => htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    ?>
<!doctype html>
<html lang="ru" data-theme="system">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="color-scheme" content="light dark">
<meta name="robots" content="noindex,nofollow">
<base href="/manager/">
<title>AnyTour — Manager3</title>
<link rel="stylesheet" href="<?=$escape($css)?>">
<?php if ($live): ?>
<link rel="stylesheet" href="<?=$escape($readerCss)?>">
<?php endif; ?>
</head>
<body class="manager3" data-view="<?=$live ? 'ideas' : 'dialogues'?>" data-mobile="list">
<div class="m3-app">
  <header class="m3-header">
    <a class="m3-brand" href="/manager3/" aria-label="AnyTour Manager3"><span>anytour</span><sup>3</sup></a>
    <?php if ($live): ?>
    <h1 class="m3-ideas-title">Идеи</h1>
    <?php else: ?>
    <nav class="m3-nav" aria-label="Рабочее пространство">
      <button type="button" data-view="dialogues" aria-current="page"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 11a8 8 0 0 1-8 8H5l-3 3v-11a9 9 0 0 1 18 0Z"/></svg>Диалоги</button>
      <button type="button" data-view="ideas"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 3 2.4 6.6L21 12l-6.6 2.4L12 21l-2.4-6.6L3 12l6.6-2.4L12 3Z"/></svg>Идеи</button>
    </nav>
    <?php endif; ?>
    <details class="m3-menu">
      <summary aria-label="Настройки и другие разделы"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/></svg></summary>
      <div class="m3-menu-panel">
        <fieldset><legend>Оформление</legend>
          <label><input type="radio" name="theme" value="system" checked>Как в системе</label>
          <label><input type="radio" name="theme" value="light">Светлая</label>
          <label><input type="radio" name="theme" value="dark">Тёмная</label>
        </fieldset>
        <a href="/manager2/">Рабочий кабинет <span aria-hidden="true">↗</span></a>
      </div>
    </details>
  </header>
  <main class="m3-main">
    <?php if ($live): ?>
    <section id="m3-inbox" data-panel="ideas" aria-label="Рабочая очередь">
      <p class="m3in-empty">Открываем идеи… <a href="/manager2/">Перейти в Manager2</a></p>
    </section>
    <?php else: ?>
    <section class="m3-dialogues" data-panel="dialogues" aria-label="Диалоги">
      <aside class="m3-list">
        <div class="m3-heading"><h1>Диалоги</h1><p>Предпросмотр · демоданные</p></div>
        <button type="button" class="m3-thread" data-demo-thread="0" aria-pressed="true"><span class="m3-avatar">И</span><span class="m3-thread-copy"><strong>Ирина</strong><span>Хотим в Турцию с ребёнком…</span></span><time>15:42</time></button>
        <button type="button" class="m3-thread" data-demo-thread="1" aria-pressed="false"><span class="m3-avatar">А</span><span class="m3-thread-copy"><strong>Александр</strong><span>Спасибо, посмотрим варианты.</span></span><time>14:18</time></button>
        <button type="button" class="m3-thread" data-demo-thread="2" aria-pressed="false"><span class="m3-avatar">Е</span><span class="m3-thread-copy"><strong>Елена</strong><span>Можно ближе к морю?</span></span><time>12:05</time></button>
      </aside>
      <section class="m3-chat" aria-label="Демонстрационная переписка">
        <header class="m3-chat-head"><button type="button" class="m3-back" aria-label="Вернуться к диалогам">‹</button><span class="m3-avatar" id="m3-chat-avatar">И</span><div><h2 id="m3-chat-name" tabindex="-1">Ирина</h2><p id="m3-chat-channel">MAX</p></div></header>
        <div class="m3-messages" tabindex="0" aria-label="Демонстрационная история">
          <div class="m3-messages-inner"><p class="m3-date">Сегодня</p><p class="m3-bubble" id="m3-msg-in">Добрый день! Хотим в Турцию в июне, двое взрослых и ребёнок. Желательно хороший пляж.</p><p class="m3-bubble m3-out" id="m3-msg-out">Ирина, здравствуйте! Подскажите, из какого города планируете вылет?</p><p class="m3-bubble" id="m3-msg-last">Из Москвы, ориентируемся на 200–220 тысяч.</p></div>
        </div>
        <div class="m3-preview-footer"><p>Переписка пока доступна в рабочем кабинете.</p><a href="/manager2/">Открыть Manager2 <span aria-hidden="true">↗</span></a></div>
      </section>
    </section>
    <section class="m3-ideas" data-panel="ideas" aria-label="Идеи" hidden>
      <div class="m3-ideas-inner"><h1>Идеи</h1><div class="m3-empty"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 3 2.4 6.6L21 12l-6.6 2.4L12 21l-2.4-6.6L3 12l6.6-2.4L12 3Z"/></svg><h2>Пока нет идей</h2><p>Здесь появятся подходящие поводы для общения с туристами.</p></div></div>
    </section>
    <?php endif; ?>
  </main>
</div>
<?php // Both roots are complete. Navigation and session admission can now start independently. ?>
<script src="<?=$escape($js)?>" async></script>
<?php if ($live): ?>
<script type="module" async fetchpriority="high" src="<?=$escape($readerJs)?>"></script>
<?php endif; ?>
</body>
</html>
<?php
}
