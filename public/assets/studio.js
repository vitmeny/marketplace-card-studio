import { preparePreview, paintPreview, downloadPreview } from './preview.js';
import { createRealtime } from './realtime.js';

const el = id => document.getElementById(id);
const sceneLabels = {
    catalog: { white: 'Белый', gray: 'Светло-серый', beige: 'Бежевый' },
    interior: { wood: 'На деревянном столе', stone: 'На каменной поверхности', window: 'У окна' },
};
const statuses = {
    queued: 'В очереди', running: 'Готовим изображение', question: 'Ждём ответа',
    completed: 'Готово', failed: 'Ошибка', unknown: 'Исход уточняется',
};
const settingsForm = el('settings-form');
const commandInput = el('command');
const canvas = el('result-image');
const requestedStudio = new URLSearchParams(location.search).get('studio');
let state;
let selectedId = null;
let currentTab = 'settings';
let creationTarget = null;
let previewKey = '';
let paintedKey = '';
let draftKey;
let historyKey;
let versionsKey;
let lastSource;
let polling;
let refreshInFlight;
let refreshQueued = false;
let submitting = false;
let seenOperation;
let selectionEpoch = 0;
let removedKey;
let changingVisibility = false;
let uploading = null;
let removingReference = false;
let creatingCard = false;
let cardsKey;
let referencesKey;
let draftImagesKey;
const imageLimit = 4;
const updateRealtime = createRealtime(refresh);

function recall(key) {
    try { return JSON.parse(localStorage.getItem(`studio:${key}`)); }
    catch { return null; }
}

function remember(key, value) {
    try {
        if (value === null) localStorage.removeItem(`studio:${key}`);
        else localStorage.setItem(`studio:${key}`, JSON.stringify(value));
    } catch { /* The current screen remains usable when storage is unavailable. */ }
}

function displayError(id, message = '') {
    const alert = el(id);
    alert.textContent = message;
    alert.hidden = !message;
}

async function api(path, payload) {
    const options = { signal: AbortSignal.timeout(15_000) };
    if (payload !== undefined) {
        options.method = 'POST';
        if (payload instanceof FormData) options.body = payload;
        else {
            options.headers = { 'Content-Type': 'application/json' };
            options.body = JSON.stringify(payload);
        }
    }
    const url = new URL(`/api/${path}`, location.origin);
    if (requestedStudio !== null) url.searchParams.set('studio', requestedStudio);
    let response;
    try { response = await fetch(url, options); }
    catch { throw new Error('Связь с сервером прервалась. Проверьте соединение.'); }
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
        const error = new Error(data.error ?? 'Сервер не смог обработать запрос.');
        error.status = response.status;
        throw error;
    }
    return data;
}

function showScenes(type, selected = '') {
    el('scenes').replaceChildren(...Object.entries(sceneLabels[type]).map(([key, title], index) => {
        const label = document.createElement('label');
        const input = document.createElement('input');
        input.type = 'radio';
        input.name = 'scene';
        input.value = key;
        input.checked = selected ? key === selected : index === 0;
        const tile = document.createElement('span');
        tile.className = 'scene-tile';
        const swatch = document.createElement('span');
        swatch.className = `scene-preview scene-${key}`;
        swatch.setAttribute('aria-hidden', 'true');
        tile.append(swatch, title);
        label.append(input, tile);
        return label;
    }));
    const catalog = type === 'catalog';
    el('custom-scene').hidden = !catalog;
    el('custom-scene-radio').disabled = !catalog;
    el('custom-color').disabled = !catalog;
    el('custom-scene-radio').checked = catalog && selected === 'custom';
    el('original-scene-radio').checked = selected === 'original';
    el('uploaded-scene-radio').checked = selected === 'uploaded';
}

function applySettings(settings) {
    settingsForm.elements.type.value = settings?.type ?? 'catalog';
    settingsForm.elements.format.value = settings?.format ?? '1:1';
    settingsForm.elements.wish.value = settings?.wish ?? '';
    el('custom-color').value = settings?.color ?? '#d8e2f1';
    showScenes(settingsForm.elements.type.value, settings?.scene);
}

function readSettings() {
    const { type, scene, format, wish, color } = settingsForm.elements;
    return { type: type.value, scene: scene.value, format: format.value, wish: wish.value, color: color.value,
        background_id: scene.value === 'uploaded' ? state.background?.id : undefined };
}

function selectedVersion() {
    return state?.versions.find(version => version.id === selectedId);
}

function setCreationTarget(id) {
    creationTarget = id;
    remember(`${state.studio}:creation-target`, id);
}

function chatVersion() {
    return creationTarget === null ? selectedVersion() : null;
}

function versionName(version) {
    return version ? `Версия ${version.number}` : 'Удалённая версия';
}

function versionById(id) {
    return state.versions.find(version => version.id === id) ?? state.removed.find(version => version.id === id);
}

function operationStatus(operation) {
    return operation.status === 'running' && operation.phase === 'agent' ? 'Агент работает' : statuses[operation.status];
}

function activeOperation(operation) {
    return ['queued', 'running'].includes(operation.status);
}

function setActivity(id, text) {
    el(id).hidden = !text;
    if (el(`${id}-text`).textContent !== text) el(`${id}-text`).textContent = text;
}

function selectVersion(id) {
    selectionEpoch++;
    setCreationTarget(null);
    selectedId = id;
    remember(`${state.studio}:selected`, id);
    displayError('chat-error');
    render();
}

function switchTab(tab) {
    if (tab === 'chat' && !state) return;
    currentTab = tab;
    el('settings-panel').hidden = tab !== 'settings';
    el('chat-panel').hidden = tab !== 'chat';
    el('settings-tab').setAttribute('aria-selected', tab === 'settings');
    el('chat-tab').setAttribute('aria-selected', tab === 'chat');
    if (tab === 'chat') renderChat();
}

function versionOperations() {
    return state.operations.filter(operation => operation.parent_id === selectedId);
}

function chatOperations() {
    return creationTarget === null ? versionOperations() : state.operations.filter(operation => operation.id === creationTarget);
}

function creationQuestion() {
    return state.operations.findLast(operation => operation.kind === 'generate' && operation.status === 'question');
}

function currentQuestion() {
    return chatOperations().findLast(operation => operation.status === 'question');
}

function versionPending() {
    return chatOperations().some(activeOperation);
}

function showThumbnails(container, images, label, remove) {
    container.replaceChildren(...images.map((image, index) => {
        const item = document.createElement('figure');
        item.className = 'image-thumb';
        const photo = new Image();
        photo.src = image.url;
        photo.alt = `${label} ${index + 1}`;
        item.append(photo);
        if (remove) {
            const button = document.createElement('button');
            button.type = 'button';
            button.setAttribute('aria-label', `${label === 'Вложение' ? 'Убрать фото' : 'Удалить дополнительное фото'} ${index + 1}`);
            button.textContent = '×';
            button.addEventListener('click', () => remove(image.id));
            item.append(button);
        }
        return item;
    }));
}

function draftImages(key = draftKey) {
    return recall(`${key}:images`) ?? [];
}

function saveDraftImages(key, images) {
    remember(`${key}:images`, images.length ? images : null);
}

function trackDraft(requestId, entry) {
    const key = `${state.studio}:sent-drafts`;
    const sent = recall(key) ?? {};
    if (entry) sent[requestId] = entry;
    else delete sent[requestId];
    remember(key, Object.keys(sent).length ? sent : null);
}

function clearAcceptedDraft(entry) {
    if ((recall(entry.draft) ?? '').trim() !== entry.text
        || JSON.stringify(draftImages(entry.draft).map(image => image.id)) !== JSON.stringify(entry.images)) return false;
    remember(entry.draft, null);
    saveDraftImages(entry.draft, []);
    if (draftKey === entry.draft && commandInput.value.trim() === entry.text) commandInput.value = '';
    return true;
}

function acknowledgeDraft(requestId) {
    const entry = recall(`${state.studio}:sent-drafts`)?.[requestId];
    if (entry && entry.cleared === undefined) {
        entry.cleared = clearAcceptedDraft(entry);
        trackDraft(requestId, entry);
        if (entry.cleared && draftKey === entry.draft && currentTab === 'chat') renderChat();
    }
}

function reconcileDrafts(snapshot) {
    const key = `${snapshot.studio}:sent-drafts`;
    const sent = recall(key);
    if (!sent) return;
    for (const operation of snapshot.operations) {
        const entry = sent[operation.request_id];
        if (!entry) continue;
        const posted = snapshot.messages.find(message => message.operation_id === operation.id && message.kind === (entry.isAnswer ? 'answer' : 'command'));
        if (posted?.body !== entry.text || JSON.stringify(posted.images.map(image => image.id)) !== JSON.stringify(entry.images)) continue;
        if (['failed', 'unknown'].includes(operation.status)) {
            if (entry.isAnswer && entry.cleared === undefined) clearAcceptedDraft(entry);
            if (entry.cleared && !entry.isAnswer && !(recall(entry.draft) ?? '').trim() && !draftImages(entry.draft).length) {
                remember(entry.draft, entry.text || null);
                saveDraftImages(entry.draft, posted.images);
                if (draftKey === entry.draft) commandInput.value = entry.text;
            }
        } else if (entry.cleared === undefined) {
            entry.cleared = clearAcceptedDraft(entry);
        }
        if (['completed', 'question', 'failed', 'unknown'].includes(operation.status)) {
            delete sent[operation.request_id];
        }
    }
    remember(key, Object.keys(sent).length ? sent : null);
}

function appendMessages(operations) {
    const history = el('chat-history');
    const ids = new Map(operations.map(operation => [operation.id, operation]));
    const messages = state.messages.filter(message => ids.has(message.operation_id));
    const key = JSON.stringify([selectedId, messages.map(message => message.id), operations.map(operation => [operation.id, operation.revision])]);
    if (key === historyKey) return;
    historyKey = key;
    const shouldScroll = history.scrollHeight - history.scrollTop - history.clientHeight < 40;
    history.replaceChildren(...messages.map(message => {
        const item = document.createElement('div');
        item.className = `message ${message.reviewed_version ? 'review' : message.kind}`;
        if (message.reviewed_version) {
            const heading = document.createElement('small');
            heading.textContent = `Оценка кадра · ${versionName(versionById(message.reviewed_version))}`;
            item.append(heading);
        }
        const body = document.createElement('span');
        body.textContent = message.body;
        if (message.body) item.append(body);
        if (message.images?.length) {
            const attachments = document.createElement('div');
            attachments.className = 'image-strip';
            showThumbnails(attachments, message.images, 'Фото в сообщении');
            item.append(attachments);
        }
        if (message.kind === 'command') {
            const operation = ids.get(message.operation_id);
            const detail = document.createElement('small');
            const parent = versionById(operation.parent_id);
            const target = operation.parent_id === null ? 'Новая карточка' : versionName(parent);
            detail.textContent = `${target} · ${operation.error ?? operationStatus(operation)}`;
            item.append(detail);
        }
        return item;
    }));
    if (shouldScroll) history.scrollTop = history.scrollHeight;
}

function renderChat() {
    const version = chatVersion();
    const operations = chatOperations();
    const question = currentQuestion();
    const key = `${state.studio}:draft:${version?.id ?? 'create'}`;
    if (question && !recall(key) && !draftImages(key).length) {
        const legacyKey = `${key}:${question.id}`;
        const legacyText = recall(legacyKey);
        const legacyImages = draftImages(legacyKey);
        if (legacyText || legacyImages.length) {
            remember(key, legacyText);
            saveDraftImages(key, legacyImages);
            remember(legacyKey, null);
            saveDraftImages(legacyKey, []);
        }
    }
    const last = operations.at(-1);
    const restored = question ? null : preserveFailedAnswer(last, key);
    if (key !== draftKey || restored !== null) {
        draftKey = key;
        commandInput.value = restored ?? recall(key) ?? '';
    }
    const active = operations.findLast(activeOperation);
    const target = version ? `Выбрана ${versionName(version).toLowerCase()}` : 'Новая карточка';
    el('chat-version').textContent = `${target}${last ? ` · ${operationStatus(last)}` : ''}`;
    el('command-label').textContent = question ? 'Ответ на уточнение' : 'Сообщение';
    commandInput.placeholder = question ? 'Введите ответ'
        : version ? 'Спросите о кадре или опишите правку'
        : state.source ? 'Опишите, как хотите показать товар'
        : 'Например, создай фото матовой белой кружки на деревянном столе';
    const imageActivity = version ? 'Готовлю правку' : 'Создаю изображение';
    setActivity('chat-processing', active ? (active.phase === 'image' ? imageActivity : 'Работаю над сообщением')
        : ['queued', 'running'].includes(version?.review) ? 'Оцениваю кадр' : '');
    const images = draftImages();
    const thumbnailKey = JSON.stringify([key, images, uploading, submitting]);
    if (thumbnailKey !== draftImagesKey) {
        draftImagesKey = thumbnailKey;
        showThumbnails(el('chat-attachments'), images, 'Вложение', uploading || submitting ? null : id => {
            saveDraftImages(key, draftImages(key).filter(image => image.id !== id));
            renderChat();
        });
    }
    el('attach-chat').disabled = uploading || submitting || images.length >= imageLimit;
    el('attach-chat').textContent = uploading === 'chat' ? 'Загружаю фото…' : 'Прикрепить фото';
    el('send').disabled = uploading || removingReference || submitting || versionPending();
    appendMessages(state.operations);
}

function preserveFailedAnswer(operation, key) {
    if (operation?.answer == null || !['failed', 'unknown'].includes(operation.status)) return null;
    const marker = `${key}:restored:${operation.id}`;
    if (recall(marker)) return null;
    remember(marker, true);
    const current = recall(key);
    if (current || draftImages(key).length) return null;
    const combined = [operation.command, operation.answer].filter(Boolean).join('\n');
    const draft = combined.length <= commandInput.maxLength ? combined : operation.answer;
    const images = [...new Map(state.messages.filter(message => message.operation_id === operation.id && ['command', 'answer'].includes(message.kind))
        .flatMap(message => message.images ?? []).map(image => [image.id, image])).values()];
    if (!draftImages(key).length) saveDraftImages(key, images.slice(-imageLimit));
    remember(key, draft);
    return draft;
}

function renderVersions() {
    const key = `${selectedId}:${state.versions.map(version => version.id).join(',')}`;
    if (key === versionsKey) return;
    versionsKey = key;
    el('versions').replaceChildren(...state.versions.map(version => {
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = versionName(version);
        button.setAttribute('aria-pressed', version.id === selectedId);
        button.addEventListener('click', () => selectVersion(version.id));
        return button;
    }));
}

function renderRemoved() {
    const key = state.removed.map(version => version.id).join(',');
    if (key === removedKey) return;
    removedKey = key;
    const group = el('removed-versions');
    group.hidden = !key;
    el('restore-buttons').replaceChildren(...state.removed.map(version => {
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = `Восстановить версию ${version.number}`;
        button.addEventListener('click', () => changeVisibility(version.id, false));
        return button;
    }));
}

function cardActionPending() {
    return uploading || removingReference || submitting || changingVisibility || creatingCard;
}

function renderCards() {
    const select = el('card-select');
    const key = state.cards.join(',');
    if (key !== cardsKey) {
        cardsKey = key;
        select.replaceChildren(...state.cards.map((id, index) => new Option(`Карточка ${index + 1}`, id)));
    }
    select.value = state.studio;
    select.hidden = state.cards.length < 2;
    select.disabled = cardActionPending();
    el('new-card').hidden = !state.source && !state.operations.length;
    el('new-card').disabled = cardActionPending();
}

function openCard(id) {
    const url = new URL(location.href);
    url.searchParams.set('studio', id);
    location.assign(url);
}

async function renderPreview(version) {
    if (!version) return;
    const key = version.url;
    if (key === previewKey) return;
    previewKey = key;
    paintedKey = '';
    canvas.hidden = true;
    el('result-empty').hidden = false;
    el('download').disabled = true;
    try {
        const image = await preparePreview(version);
        if (previewKey !== key) return;
        paintPreview(canvas, image, version);
        paintedKey = key;
        canvas.hidden = false;
        el('result-empty').hidden = true;
        el('download').disabled = false;
    } catch {
        if (previewKey !== key) return;
        previewKey = '';
        el('result-heading').textContent = 'Не удалось загрузить кадр';
        el('result-hint').textContent = 'Повторим загрузку автоматически';
    }
}

function render() {
    const version = selectedVersion();
    el('upload-area').hidden = Boolean(state.source);
    el('photo').disabled = Boolean(state.source) || uploading;
    el('photo').hidden = Boolean(state.source);
    el('source-image').hidden = !state.source;
    if (state.source && state.source !== lastSource) el('source-image').src = state.source;
    lastSource = state.source;
    el('card-attachments').hidden = !state.source;
    const references = state.references ?? [];
    const key = JSON.stringify([references, removingReference, Boolean(uploading)]);
    if (key !== referencesKey) {
        referencesKey = key;
        showThumbnails(el('card-reference-list'), references, 'Дополнительное фото',
            removingReference || uploading ? null : removeReference);
    }
    el('attach-card').hidden = references.length >= imageLimit;
    el('attach-card').disabled = uploading || removingReference;
    el('attach-card').textContent = uploading === 'card' ? 'Загружаю фото…' : 'Добавить фото и референсы';
    const creation = state.operations.filter(operation => operation.kind === 'generate');
    const latest = creation.findLast(operation => operation.phase === 'image');
    const generating = latest && activeOperation(latest);
    const editingImage = version && versionOperations().some(operation => activeOperation(operation) && operation.phase === 'image');
    setActivity('frame-processing', generating ? 'Создаю изображение' : editingImage ? 'Применяю правку' : '');
    el('photo-type-field').disabled = !state.source;
    el('photo-scene-field').disabled = !state.source;
    el('wish').disabled = !state.source;
    const background = state.background;
    const backgroundPreview = el('background-preview');
    el('uploaded-scene').hidden = !background;
    el('uploaded-scene-radio').disabled = !background;
    backgroundPreview.hidden = !background;
    if (background && backgroundPreview.getAttribute('src') !== background.url) backgroundPreview.src = background.url;
    el('upload-background').disabled = Boolean(uploading) || removingReference || submitting;
    el('upload-background').textContent = uploading === 'background' ? 'Загружаю фон…' : background ? 'Заменить' : 'Загрузить фон';
    el('generate').disabled = !state.source || uploading || removingReference || submitting || creation.some(activeOperation) || creatingCard;
    el('generation-status').textContent = latest ? (latest.error ?? statuses[latest.status]) : '';
    el('answer-creation').hidden = !creationQuestion();
    el('result-heading').textContent = version ? `Загружаем · ${versionName(version)}` : generating ? 'Готовим изображение' : 'Здесь будет карточка';
    el('result-hint').textContent = version ? '' : state.source ? 'Выберите оформление и нажмите «Создать»' : 'Загрузите фото или опишите товар в чате';
    el('chat-tab').disabled = false;
    el('open-chat').disabled = false;
    el('open-chat').textContent = version ? 'Уточнить в чате' : state.source ? 'Открыть чат с ИИ' : 'Создать в чате';
    el('add-text').hidden = !version;
    el('remove-version').hidden = !version;
    el('result-format').hidden = !version;
    el('versions-footer').hidden = !version;
    const reviewStatus = {
        queued: 'Оцениваю кадр…', running: 'Оцениваю кадр…',
        completed: 'Оценка кадра в чате', failed: 'Оценка кадра недоступна',
    }[version?.review];
    el('result-review').hidden = !reviewStatus;
    el('result-review').textContent = reviewStatus ?? '';
    el('remove-version').disabled = changingVisibility;
    if (version) {
        el('result-format').textContent = version.settings.format;
    } else {
        canvas.hidden = true;
        el('result-empty').hidden = false;
        previewKey = '';
        paintedKey = '';
    }
    renderVersions();
    renderRemoved();
    renderCards();
    renderPreview(version);
    if (currentTab === 'chat') renderChat();
}

function applySnapshot(next) {
    const isNew = !state || state.studio !== next.studio;
    if (!isNew && next.revision < state.revision) return;
    state = next;
    if (isNew) {
        applySettings(next.settings);
        selectedId = recall(`${next.studio}:selected`);
        creationTarget = recall(`${next.studio}:creation-target`);
    }
    if (creationTarget !== null) {
        const target = next.operations.find(operation => operation.id === creationTarget);
        if (!target || target.status === 'completed') setCreationTarget(null);
    }
    const newVersion = seenOperation && next.versions.find(version => version.operation_id === seenOperation.id);
    if (newVersion) {
        if (selectedId === seenOperation.selection && selectionEpoch === seenOperation.epoch) {
            selectedId = newVersion.id;
            remember(`${next.studio}:selected`, selectedId);
        }
    }
    reconcileDrafts(next);
    if (seenOperation) {
        const sent = next.operations.find(operation => operation.id === seenOperation.id);
        if (sent && ['completed', 'failed', 'unknown', 'question'].includes(sent.status)) {
            if (sent.status === 'question' && !seenOperation.inChat && selectedId === seenOperation.selection
                && selectionEpoch === seenOperation.epoch) {
                setCreationTarget(sent.id);
                switchTab('chat');
            }
            seenOperation = null;
        }
    }
    const awaited = recall(`${next.studio}:awaited`);
    if (awaited && next.operations.some(operation => operation.request_id === awaited.body.request_id)) {
        remember(`${next.studio}:awaited`, null);
    }
    if (!selectedVersion() && next.versions.length) {
        selectedId = next.versions.at(-1).id;
        remember(`${next.studio}:selected`, selectedId);
    }
    if (!next.versions.length) {
        selectedId = null;
        remember(`${next.studio}:selected`, null);
    }
    render();
    updateRealtime(next);
    clearTimeout(polling);
    const pending = next.operations.some(operation => ['queued', 'running'].includes(operation.status))
        || next.versions.some(version => ['queued', 'running'].includes(version.review));
    polling = setTimeout(refresh, pending || awaited ? 1200 : 6000);
}

function refresh() {
    if (refreshInFlight) {
        refreshQueued = true;
        return refreshInFlight;
    }
    refreshInFlight = api('state').then(applySnapshot).catch(error => {
        if (!state) displayError('workspace-error', error.message);
        clearTimeout(polling);
        polling = setTimeout(refresh, 2500);
    }).finally(() => {
        refreshInFlight = null;
        if (refreshQueued) {
            refreshQueued = false;
            return refresh();
        }
    });
    return refreshInFlight;
}

async function uploadFiles(files, purpose) {
    if (!files.length || !state || uploading || removingReference || submitting) return;
    const firstUpload = purpose === 'card' && !state.source;
    const key = draftKey;
    const available = purpose === 'chat' ? imageLimit - draftImages(key).length
        : imageLimit - (state.references?.length ?? 0) + Number(firstUpload);
    const errorId = purpose === 'chat' ? 'chat-error' : 'workspace-error';
    if (files.length > available) {
        displayError(errorId, available ? `Можно добавить ещё фото: ${available}.` : 'Достигнут лимит фотографий.');
        return;
    }
    uploading = purpose;
    render();
    displayError(errorId);
    try {
        for (const [index, file] of files.entries()) {
            const data = new FormData();
            data.append('photo', file);
            if (firstUpload && index === 0) {
                applySnapshot(await api('source', data));
                continue;
            }
            data.append('purpose', purpose);
            const image = await api('attachments', data);
            if (purpose === 'chat') saveDraftImages(key, [...draftImages(key), image]);
        }
    } catch (error) {
        displayError(errorId, error.message);
    } finally {
        if (purpose === 'card') await refresh();
        uploading = null;
        render();
    }
}

async function removeReference(id) {
    if (removingReference || uploading || submitting) return;
    removingReference = true;
    displayError('workspace-error');
    render();
    try {
        applySnapshot(await api('attachment-removal', { id }));
    } catch (error) {
        displayError('workspace-error', error.message);
    } finally {
        removingReference = false;
        render();
    }
}

async function submit(body, errorId) {
    if (submitting) return;
    submitting = true;
    const selection = selectedId;
    const epoch = selectionEpoch;
    const sentDraft = errorId === 'chat-error' ? draftKey : null;
    const key = `${state.studio}:awaited`;
    const signature = JSON.stringify(body);
    const awaiting = recall(key);
    body.request_id = awaiting?.signature === signature ? awaiting.body.request_id : crypto.randomUUID();
    remember(key, { signature, body });
    if (sentDraft) trackDraft(body.request_id, { draft: sentDraft, text: body.command, images: body.images });
    displayError(errorId);
    render();
    try {
        const operation = await api('operations', body);
        if (sentDraft) acknowledgeDraft(body.request_id);
        if (sentDraft && body.kind === 'generate' && creationTarget !== null && selectionEpoch === epoch) {
            setCreationTarget(operation.id);
        }
        seenOperation = { id: operation.id, selection, epoch, inChat: Boolean(sentDraft) };
        remember(key, null);
    } catch (error) {
        if (error.status && error.status < 500) {
            remember(key, null);
            if (sentDraft) trackDraft(body.request_id, null);
        }
        displayError(errorId, error.message);
    } finally {
        await refresh();
        submitting = false;
        render();
    }
}

settingsForm.addEventListener('change', event => {
    if (event.target.name === 'type') {
        const scene = settingsForm.elements.scene.value;
        showScenes(event.target.value, ['original', 'uploaded'].includes(scene) ? scene : '');
    }
});
el('custom-color').addEventListener('click', () => { el('custom-scene-radio').checked = true; });
el('custom-color').addEventListener('input', () => {
    el('custom-scene-radio').checked = true;
});
el('new-card').addEventListener('click', async () => {
    if (cardActionPending() || !state || (!state.source && !state.operations.length)) return;
    creatingCard = true;
    render();
    displayError('workspace-error');
    try {
        const card = await api('studios', {});
        openCard(card.studio);
    } catch (error) {
        creatingCard = false;
        render();
        displayError('workspace-error', error.message);
    }
});
el('card-select').addEventListener('change', event => {
    if (cardActionPending()) {
        event.target.value = state.studio;
        return;
    }
    openCard(event.target.value);
});
settingsForm.addEventListener('submit', event => {
    event.preventDefault();
    if (el('generate').disabled) return;
    submit({ kind: 'generate', settings: readSettings() }, 'workspace-error');
});
for (const [inputId, purpose] of [['photo', 'card'], ['card-references', 'card'], ['chat-images', 'chat']]) {
    el(inputId).addEventListener('change', event => {
        uploadFiles([...event.target.files], purpose);
        event.target.value = '';
    });
}
el('attach-card').addEventListener('click', () => el('card-references').click());
el('attach-chat').addEventListener('click', () => el('chat-images').click());
el('upload-background').addEventListener('click', () => el('background-input').click());
el('background-input').addEventListener('change', async event => {
    const [file] = event.target.files;
    event.target.value = '';
    if (!file || cardActionPending()) return;
    uploading = 'background';
    displayError('background-error');
    render();
    try {
        const data = new FormData();
        data.append('photo', file);
        applySnapshot(await api('background', data));
        el('uploaded-scene-radio').checked = true;
    } catch (error) {
        displayError('background-error', error.message);
    } finally {
        uploading = null;
        render();
    }
});
const uploadArea = el('upload-area');
uploadArea.addEventListener('dragover', event => {
    event.preventDefault();
    uploadArea.classList.add('is-dragging');
});
uploadArea.addEventListener('dragleave', () => uploadArea.classList.remove('is-dragging'));
uploadArea.addEventListener('drop', event => {
    event.preventDefault();
    uploadArea.classList.remove('is-dragging');
    uploadFiles([...event.dataTransfer.files], 'card');
});
el('settings-tab').addEventListener('click', () => switchTab('settings'));
el('chat-tab').addEventListener('click', () => switchTab('chat'));
el('open-chat').addEventListener('click', () => {
    if (selectedVersion()) setCreationTarget(null);
    switchTab('chat');
    commandInput.focus({ preventScroll: true });
});
el('answer-creation').addEventListener('click', () => {
    const question = creationQuestion();
    if (!question) return;
    setCreationTarget(question.id);
    displayError('chat-error');
    switchTab('chat');
    commandInput.focus({ preventScroll: true });
});
el('close-chat').addEventListener('click', () => {
    switchTab('settings');
    el('open-chat').focus({ preventScroll: true });
});
commandInput.addEventListener('input', () => remember(draftKey, commandInput.value || null));
el('chat-form').addEventListener('submit', async event => {
    event.preventDefault();
    const command = commandInput.value.trim();
    const images = draftImages().map(image => image.id);
    if ((!command && !images.length) || el('send').disabled) return;
    const question = currentQuestion();
    if (!question) {
        const target = chatVersion() ? { kind: 'edit', version: selectedId }
            : { kind: 'generate', settings: readSettings() };
        await submit({ ...target, command, images }, 'chat-error');
        return;
    }
    const selection = selectedId;
    const epoch = selectionEpoch;
    const sentDraft = draftKey;
    trackDraft(question.request_id, { draft: sentDraft, text: command, images, isAnswer: true });
    submitting = true;
    render();
    displayError('chat-error');
    try {
        const operation = await api('answer', { request_id: question.request_id, answer: command, images });
        acknowledgeDraft(question.request_id);
        seenOperation = { id: operation.id, selection, epoch, inChat: true };
    } catch (error) {
        if (error.status && error.status < 500) trackDraft(question.request_id, null);
        displayError('chat-error', error.message);
    }
    finally {
        await refresh();
        submitting = false;
        render();
    }
});

el('add-text').addEventListener('click', () => {
    setCreationTarget(null);
    switchTab('chat');
    commandInput.focus({ preventScroll: true });
    if (!currentQuestion() && !commandInput.value.trim()) {
        const prefix = 'Добавь надпись «';
        commandInput.value = `${prefix}»`;
        remember(draftKey, commandInput.value);
        commandInput.setSelectionRange(prefix.length, prefix.length);
    }
});

async function changeVisibility(version, removed) {
    if (changingVisibility) return;
    changingVisibility = true;
    if (removed && selectedId === version) selectionEpoch++;
    displayError('workspace-error');
    render();
    try {
        applySnapshot(await api('version-visibility', { version, removed }));
        if (removed) el('removed-versions').open = true;
    } catch (error) { displayError('workspace-error', error.message); }
    finally {
        changingVisibility = false;
        render();
    }
}

el('remove-version').addEventListener('click', () => changeVisibility(selectedId, true));
el('download').addEventListener('click', () => {
    const version = selectedVersion();
    if (version && paintedKey === version.url) {
        downloadPreview(canvas, `marketplace-card-${version.number}.png`);
    }
});
window.addEventListener('online', refresh);
document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
applySettings(null);
refresh();
