// assets/plan-dialogs.js
// Dialogs for the weekly plan, built on the native <dialog> like dialog.js:
//   askPlanDay()     which day (and how many servings) to plan a recipe for  (recipe view "Plan")
//   pickRecipe()     search and choose a recipe to add to a day               (plan page "+ Add")
//   editGoals()      daily calories / protein / fiber goals
// Plus addToPlan(), the one place that sends "add" to the API.

import { api } from './ui.js';
import { escapeHtml, getRecipeImage } from './recipe-cards.js';

// ── Dates (local time, so "today" is the person's today) ──────────────────────

export const isoDate = d => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
export const parseDate = s => { const [y, m, d] = s.split('-').map(Number); return new Date(y, m - 1, d); };
export const addDays = (d, n) => new Date(d.getFullYear(), d.getMonth(), d.getDate() + n);
export const mondayOf = d => addDays(d, -((d.getDay() + 6) % 7));
export const today = () => { const t = new Date(); return new Date(t.getFullYear(), t.getMonth(), t.getDate()); };

export function dayName(d, style = 'long') {
    const diff = Math.round((d - today()) / 86400000);
    if (diff === 0) return 'Today';
    if (diff === 1) return 'Tomorrow';
    return d.toLocaleDateString('en-GB', { weekday: style });
}
export const shortDate = d => d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short' });

// ── Formatting nutrition ──────────────────────────────────────────────────────

export const fmtKcal = n => Math.round(n).toLocaleString('en-GB');
export const fmtGrams = n => `${Math.round(n)} g`;

/** "520 kcal  32 g protein  6 g fiber" as small chips, for given servings. Empty when unknown. */
export function nutritionChips(nutrition, servings = 1) {
    if (!nutrition || nutrition.kcal == null) return '<span class="nut-none">No nutrition data</span>';
    const partial = nutrition.matched < nutrition.total;
    const s = Number(servings) || 1;
    return `
        <span class="nut kcal" title="${partial ? 'Some ingredients have no data, so this is at least' : ''}">${partial ? '≥ ' : ''}${fmtKcal(nutrition.kcal * s)} kcal</span>
        <span class="nut protein">${fmtGrams((nutrition.protein ?? 0) * s)} protein</span>
        <span class="nut fiber">${fmtGrams((nutrition.fiber ?? 0) * s)} fiber</span>`;
}

// ── A small dialog helper ─────────────────────────────────────────────────────

function openPlanDialog(className, build) {
    return new Promise(resolve => {
        const dialog = document.createElement('dialog');
        dialog.className = `app-dialog plan-dialog ${className}`;
        let result = null;
        const done = (value) => { result = value; dialog.close(); };
        build(dialog, done);
        dialog.addEventListener('click', e => { if (e.target === dialog) dialog.close(); });
        dialog.addEventListener('close', () => { dialog.remove(); resolve(result); });
        document.body.append(dialog);
        dialog.showModal();
    });
}

function servingsStepper(initial = 1) {
    const wrap = document.createElement('div');
    wrap.className = 'stepper';
    wrap.innerHTML = `
        <button type="button" class="icon-btn" data-step="-0.5" aria-label="Fewer servings">−</button>
        <output aria-live="polite"></output>
        <button type="button" class="icon-btn" data-step="0.5" aria-label="More servings">+</button>`;
    let value = initial;
    const out = wrap.querySelector('output');
    const show = () => { out.textContent = `${value} ${value === 1 ? 'serving' : 'servings'}`; };
    wrap.addEventListener('click', e => {
        const step = e.target.closest('[data-step]');
        if (!step) return;
        value = Math.min(50, Math.max(0.5, value + Number(step.dataset.step)));
        show();
    });
    show();
    return { element: wrap, get value() { return value; } };
}

// ── "Plan" from the recipe view: which day? ──────────────────────────────────

/** Resolves { date: 'YYYY-MM-DD', servings } or null. Offers the next 14 days. */
export function askPlanDay(recipeTitle) {
    return openPlanDialog('plan-day-dialog', (dialog, done) => {
        const start = today();
        const days = Array.from({ length: 14 }, (_, i) => addDays(start, i));
        let chosen = isoDate(start);

        dialog.innerHTML = `
            <form method="dialog">
                <h2>Add to your week</h2>
                <p>${escapeHtml(recipeTitle)}</p>
                <div class="day-chips" role="radiogroup" aria-label="Day">
                    ${days.map((d, i) => `
                        <button type="button" class="chip" role="radio" data-date="${isoDate(d)}" aria-pressed="${i === 0}" aria-checked="${i === 0}">
                            <strong>${escapeHtml(dayName(d, 'short'))}</strong> <small>${escapeHtml(shortDate(d))}</small>
                        </button>`).join('')}
                </div>
                <div class="plan-dialog-row"><span>Servings</span><span class="stepper-slot"></span></div>
                <div class="app-dialog-actions">
                    <button type="button" data-cancel>Cancel</button>
                    <button type="submit" class="btn p">Add to plan</button>
                </div>
            </form>`;
        const stepper = servingsStepper(1);
        dialog.querySelector('.stepper-slot').replaceWith(stepper.element);

        dialog.querySelector('.day-chips').addEventListener('click', e => {
            const chip = e.target.closest('[data-date]');
            if (!chip) return;
            chosen = chip.dataset.date;
            dialog.querySelectorAll('[data-date]').forEach(c => {
                const on = c === chip;
                c.setAttribute('aria-pressed', String(on));
                c.setAttribute('aria-checked', String(on));
            });
        });
        dialog.querySelector('[data-cancel]').addEventListener('click', () => done(null));
        dialog.querySelector('form').addEventListener('submit', e => {
            e.preventDefault();
            done({ date: chosen, servings: stepper.value });
        });
    });
}

// ── "+ Add" on the plan page: which recipe? ──────────────────────────────────

/** Resolves { recipe, servings } or null. Searches the person's own, saved and public recipes. */
export function pickRecipe(dayLabel) {
    return openPlanDialog('plan-pick-dialog', (dialog, done) => {
        dialog.innerHTML = `
            <form method="dialog">
                <h2>Add to ${escapeHtml(dayLabel)}</h2>
                <input type="search" class="in-t" placeholder="Search recipes" aria-label="Search recipes" autocomplete="off">
                <ul class="pick-list" role="listbox" aria-label="Recipes"><li class="rv-muted">Loading…</li></ul>
                <div class="plan-dialog-row"><span>Servings</span><span class="stepper-slot"></span></div>
                <div class="app-dialog-actions"><button type="button" data-cancel>Close</button></div>
            </form>`;
        const stepper = servingsStepper(1);
        dialog.querySelector('.stepper-slot').replaceWith(stepper.element);
        const list = dialog.querySelector('.pick-list');
        const search = dialog.querySelector('input');
        let recipes = [];
        let timer = 0, req = 0;

        const render = () => {
            list.innerHTML = recipes.length
                ? recipes.map(r => `
                    <li>
                        <button type="button" class="pick-item" data-id="${Number(r.id)}" role="option">
                            <span class="pick-thumb">${getRecipeImage(r, '_600')}</span>
                            <span class="pick-text">
                                <strong>${escapeHtml(r.title)}</strong>
                                <span class="pick-meta">${nutritionChips(r.nutrition)}</span>
                            </span>
                            ${r.is_mine ? '<small class="pick-tag">Yours</small>' : r.is_saved ? '<small class="pick-tag">Saved</small>' : ''}
                        </button>
                    </li>`).join('')
                : '<li class="rv-muted">No recipes match that. Try another word.</li>';
        };
        const load = async (q = '') => {
            const mine = ++req;
            try {
                const data = await api('/api/plan/plan.php', { query: { picker: 1, q } });
                if (mine !== req) return;
                recipes = data.recipes;
                render();
            } catch (error) {
                list.innerHTML = `<li class="rv-muted">${escapeHtml(error.message)}</li>`;
            }
        };

        search.addEventListener('input', () => {
            clearTimeout(timer);
            timer = setTimeout(() => load(search.value.trim()), 200);
        });
        list.addEventListener('click', e => {
            const item = e.target.closest('.pick-item');
            if (!item) return;
            const recipe = recipes.find(r => r.id === Number(item.dataset.id));
            if (recipe) done({ recipe, servings: stepper.value });
        });
        dialog.querySelector('[data-cancel]').addEventListener('click', () => done(null));
        load();
        setTimeout(() => search.focus(), 0);
    });
}

// ── Daily goals ──────────────────────────────────────────────────────────────

/** Resolves { kcal, protein, fiber } (numbers or null) or null when cancelled. */
export function editGoals(goals = {}) {
    return openPlanDialog('plan-goals-dialog', (dialog, done) => {
        const field = (key, label, unit, max) => `
            <label class="goal-field">
                <span>${label}</span>
                <span class="goal-input"><input type="number" name="${key}" min="0" max="${max}" step="1"
                    value="${goals[key] ?? ''}" placeholder="No goal" inputmode="numeric"><small>${unit}</small></span>
            </label>`;
        dialog.innerHTML = `
            <form method="dialog">
                <h2>Daily goals</h2>
                <p>Your plan shows each day against these. Leave one empty to skip it.</p>
                ${field('kcal', 'Calories', 'kcal', 20000)}
                ${field('protein', 'Protein', 'g', 1000)}
                ${field('fiber', 'Fiber', 'g', 500)}
                <div class="app-dialog-actions">
                    <button type="button" data-cancel>Cancel</button>
                    <button type="submit" class="btn p">Save goals</button>
                </div>
            </form>`;
        const form = dialog.querySelector('form');
        dialog.querySelector('[data-cancel]').addEventListener('click', () => done(null));
        form.addEventListener('submit', e => {
            e.preventDefault();
            if (!form.reportValidity()) return;
            const value = name => form.elements[name].value === '' ? null : Number(form.elements[name].value);
            done({ kcal: value('kcal'), protein: value('protein'), fiber: value('fiber') });
        });
        setTimeout(() => form.elements.kcal.focus(), 0);
    });
}

// ── Saving ───────────────────────────────────────────────────────────────────

export async function addToPlan(recipeId, date, servings = 1) {
    const data = await api('/api/plan/plan.php', { method: 'POST', json: { action: 'add', recipe_id: recipeId, plan_date: date, servings } });
    return data.item;
}
