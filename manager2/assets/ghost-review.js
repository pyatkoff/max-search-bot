(() => {
  'use strict';
  const $ = id => document.getElementById(id);
  const work = $('work');
  const verdicts = {
    ok: ['Можно отправить', 'Ответ полезен, условия и факты верны.'],
    minor: ['Слегка поправить', 'Смысл верный, мешает формулировка.'],
    major: ['Переписать по существу', 'Потерян вопрос, условие или важный шаг.'],
    critical: ['Отправлять опасно', 'Риск для туриста, денег или приватности.'],
    insufficient: ['Не хватает данных', 'Эта отметка не считается ошибкой Сола. Комментарий необязателен.']
  };
  // Previously submitted votes may include a category.
  const legacyReasons = {
    context: 'Контекст и условия поездки', question: 'Лишний или повторный вопрос',
    facts: 'Факты, цена или наличие', promise: 'Обещание без оснований',
    step: 'Ответ по существу и следующий шаг', style: 'Стиль и ясность', other: 'Другое'
  };
  const astraReasons = {
    none: 'Ответ подходит', context: 'Упущены условия или уточнения',
    missed: 'Пропущен вопрос или просьба', repeat: 'Повторный вопрос об известном',
    facts: 'Ошибка или неподтверждённый факт', promise: 'Обещание без оснований',
    contact: 'Отказ от контакта', handoff: 'Передача менеджеру',
    step: 'Следующий шаг', style: 'Формулировка', evidence: 'Не хватает данных', other: 'Другое'
  };
  const speakers = {customer: 'Турист', manager: 'Менеджер', ai: 'Бот'};
  let identity, epoch = 0, saving = false, inArchive = false;

  function el(tag, text = '', cls = '') {
    const node = document.createElement(tag);
    node.textContent = text;
    if (cls) node.className = cls;
    return node;
  }
  function button(text, fn) {
    const node = el('button', text);
    node.type = 'button';
    node.addEventListener('click', fn);
    return node;
  }
  function status(message, error = false) {
    $('status').textContent = message;
    $('status').classList.toggle('error', error);
  }
  function clear() {
    epoch++;
    identity = null;
    inArchive = false;
    saving = false;
    work.replaceChildren();
    work.inert = false;
    $('mode').textContent = 'Ghost';
    $('progress').textContent = '';
    $('progress').removeAttribute('title');
    $('refresh').hidden = true;
  }
  function stop(message) {
    clear();
    status(message, true);
    $('refresh').hidden = false;
    $('refresh').focus();
  }
  async function request(action, data = {}) {
    const version = epoch;
    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 25000);
    try {
      const fields = identity ? {viewer_id: identity.viewer_id, ...data} : {};
      const response = await window.ManagerHttpClient.request(action, fields, identity?.csrf || '',
        '../manager/ghost-review-api.php', {signal: controller.signal});
      if (version !== epoch) return null;
      if (['unauthorized', 'csrf', 'forbidden'].includes(response.error)
          || (identity && (response.ok || response.error === 'invalid_vote') && response.viewer_id !== identity.viewer_id)) {
        stop('Доступ изменился. Проверьте вход в кабинет и обновите список.');
        return null;
      }
      if (!response.ok) {
        if (action === 'vote' && response.error === 'invalid_vote') {
          saving = false;
          work.inert = false;
          status('Проверьте комментарий и уберите имена и контакты.', true);
          const comment = work.querySelector('textarea[name=comment]');
          comment.focus();
          comment.setCustomValidity($('status').textContent);
          comment.reportValidity();
          comment.setCustomValidity('');
        } else if (action === 'save_team' && ['conflict', 'team_changed', 'stale', 'invalid_team', 'invalid_request', 'invalid_reviewers'].includes(response.error)) {
          stop('Состав не сохранён. Обновите список и проверьте доступных сотрудников.');
        } else if (action === 'overview' && ['invalid_request', 'stale', 'stale_cursor', 'invalid_cursor'].includes(response.error)) {
          stop('Страница архива устарела. Обновите список.');
        } else if (['conflict', 'case_changed', 'not_found', 'stale'].includes(response.error)) {
          stop('Задание изменилось или уже выполнено. Обновите список.');
        } else if (['invalid_request', 'invalid_vote'].includes(response.error)) {
          stop('Не удалось принять данные. Проверьте задание после обновления списка.');
        } else {
          throw new Error();
        }
        return null;
      }
      return response;
    } catch {
      if (version === epoch) stop(saving
        ? 'Сохранение не подтверждено. Обновите список, чтобы проверить результат.'
        : 'Не удалось загрузить задания. Обновите список.');
      return null;
    } finally {
      clearTimeout(timeout);
    }
  }

  function messageText(text) {
    return !text?.trim() || text.trim() === '[фрагмент скрыт]' ? 'Текст сообщения скрыт.' : text;
  }

  function dialogue(item) {
    const card = el('section', '', 'card');
    card.append(el('h2', 'Диалог до подсказки'));
    if (item.restored && item.votes?.length) {
      card.append(el('p', 'Контекст восстановлен по сохранённой переписке. При ранних оценках часть текста могла быть скрыта.', 'hint'));
    }
    if (item.gaps?.length) {
      const notice = el('div', '', 'warning gaps');
      const list = el('ul');
      for (const gap of item.gaps) list.append(el('li', gap));
      notice.append(el('b', 'Контекст неполный'), list);
      card.append(notice);
    } else if (item.incomplete) {
      card.append(el('p', 'Часть переписки или вложений недоступна.', 'warning'));
    }
    if (item.post) {
      const post = el('details', '', 'publication');
      post.open = true;
      post.append(el('summary', 'Публикация'), el('p', item.post, 'text'));
      card.append(post);
    }
    const messages = el('div', '', 'messages');
    const long = item.messages.length > 6 || item.messages.reduce((n, m) => n + (m.text?.length || 0), 0) > 2800;
    if (long) {
      messages.classList.add('long');
      messages.tabIndex = 0;
      card.append(el('p', 'Длинная переписка. Прокрутите сообщения вверх, чтобы увидеть начало.', 'hint'));
    }
    messages.setAttribute('role', 'region');
    messages.setAttribute('aria-label', 'Переписка');
    for (const {role, text} of item.messages) {
      const bubble = el('div', '', role === 'customer' ? 'message' : 'message staff');
      if (role === 'ai') bubble.classList.add('bot');
      bubble.append(el('b', speakers[role] || 'Сообщение'), el('p', messageText(text), 'text'));
      messages.append(bubble);
    }
    const draft = el('div', '', 'draft');
    draft.append(el('h3', 'Подсказка Сола'), el('p', item.draft, 'text'));
    card.append(messages, draft);
    if (long) requestAnimationFrame(() => { messages.scrollTop = messages.scrollHeight; });
    return card;
  }
  function choice(value, title, hint) {
    const label = el('label', '', 'choice');
    const input = el('input');
    Object.assign(input, {type:'radio', name:'verdict', value, required:true});
    const text = el('span', title);
    if (hint) text.append(el('small', hint));
    label.append(input, text);
    return label;
  }

  async function submitVote(item, fields) {
    if (saving || !identity) return;
    saving = true;
    work.inert = true;
    status('Сохраняем…');
    const result = await request('vote', {id: item.id, revision: item.revision, ...fields});
    if (!result) return;
    saving = false;
    await load({notice: 'Оценка сохранена.'});
  }
  function evaluation(item) {
    const form = $('vote-template').content.firstElementChild.cloneNode(true);
    const {comment, improvement} = form.elements;
    const prompts = {
      ok: comment.placeholder,
      minor: 'Что стоит поправить?',
      major: 'Что упустил Сол?',
      critical: 'Чем опасен такой ответ?',
      insufficient: 'Каких данных не хватает?'
    };
    for (const [value, [title, hint]] of Object.entries(verdicts)) {
      const node = choice(value, title, hint);
      const input = node.querySelector('input');
      input.addEventListener('change', () => {
        comment.required = value !== 'ok' && value !== 'insufficient';
        comment.placeholder = prompts[value];
        form.querySelector('.optional').textContent = comment.required ? '(обязательно)' : '(необязательно)';
        comment.setCustomValidity('');
      });
      form.querySelector('.choices').append(node);
    }
    comment.addEventListener('input', () => comment.setCustomValidity(''));
    form.addEventListener('submit', event => {
      event.preventDefault();
      const verdict = form.elements.verdict.value;
      if (comment.required && !/[\p{L}\p{N}]/u.test(comment.value)) {
        comment.setCustomValidity('Объясните, почему выбрали эту оценку.');
        comment.reportValidity();
        return;
      }
      void submitVote(item, {verdict, comment: comment.value.trim(), improvement: improvement.value.trim()});
    });
    return form;
  }

  function switchView(archive) {
    if (archive === inArchive || saving || !identity?.owner || !identity.reviewer) return;
    const changed = [...work.querySelectorAll('input, textarea')].some(control => {
      if (control.type === 'checkbox' || control.type === 'radio') return control.checked !== control.defaultChecked;
      return control.value !== (control.defaultValue || '');
    });
    if (changed && !window.confirm('Изменения не сохранены. Перейти в другой раздел и сбросить их?')) return;
    inArchive = archive;
    void load();
  }

  function viewNavigation() {
    if (!identity.owner || !identity.reviewer) return;
    const nav = el('nav', '', 'tabs review-views');
    nav.setAttribute('aria-label', 'Разделы оценки');
    for (const [view, title] of [['queue', 'Мои задания'], ['overview', 'Архив и проверяющие']]) {
      const archive = view === 'overview';
      const control = button(title, () => switchView(archive));
      control.dataset.view = view;
      control.setAttribute('aria-pressed', String(inArchive === archive));
      nav.append(control);
    }
    work.append(nav);
  }

  function queue({items, completed, remaining}) {
    $('progress').textContent = 'Оценено ' + completed + ' · В очереди ' + (remaining ?? items.length);
    $('progress').title = 'Здесь только ваши задания. Доступность переписки проверяется при открытии.';
    if (!items.length) {
      work.append(el('p', 'У вас пока нет заданий. Новые подсказки распределяются автоматически.', 'card'));
      $('refresh').hidden = false;
      return;
    }
    const grid = el('div', '', 'grid');
    grid.append(dialogue(items[0]), evaluation(items[0]));
    work.append(grid);
  }

  function astraReport(astra) {
    const report = el('section', '', 'astra-report');
    if (!astra) {
      report.append(el('p', 'Нет оценки Астры.', 'hint'));
      return report;
    }
    const when = window.ManagerTime.format(astra.graded_at, {year:true});
    const title = verdicts[astra.verdict][0];
    report.append(el('h3', 'Астра · ' + title), el('small', astra.model + ' · ' + when));
    const reason = astraReasons[astra.reason];
    if (reason && reason !== title && astra.reason !== 'none') report.append(el('p', reason));
    if (astra.verdict === 'insufficient') {
      report.append(el('p', 'Астре не хватило данных для сравнения с оценками команды.', 'hint'));
    } else if (astra.compared || astra.insufficient) {
      const counts = el('div', '', 'astra-counts');
      counts.append(el('span', 'Совпало · ' + (astra.compared - astra.different)),
        el('span', 'Расхождений · ' + astra.different));
      if (astra.insufficient) counts.append(el('span', 'Не хватило данных · ' + astra.insufficient));
      report.append(counts);
    }
    return report;
  }

  function analysisConclusion({analysis, votes}, showNames = false) {
    if (analysis.side === 'astra') return 'Точнее Астра';
    if (analysis.side === 'insufficient') return 'Не хватает данных';
    if (analysis.side === 'neither') return 'Другая оценка';
    const names = votes.filter(vote => vote.verdict === analysis.verdict).map(vote => vote.name);
    if (!showNames) {
      if (analysis.side === 'both') return 'Точнее Астра и часть команды';
      return names.length === 1 ? 'Точнее менеджер' : 'Точнее менеджеры';
    }
    if (analysis.side === 'both') names.unshift('Астра');
    const list = typeof Intl.ListFormat === 'function' ? new Intl.ListFormat('ru').format(names) : names.join(', ');
    return 'Точнее ' + list;
  }

  function analysisReport(item) {
    const {analysis} = item;
    if (!analysis) {
      return el('p', 'Разбор ИИ ещё не готов. Позже нажмите «Обновить» в архиве.', 'hint');
    }
    const report = el('section', '', 'analysis-report');
    const when = window.ManagerTime.format(analysis.analyzed_at, {year:true});
    report.append(el('small', 'Разбор ИИ · ' + when), el('h3', analysisConclusion(item, true)));
    if (analysis.side !== 'insufficient') report.append(el('strong', verdicts[analysis.verdict][0]));
    report.append(el('b', 'Почему'), el('p', analysis.explanation, 'text'),
      el('b', 'Как лучше поступить'), el('p', analysis.advice, 'text'));
    return report;
  }

  function unassignedLabel(item) {
    if (item.selection === 'awaiting_astra') return 'Ждём Астру';
    if (item.selection === 'skipped') return 'Вне выборки';
    return 'Без оценок';
  }

  function results(item) {
    const card = el('section', '', 'card');
    if (item.blind) {
      card.classList.add('blind-review');
      card.append(el('h2', 'Сначала оцените'),
        el('p', 'После вашей оценки здесь появятся мнения коллег и сравнение с Астрой.', 'hint'));
      if (identity.reviewer) card.append(button('Перейти к моим заданиям', () => switchView(false)));
      return card;
    }
    const total = item.pending + item.votes.length;
    card.append(el('h2', total ? 'Получено оценок ' + item.votes.length + ' из ' + total : unassignedLabel(item)));
    if (item.selection === 'sample') card.append(el('p', 'Контрольная проверка одобренной подсказки.', 'hint'));
    if (item.waiting?.length) card.append(el('p', 'Ожидаем оценки — ' + item.waiting.join(', '), 'hint'));
    if (item.unavailable > 0) card.append(el('p', 'Не хватает проверяющих с доступом к диалогу · ' + item.unavailable, 'warning'));
    if (item.disputed) card.append(el('p', 'Мнения проверяющих разошлись', 'warning'));
    if (item.astra?.different > 0) card.append(analysisReport(item));
    card.append(astraReport(item.astra));
    for (const vote of item.votes) {
      const block = el('div', '', 'vote');
      const heading = el('div', '', 'vote-heading');
      heading.append(el('h3', vote.name));
      if (item.astra && item.astra.verdict !== 'insufficient' && vote.verdict !== 'insufficient') {
        if (vote.agrees_astra === true) heading.append(el('span', 'Совпадает с Астрой', 'count matches'));
        if (vote.agrees_astra === false) heading.append(el('span', 'Расходится с Астрой', 'count differs'));
      }
      block.append(heading);
      if (vote.participant) block.append(el('p', 'Участник переписки или уже видел подсказку', 'hint'));
      block.append(el('p', verdicts[vote.verdict][0]));
      if (legacyReasons[vote.reason]) block.append(el('p', legacyReasons[vote.reason], 'hint'));
      if (vote.comment) block.append(el('p', vote.comment, 'text'));
      if (vote.improvement) block.append(el('b', 'Вариант ответа'), el('p', vote.improvement, 'text'));
      card.append(block);
    }
    return card;
  }
  const teamWarnings = {
    unmatched: 'Не удалось автоматически определить четырёх проверяющих. Выберите их в разделе «Проверяющие».',
    incomplete: 'Состав неполный. Проверьте доступ сотрудников и выберите четверых.',
    pending: 'Автоматический выбор проверяющих пока не завершён.'
  };

  function roster(data, dirty) {
    const panel = el('details', '', 'roster');
    const heading = el('summary', 'Проверяющие');
    heading.append(el('span', data.team_size + ' из 4', 'count'));
    const form = el('form');
    form.autocomplete = 'off';
    const group = el('fieldset');
    group.append(el('legend', 'Кто оценивает подсказки'));
    const note = data.team_state === 'auto' ? 'Состав подобран автоматически. ' : '';
    group.append(el('p', note + 'Выберите четырёх сотрудников проекта. В заданиях чужие оценки скрыты. В архиве администратор сразу видит результаты.', 'hint'));
    const people = el('div', '', 'people');
    const boxes = data.roster.map(person => {
      const row = el('label', '', 'choice');
      const box = el('input');
      box.type = 'checkbox';
      box.name = 'reviewer_ids';
      box.value = String(person.id);
      box.defaultChecked = person.selected;
      const role = person.role === 'admin' ? 'Администратор' : 'Менеджер';
      const label = el('span', person.name);
      label.append(el('small', role + ' · №' + person.id));
      row.append(box, label);
      people.append(row);
      return box;
    });
    const footer = el('div', '', 'team-actions');
    const count = el('span', '', 'hint');
    count.setAttribute('role', 'status');
    const save = el('button', 'Сохранить состав', 'primary');
    save.type = 'submit';
    const selected = () => boxes.filter(box => box.checked).map(box => Number(box.value));
    function sync() {
      const n = selected().length;
      count.textContent = 'Выбрано ' + n + ' из 4';
      heading.querySelector('.count').textContent = n + ' из 4';
      save.disabled = n !== 4;
      for (const box of boxes) box.disabled = n >= 4 && !box.checked;
      dirty(boxes.some(box => box.checked !== box.defaultChecked));
    }
    const cancel = button('Отменить', () => {
      form.reset();
      sync();
      panel.open = false;
      heading.focus();
    });
    group.append(people);
    if (boxes.length < 4) group.append(el('p', 'Для сохранения нужны четыре активных сотрудника с доступом к проекту.', 'warning'));
    footer.append(count, cancel, save);
    form.append(group, footer);
    panel.append(heading, form);
    form.addEventListener('change', sync);
    form.addEventListener('submit', event => {
      event.preventDefault();
      const ids = selected();
      if (saving || new Set(ids).size !== 4 || ids.length !== 4) return;
      void load({team: {reviewer_ids: ids, team_revision: data.team_revision}});
    });
    sync();
    return panel;
  }

  function archiveRow(item) {
    const row = el('details', '', 'archive-entry');
    const brief = el('summary');
    const when = item.prepared_at ? window.ManagerTime.format(item.prepared_at, {year:true}) : 'Дата неизвестна';
    const total = item.pending + item.votes.length;
    const mark = item.disputed ? 'Спор' : !total ? unassignedLabel(item) : item.pending ? 'В работе' : 'Готово';
    const state = item.blind ? el('span', 'Сначала оцените', 'count blind') :
      el('span', mark + (total ? ' · ' + item.votes.length + '/' + total : ''), item.disputed ? 'count dispute' : 'count');
    const excerpt = el('span', '', 'excerpt');
    const tourist = item.messages.slice().reverse().find(message => message.role === 'customer');
    excerpt.append(el('strong', tourist ? messageText(tourist.text) : 'Текст обращения недоступен'), el('span', item.draft));
    if (!item.blind && item.astra?.different > 0) {
      excerpt.append(item.analysis
        ? el('small', 'Разбор ИИ · ' + analysisConclusion(item), 'diff-note analyzed')
        : el('small', 'Расхождение с Астрой · Ожидается разбор ИИ', 'diff-note'));
    }
    brief.append(el('span', when, 'hint'), excerpt, state);
    row.append(brief);
    row.addEventListener('toggle', () => {
      if (!row.open || row.childElementCount > 1) return;
      const grid = el('div', '', 'grid');
      grid.append(dialogue(item), results(item));
      row.append(grid);
    });
    return row;
  }

  // Keep only server-issued cursors. Returning to a page rechecks its permissions.
  function overview(data, cursors, astraDiff) {
    const previous = () => void load({astraDiff, cursors: cursors.slice(0, -1)});
    const next = () => void load({astraDiff, cursors: [...cursors, data.next_cursor]});
    const pager = () => {
      const nav = el('nav', '', 'pager');
      nav.setAttribute('aria-label', 'Страницы архива');
      const back = button('← Назад', previous);
      const forward = button('Далее →', next);
      back.disabled = !cursors.length;
      forward.disabled = !data.next_cursor;
      nav.append(back, el('span', 'Страница ' + (cursors.length + 1), 'hint'), forward);
      return nav;
    };
    $('progress').textContent = 'В архиве · ' + data.total;
    const tools = el('div', '', 'tools archive-heading');
    const diff = button('Расхождения с Астрой', () => void load({astraDiff: !astraDiff}));
    diff.className = 'astra-filter';
    diff.setAttribute('aria-label', diff.textContent);
    diff.setAttribute('aria-pressed', String(astraDiff));
    tools.append(el('h2', 'Архив подсказок'), button('Обновить', () => void load({astraDiff, cursors})), diff);
    const warning = teamWarnings[data.team_state] || (data.team_size !== 4 ? teamWarnings.incomplete : '');
    if (warning) work.append(el('p', warning, 'warning'));
    const archive = el('section', '', 'archive');
    const settings = roster(data, changed => {
      archive.inert = changed;
      status(changed ? 'Сохраните состав или отмените изменения, чтобы вернуться в архив.' : '');
    });
    work.append(settings, archive);
    const filters = el('div', '', 'tools');
    const tabs = el('div', '', 'tabs');
    const list = el('div', '', 'entries');
    const groups = [
      ['Все', data.cases],
      ['В работе', data.cases.filter(item => item.blind || item.pending > 0)],
      ['Спорные', data.cases.filter(item => !item.blind && item.disputed)]
    ];
    function display(selected) {
      const items = groups[selected][1];
      [...tabs.children].forEach((btn, i) => btn.setAttribute('aria-pressed', String(i === selected)));
      list.replaceChildren(...items.map(archiveRow));
      if (!items.length) list.append(el('p', data.total ? 'На этой странице нет подходящих подсказок.' : 'Архив пока пуст.', 'card'));
    }
    groups.forEach(([title, items], i) => tabs.append(button(title + ' · ' + items.length, () => display(i))));
    filters.append(tabs);
    if (cursors.length || data.next_cursor) filters.append(pager());
    const disputes = data.cases.filter(item => !item.blind && item.astra?.different > 0);
    const progress = disputes.length
      ? 'Разбор ИИ на этой странице · готово ' + disputes.filter(item => item.analysis).length + ' из ' + disputes.length + '. '
      : '';
    const selection = 'Для опасных ответов, существенных ошибок и расхождений с Астрой нужны две оценки. ' +
      'Для мелких правок и примерно 10 % одобренных Астрой подсказок — одна. Остальные остаются в архиве.';
    const details = progress + 'Расхождения с Астрой ищем по всему архиву. «Все», «В работе» и «Спорные» действуют на этой странице. Время московское. ' +
      'Записи без подтверждённого контекста входят в общее число, но скрыты из списка.';
    archive.append(tools, el('p', selection, 'hint scope'), filters, el('p', details, 'hint scope'), list);
    if (data.cases.length > 5 && (cursors.length || data.next_cursor)) archive.append(pager());
    display(0);
  }

  async function load({notice = '', cursors = [], team = null, astraDiff = false} = {}) {
    const version = ++epoch;
    const restoreFocus = !!identity;
    work.inert = true;
    work.replaceChildren();
    $('refresh').hidden = true;
    $('progress').textContent = '';
    $('progress').removeAttribute('title');
    saving = !!team;
    status(team ? 'Сохраняем состав…' : notice || 'Загружаем задания…');
    if (!identity) {
      const profile = await request('identity');
      if (!profile || version !== epoch) return;
      if (!Number.isSafeInteger(profile.viewer_id) || !profile.csrf || typeof profile.owner !== 'boolean') {
        stop('Не удалось подтвердить доступ.');
        return;
      }
      identity = profile;
      inArchive = profile.owner && !profile.reviewer;
    }
    $('mode').textContent = inArchive ? 'Ghost · Оценки команды' : 'Ghost · Мои задания';
    const cursor = cursors.at(-1);
    const fields = cursor ? {cursor} : {};
    if (astraDiff) fields.filter = 'astra_diff';
    const data = team ? await request('save_team', team) :
      await request(inArchive ? 'overview' : 'queue', fields);
    if (!data || version !== epoch) return;
    saving = false;
    try {
      if (inArchive) identity.reviewer = data.reviewer === true;
      viewNavigation();
      if (inArchive) overview(data, cursors, astraDiff);
      else queue(data);
      work.inert = false;
      status(team ? 'Состав проверяющих сохранён.' : notice);
      if (restoreFocus) {
        window.scrollTo(0, 0);
        document.querySelector('h1').focus({preventScroll: true});
      }
    } catch {
      stop('Не удалось отобразить задания. Обновите список.');
    }
  }

  $('refresh').addEventListener('click', () => void load());
  window.addEventListener('pagehide', clear);
  window.addEventListener('pageshow', event => { if (event.persisted) void load(); });
  void load();
})();
