(() => {
  'use strict';
  const $ = id => document.getElementById(id);
  const work = $('work');
  const verdicts = {
    ok: ['Можно отправить', 'Ответ полезен, условия и факты верны.'],
    minor: ['Слегка поправить', 'Смысл верный, мешает формулировка.'],
    major: ['Переписать по существу', 'Потерян вопрос, условие или важный шаг.'],
    critical: ['Отправлять опасно', 'Риск для туриста, денег или приватности.'],
    insufficient: ['Не хватает данных', 'По этому фрагменту нельзя оценить ответ.']
  };
  const reasons = {
    context: 'Контекст и условия поездки', question: 'Лишний или повторный вопрос',
    facts: 'Факты, цена или наличие', promise: 'Обещание без оснований',
    step: 'Ответ по существу и следующий шаг', style: 'Стиль и ясность', other: 'Другое'
  };
  const speakers = {customer: 'Турист', manager: 'Менеджер', ai: 'Бот'};
  let identity, epoch = 0, saving = false, tab = 'all';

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

  function dialogue(item) {
    const card = el('section', '', 'card');
    card.append(el('h2', 'Диалог до подсказки'));
    if (item.incomplete) card.append(el('p', 'Часть переписки или вложений недоступна.', 'warning'));
    if (item.post) {
      const post = el('details');
      post.append(el('summary', 'Публикация'), el('p', item.post, 'text'));
      card.append(post);
    }
    const messages = el('div', '', 'messages');
    messages.tabIndex = 0;
    messages.setAttribute('role', 'region');
    messages.setAttribute('aria-label', 'Переписка');
    for (const {role, text} of item.messages) {
      const bubble = el('div', '', role === 'customer' ? 'message' : 'message staff');
      bubble.append(el('b', speakers[role] || 'Сообщение'), el('p', text, 'text'));
      messages.append(bubble);
    }
    const draft = el('div', '', 'draft');
    draft.append(el('h3', 'Подсказка Сола'), el('p', item.draft, 'text'));
    card.append(messages, draft);
    requestAnimationFrame(() => { messages.scrollTop = messages.scrollHeight; });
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
    await load('Оценка сохранена.');
  }
  function evaluation(item) {
    const form = $('vote-template').content.firstElementChild.cloneNode(true);
    const {reason, comment, improvement} = form.elements;
    for (const [value, [title, hint]] of Object.entries(verdicts)) {
      const node = choice(value, title, hint);
      const input = node.querySelector('input');
      input.addEventListener('change', () => {
        const needed = value !== 'ok';
        reason.required = comment.required = needed;
        form.querySelector('#reason-field').hidden = !needed;
        form.querySelector('.optional').hidden = needed;
        comment.setCustomValidity('');
      });
      form.querySelector('.choices').append(node);
    }
    for (const [value, label] of Object.entries(reasons)) reason.add(new Option(label, value));
    comment.addEventListener('input', () => comment.setCustomValidity(''));
    form.addEventListener('submit', event => {
      event.preventDefault();
      const verdict = form.elements.verdict.value;
      if (verdict !== 'ok' && !comment.value.trim()) {
        comment.setCustomValidity('Объясните, почему выбрали эту оценку.');
        comment.reportValidity();
        return;
      }
      void submitVote(item, {verdict, reason: verdict === 'ok' ? 'none' : reason.value,
        comment: comment.value.trim(), improvement: improvement.value.trim()});
    });
    return form;
  }

  function queue({items, completed, remaining}) {
    $('progress').textContent = 'Оценено ' + completed + ' · В очереди ' + (remaining ?? items.length);
    $('progress').title = 'Задания по доступным диалогам, до 100 за раз. Контекст проверяется при открытии.';
    if (!items.length) {
      work.append(el('p', 'Сейчас нет подсказок для проверки.', 'card'));
      $('refresh').hidden = false;
      return;
    }
    const grid = el('div', '', 'grid');
    grid.append(dialogue(items[0]), evaluation(items[0]));
    work.append(grid);
  }

  function results(item) {
    const card = el('section', '', 'card');
    const total = item.pending + item.votes.length;
    card.append(el('h2', 'Получено оценок ' + item.votes.length + ' из ' + total));
    if (item.waiting?.length) card.append(el('p', 'Ожидаем оценки — ' + item.waiting.join(', '), 'hint'));
    if (item.unavailable > 0) card.append(el('p', 'Нет доступа к диалогу у ' + item.unavailable +
      (item.unavailable === 1 ? ' менеджера' : ' менеджеров'), 'warning'));
    if (item.disputed) card.append(el('p', 'Мнения разошлись', 'warning'));
    for (const vote of item.votes) {
      const block = el('div', '', 'vote');
      block.append(el('h3', vote.name));
      if (vote.participant) block.append(el('p', 'Участник переписки или уже видел подсказку', 'hint'));
      block.append(el('p', verdicts[vote.verdict][0]));
      if (vote.reason !== 'none') block.append(el('p', reasons[vote.reason], 'hint'));
      if (vote.comment) block.append(el('p', vote.comment, 'text'));
      if (vote.improvement) block.append(el('b', 'Вариант ответа'), el('p', vote.improvement, 'text'));
      card.append(block);
    }
    return card;
  }
  function overview(data) {
    const groups = {
      all: ['Все', data.cases],
      pending: ['В работе', data.cases.filter(item => item.pending > 0)],
      disputes: ['Спорные', data.cases.filter(item => item.disputed)]
    };
    const tools = el('div', '', 'tools');
    const tabs = el('div', '', 'tabs');
    for (const [key, [title, list]] of Object.entries(groups)) {
      const b = button(title + ' · ' + list.length, () => {
        tab = key;
        overview(data);
        work.querySelector('[aria-pressed=true]').focus();
      });
      b.setAttribute('aria-pressed', String(tab === key));
      tabs.append(b);
    }
    tools.append(tabs, button('Обновить', () => void load()));
    const complete = data.cases.filter(item => item.votes.length === 3).length;
    $('progress').textContent = 'Полностью проверено · ' + complete + ' из ' + data.cases.length;
    work.replaceChildren(tools);
    if (data.team_size !== 3) {
      work.append(el('p', 'Для проверки нужны ровно три менеджера. Сейчас в команде ' +
        data.team_size + '.', 'warning scope'));
    }
    const scope = data.team_size === 3 ? ' Задание получают все трое, если каждому доступен диалог.' : '';
    work.append(el('p', 'До 25 последних подсказок.' + scope, 'hint scope'));
    const items = groups[tab][1];
    if (!items.length) {
      work.append(el('p', 'В этом разделе пока нет подсказок.', 'card'));
      return;
    }
    const nav = el('div', '', 'case-nav');
    const picker = el('select');
    picker.setAttribute('aria-label', 'Выбрать подсказку');
    items.forEach((item, index) => {
      const prefix = (item.disputed ? 'Спор · ' : '') +
        item.votes.length + '/' + (item.pending + item.votes.length) + ' · ';
      picker.add(new Option((index + 1) + '. ' + prefix + item.draft.slice(0, 60), index));
    });
    const grid = el('div', '', 'grid');
    const previous = button('← Назад', () => show(picker.selectedIndex - 1));
    const next = button('Далее →', () => show(picker.selectedIndex + 1));
    function show(i) {
      const item = items[i];
      picker.selectedIndex = i;
      previous.disabled = i === 0;
      next.disabled = i === items.length - 1;
      grid.replaceChildren(dialogue(item), results(item));
    }
    picker.addEventListener('change', () => show(picker.selectedIndex));
    nav.append(picker, previous, next);
    work.append(nav, grid);
    show(0);
  }

  async function load(notice = '') {
    const version = ++epoch;
    work.inert = true;
    work.replaceChildren();
    $('refresh').hidden = true;
    $('progress').textContent = '';
    $('progress').removeAttribute('title');
    status(notice || 'Загружаем задания…');
    if (!identity) {
      const profile = await request('identity');
      if (!profile || version !== epoch) return;
      if (!Number.isSafeInteger(profile.viewer_id) || !profile.csrf || typeof profile.owner !== 'boolean') {
        stop('Не удалось подтвердить доступ.');
        return;
      }
      identity = profile;
    }
    $('mode').textContent = identity.owner ? 'Ghost · Оценки команды' : 'Ghost · Мои задания';
    const data = await request(identity.owner ? 'overview' : 'queue');
    if (!data || version !== epoch) return;
    try {
      if (identity.owner) overview(data);
      else queue(data);
      work.inert = false;
      status(notice);
      if (notice) {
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
