// assets/plan.js: the weekly plan page (/plan). main.js loads it when #plan exists.
//
// The week comes from api/plan/plan.php. Everything you do (add, servings, cooked, move,
// remove) shows at once and the totals recount on the spot; the server is told in the
// background and the change is undone (with a message) if it says no.

import { toast } from './toast.js';
import { api, openLogin, onLongPress, plural } from './ui.js';
import { escapeHtml, getRecipeImage } from './recipe-cards.js';
import { openRecipe } from './recipe-modal.js';
import { confirmDialog } from './dialog.js';
import {
    isoDate, parseDate, addDays, mondayOf, today, dayName, shortDate,
    fmtKcal, fmtGrams, nutritionChips, pickRecipe, editGoals, askPlanDay, addToPlan,
} from './plan-dialogs.js';

const METRICS = [
    { key: 'kcal',    label: 'Calories', unit: 'kcal', fmt: fmtKcal, short: n => `${fmtKcal(n)} kcal` },
    { key: 'protein', label: 'Protein',  unit: 'g',    fmt: n => Math.round(n), short: fmtGrams },
    { key: 'fiber',   label: 'Fiber',    unit: 'g',    fmt: n => Math.round(n), short: fmtGrams },
];

let root, daysEl, metricsEl, noteEl, labelEl;
let weekStart = mondayOf(today());
let items = [];
let goals = { kcal: null, protein: null, fiber: null };
let loadToken = 0;
let firstLoad = true;

export function init(element) {
    root = element;
    if (root.hasAttribute('data-guest')) {
        root.querySelector('#plan-login')?.addEventListener('click', () => openLogin('signup'));
        return;
    }
    daysEl = root.querySelector('#plan-days');
    metricsEl = root.querySelector('#plan-metrics');
    noteEl = root.querySelector('#plan-note');
    labelEl = root.querySelector('#week-label');

    // ?week=2026-11-30 keeps the week across reloads and makes it linkable
    const fromUrl = new URLSearchParams(location.search).get('week');
    if (/^\d{4}-\d{2}-\d{2}$/.test(fromUrl ?? '')) weekStart = mondayOf(parseDate(fromUrl));

    root.querySelector('.week-nav').addEventListener('click', e => {
        const b = e.target.closest('[data-week]');
        if (!b) return;
        const step = Number(b.dataset.week);
        weekStart = step === 0 ? mondayOf(today()) : addDays(weekStart, 7 * step);
        load();
    });
    root.querySelector('#plan-goals').addEventListener('click', changeGoals);
    root.querySelector('#plan-repeat').addEventListener('click', repeatLastWeek);

    daysEl.addEventListener('click', onDayClick);
    daysEl.addEventListener('change', onDayChange);
    initDragAndDrop();
    // Phones: hold a planned recipe to move it to another day
    onLongPress(daysEl, '.plan-item', item => moveItem(Number(item.dataset.id)));

    // Planned something from a recipe opened on this page: show it if it's in this week
    document.addEventListener('plan:added', e => {
        const item = e.detail;
        if (item && inThisWeek(item.plan_date)) { items.push(item); render(); }
    });

    load();
}

const inThisWeek = date => date >= isoDate(weekStart) && date <= isoDate(addDays(weekStart, 6));

async function load() {
    const token = ++loadToken;
    const start = isoDate(weekStart);
    history.replaceState(history.state, '', start === isoDate(mondayOf(today())) ? '/plan' : `/plan?week=${start}`);
    labelEl.textContent = weekLabel();
    daysEl.setAttribute('aria-busy', 'true');
    daysEl.classList.add('is-loading');

    try {
        const data = await api('/api/plan/plan.php', { query: { start } });
        if (token !== loadToken) return;
        items = data.items;
        goals = data.goals;
    } catch (error) {
        if (token !== loadToken) return;
        daysEl.innerHTML = `<div class="empty"><h3>Your week didn’t load</h3><p>${escapeHtml(error.message)}</p>
            <button type="button" class="btn" data-retry>Try again</button></div>`;
        daysEl.querySelector('[data-retry]').addEventListener('click', load);
        return;
    } finally {
        if (token === loadToken) {
            daysEl.classList.remove('is-loading');
            daysEl.removeAttribute('aria-busy');
        }
    }
    render();
    // Phones show one day per row: start at today instead of last Monday
    if (firstLoad && matchMedia('(max-width: 760px)').matches) {
        daysEl.querySelector('.plan-day.is-today:not(:first-child)')?.scrollIntoView({ block: 'start' });
    }
    firstLoad = false;
}

function weekLabel() {
    const end = addDays(weekStart, 6);
    const thisWeek = isoDate(weekStart) === isoDate(mondayOf(today()));
    const range = `${shortDate(weekStart)} – ${shortDate(end)}`;
    return thisWeek ? `This week, ${range}` : range;
}

// ── Numbers ───────────────────────────────────────────────────────────────────

function itemTotals(item) {
    const n = item.nutrition;
    const s = Number(item.servings) || 1;
    return {
        kcal: (n?.kcal ?? 0) * s, protein: (n?.protein ?? 0) * s, fiber: (n?.fiber ?? 0) * s,
        partial: !n || n.kcal == null || n.matched < n.total,
    };
}

function sumTotals(list) {
    return list.reduce((t, item) => {
        const v = itemTotals(item);
        t.kcal += v.kcal; t.protein += v.protein; t.fiber += v.fiber;
        t.partial ||= v.partial;
        return t;
    }, { kcal: 0, protein: 0, fiber: 0, partial: false });
}

const percent = (value, goal) => goal ? Math.min(100, Math.round(value / goal * 100)) : 0;

// ── Drawing ───────────────────────────────────────────────────────────────────

function render() {
    renderSummary();
    const start = weekStart;
    daysEl.innerHTML = Array.from({ length: 7 }, (_, i) => dayHtml(addDays(start, i))).join('');
    fillMeters(daysEl);
}

// Meter widths are set here, not with style="width:..." in the HTML: the Content-Security-Policy
// forbids inline style attributes (style-src without 'unsafe-inline'); setting .style from script is allowed.
function fillMeters(root) {
    root.querySelectorAll('.meter > [data-pct]').forEach(bar => {
        bar.style.width = `${Math.max(0, Math.min(100, Number(bar.dataset.pct) || 0))}%`;
    });
}

function renderSummary() {
    const week = sumTotals(items);
    const plannedDays = new Set(items.map(i => i.plan_date)).size;
    const perDay = key => plannedDays ? week[key] / plannedDays : 0;

    metricsEl.innerHTML = METRICS.map(m => {
        const goal = goals[m.key];
        const avg = perDay(m.key);
        return `
            <div class="metric metric-${m.key}">
                <span class="metric-label">${m.label}</span>
                <strong class="metric-value">${m.fmt(week[m.key])}<small> ${m.unit}</small></strong>
                <span class="metric-sub" title="Average over the days that have something planned">${plannedDays ? `≈ ${m.short(avg)} / day` : 'Nothing planned yet'}</span>
                ${goal ? `
                    <span class="meter" role="meter" aria-valuemin="0" aria-valuemax="${goal}" aria-valuenow="${Math.round(avg)}"
                          aria-label="${m.label} per day against your goal">
                        <span data-pct="${percent(avg, goal)}"></span>
                    </span>
                    <span class="metric-goal">Goal ${m.short(goal)} a day</span>` : ''}
            </div>`;
    }).join('');
    fillMeters(metricsEl);

    const missing = items.filter(i => itemTotals(i).partial).length;
    noteEl.hidden = !missing;
    noteEl.textContent = missing
        ? `${plural(missing, 'planned recipe')} ${missing === 1 ? 'has' : 'have'} ingredients without nutrition data, so the real totals are a bit higher.`
        : '';
}

function dayHtml(date) {
    const iso = isoDate(date);
    const dayItems = items.filter(i => i.plan_date === iso);
    const totals = sumTotals(dayItems);
    const isToday = iso === isoDate(today());
    const isPast = date < today();

    const bars = dayItems.length ? METRICS.map(m => {
        const goal = goals[m.key];
        return `<span class="day-total day-${m.key}" title="${goal ? `${m.short(totals[m.key])} of ${m.short(goal)}` : ''}">
            ${m.short(totals[m.key])}
            ${goal ? `<span class="meter small"><span data-pct="${percent(totals[m.key], goal)}"></span></span>` : ''}
        </span>`;
    }).join('') : '';

    return `
        <section class="plan-day ${isToday ? 'is-today' : ''} ${isPast ? 'is-past' : ''}" data-date="${iso}" aria-label="${escapeHtml(dayName(date))} ${escapeHtml(shortDate(date))}">
            <header class="plan-day-head">
                <h2>${escapeHtml(isToday ? 'Today' : date.toLocaleDateString('en-GB', { weekday: 'long' }))}
                    <small>${escapeHtml(shortDate(date))}</small></h2>
                ${dayItems.length ? `<div class="day-totals">${bars}</div>` : ''}
            </header>
            <ul class="plan-items">
                ${dayItems.map(itemHtml).join('') || '<li class="plan-empty">Nothing planned</li>'}
            </ul>
            <button type="button" class="plan-add" data-add="${iso}">
                <span class="material-symbols-outlined" aria-hidden="true">add</span>Add a recipe
            </button>
        </section>`;
}

function itemHtml(item) {
    const s = Number(item.servings) || 1;
    return `
        <li class="plan-item ${item.cooked ? 'is-cooked' : ''}" data-id="${item.id}" draggable="true">
            <button type="button" class="plan-thumb" data-open="${item.recipe_id}" aria-label="Open ${escapeHtml(item.title)}">
                ${getRecipeImage(item, '_600')}
            </button>
            <div class="plan-item-text">
                <button type="button" class="plan-title" data-open="${item.recipe_id}">${escapeHtml(item.title)}</button>
                <div class="plan-nut">${nutritionChips(item.nutrition, s)}</div>
                <div class="plan-controls">
                    <span class="stepper small" aria-label="Servings">
                        <button type="button" class="icon-btn" data-servings="-0.5" aria-label="Fewer servings">−</button>
                        <output>${s} ${s === 1 ? 'serving' : 'servings'}</output>
                        <button type="button" class="icon-btn" data-servings="0.5" aria-label="More servings">+</button>
                    </span>
                    <label class="plan-cooked" title="Mark as cooked">
                        <input type="checkbox" data-cooked ${item.cooked ? 'checked' : ''}>
                        <span>Cooked</span>
                    </label>
                    <button type="button" class="icon-btn plan-remove" data-remove aria-label="Remove ${escapeHtml(item.title)} from the plan">
                        <span class="material-symbols-outlined" aria-hidden="true">close</span>
                    </button>
                </div>
            </div>
        </li>`;
}

// ── Doing things ──────────────────────────────────────────────────────────────

const findItem = el => items.find(i => i.id === Number(el.closest('.plan-item')?.dataset.id));

/** Change locally, redraw, send; on failure put it back. */
async function optimistic(change, undo, send, failText) {
    change();
    render();
    try {
        await send();
    } catch (error) {
        undo();
        render();
        toast.error(error.message || failText);
    }
}

async function onDayClick(e) {
    const add = e.target.closest('[data-add]');
    if (add) return addRecipeTo(add.dataset.add);

    const open = e.target.closest('[data-open]');
    if (open) return openRecipe(Number(open.dataset.open));

    const step = e.target.closest('[data-servings]');
    if (step) {
        const item = findItem(step);
        const before = Number(item.servings);
        const after = Math.min(50, Math.max(0.5, before + Number(step.dataset.servings)));
        if (after === before) return;
        return optimistic(
            () => { item.servings = after; },
            () => { item.servings = before; },
            () => api('/api/plan/plan.php', { method: 'POST', json: { action: 'update', id: item.id, servings: after } }),
            'Could not change the servings');
    }

    if (e.target.closest('[data-remove]')) {
        const item = findItem(e.target);
        const index = items.indexOf(item);
        await optimistic(
            () => { items.splice(index, 1); },
            () => { items.splice(index, 0, item); },
            () => api('/api/plan/plan.php', { method: 'POST', json: { action: 'remove', id: item.id } }),
            'Could not remove it');
        toast.info(`Removed ${item.title}`);
    }
}

function onDayChange(e) {
    if (!e.target.matches('[data-cooked]')) return;
    const item = findItem(e.target);
    const cooked = e.target.checked;
    optimistic(
        () => { item.cooked = cooked; },
        () => { item.cooked = !cooked; },
        () => api('/api/plan/plan.php', { method: 'POST', json: { action: 'update', id: item.id, cooked } }),
        'Could not save that');
}

async function addRecipeTo(date) {
    const d = parseDate(date);
    const choice = await pickRecipe(`${dayName(d)} ${shortDate(d)}`);
    if (!choice) return;

    // Show it straight away with the nutrition the picker already had
    const temp = {
        id: -Date.now(), recipe_id: choice.recipe.id, plan_date: date, servings: choice.servings, cooked: false,
        title: choice.recipe.title, image_base: choice.recipe.image_base, nutrition: choice.recipe.nutrition,
    };
    items.push(temp);
    render();
    try {
        const saved = await addToPlan(choice.recipe.id, date, choice.servings);
        Object.assign(temp, saved);
        render();
        toast.success(`Added to ${dayName(d)}`);
    } catch (error) {
        items.splice(items.indexOf(temp), 1);
        render();
        toast.error(error.message || 'Could not add it to the plan');
    }
}

function moveTo(item, date) {
    if (!item || item.plan_date === date) return;
    const before = item.plan_date;
    optimistic(
        () => { item.plan_date = date; },
        () => { item.plan_date = before; },
        () => api('/api/plan/plan.php', { method: 'POST', json: { action: 'update', id: item.id, plan_date: date } }),
        'Could not move it');
}

async function moveItem(id) {
    const item = items.find(i => i.id === id);
    if (!item) return;
    const choice = await askPlanDay(`Move "${item.title}" to…`);
    if (!choice) return;
    if (!inThisWeek(choice.date)) {
        // Moved out of the week on screen: it disappears here
        const index = items.indexOf(item);
        items.splice(index, 1);
        render();
        try {
            await api('/api/plan/plan.php', { method: 'POST', json: { action: 'update', id, plan_date: choice.date, servings: choice.servings } });
            toast.success(`Moved to ${dayName(parseDate(choice.date))} ${shortDate(parseDate(choice.date))}`);
        } catch (error) {
            items.splice(index, 0, item);
            render();
            toast.error(error.message || 'Could not move it');
        }
        return;
    }
    item.servings = choice.servings;
    moveTo(item, choice.date);
}

function initDragAndDrop() {
    let dragged = null;
    daysEl.addEventListener('dragstart', e => {
        const li = e.target.closest('.plan-item');
        if (!li) return;
        dragged = Number(li.dataset.id);
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain', String(dragged));
        li.classList.add('is-dragging');
    });
    daysEl.addEventListener('dragend', () => {
        dragged = null;
        daysEl.querySelectorAll('.is-dragging, .is-drop').forEach(el => el.classList.remove('is-dragging', 'is-drop'));
    });
    daysEl.addEventListener('dragover', e => {
        const day = e.target.closest('.plan-day');
        if (!day || dragged == null) return;
        e.preventDefault();
        daysEl.querySelectorAll('.is-drop').forEach(el => el !== day && el.classList.remove('is-drop'));
        day.classList.add('is-drop');
    });
    daysEl.addEventListener('drop', e => {
        const day = e.target.closest('.plan-day');
        if (!day || dragged == null) return;
        e.preventDefault();
        moveTo(items.find(i => i.id === dragged), day.dataset.date);
    });
}

async function changeGoals() {
    const next = await editGoals(goals);
    if (!next) return;
    const before = goals;
    goals = next;
    renderSummary();
    render();
    try {
        await api('/api/plan/plan.php', { method: 'POST', json: { action: 'goals', ...next } });
        toast.success('Goals saved');
    } catch (error) {
        goals = before;
        render();
        toast.error(error.message || 'Could not save your goals');
    }
}

async function repeatLastWeek() {
    const from = isoDate(addDays(weekStart, -7));
    if (items.length && !await confirmDialog({
        title: 'Repeat last week',
        message: 'Last week’s recipes are added to this week, next to what’s already planned.',
        confirmText: 'Add them',
    })) return;
    try {
        const result = await api('/api/plan/plan.php', { method: 'POST', json: { action: 'copy_week', from_start: from, to_start: isoDate(weekStart) } });
        if (!result.copied) {
            toast.info('Last week had nothing planned');
            return;
        }
        toast.success(`Added ${plural(result.copied, 'recipe')} from last week`);
        load();
    } catch (error) {
        toast.error(error.message || 'Could not repeat last week');
    }
}
