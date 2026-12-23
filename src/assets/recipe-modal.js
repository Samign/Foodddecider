// assets/recipe-modal.js
// The recipe view: opening a recipe (from a card, the pick card, a link or the back button),
// and everything you can do in it: save, share, fork, edit, delete, tick off ingredients.

import { handleEdit } from './edit-recipe.js';
import { escapeHtml, getRecipeImage, avatarUrl, getCourseName, formatMinutes } from './recipe-cards.js';
import { fetchRecipeById, parseJson, groupBySection } from './recipe-data.js';
import { toast } from './toast.js';
import { confirmDialog } from './dialog.js';
import { forkRecipe } from './fork-recipe.js';
import { api, requireLogin, copyText, bumpCount, plural } from './ui.js';
import { MEASURE_MODES, formatMeasure } from './measure.js';

// Only real web links become clickable: a saved "javascript:..." link would run on click
function safeHttpUrl(value) {
    try {
        const url = new URL(String(value), location.origin);
        return url.protocol === 'http:' || url.protocol === 'https:' ? url.href : null;
    } catch {
        return null;
    }
}

let overlay, expandedModal, expanded = false;
let current = null;          // the recipe on screen
let coverageNow = null;      // which ingredients the nutrition could count (for the "?" badges)

// How the ingredient list is shown: servings (scales every amount) and which measures
const MAX_SERVINGS = 99;
const MODE_KEY = 'fd-measure-mode';
const view = { servings: 1, base: 1, knownServings: false, mode: loadMode() };

function loadMode() {
    try {
        const saved = localStorage.getItem(MODE_KEY);
        return MEASURE_MODES.some(m => m.id === saved) ? saved : 'original';
    } catch { return 'original'; }
}
let openToken = 0;           // ignore slow answers for a recipe the user already left

const dialogOpen = () => Boolean(document.querySelector('dialog[open]'));

export function init() {
    overlay = document.getElementById('modal-overlay');
    expandedModal = document.getElementById('expanded-modal');
    if (!expandedModal) return; // page has no modal

    document.addEventListener('click', (e) => {
        // Outside the recipe = on the dark backdrop. Clicks in dialogs, toasts or menus opened
        // from the recipe (like "Add to list") are not "outside" and must not close it.
        if (expanded) {
            if (e.target === overlay && !dialogOpen()) history.back();
            return;
        }
        const saveButton = e.target.closest('.recipe-card .saves');
        const card = e.target.closest('.recipe-card');
        if (saveButton) {
            handleSave(parseInt(card.dataset.id));
        } else if (card) {
            openRecipe(parseInt(card.dataset.id));
        }
    });

    // Cards can be opened with the keyboard too
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && expanded && !dialogOpen()) history.back();
        const card = e.target.closest?.('.recipe-card');
        if (card && !expanded && (e.key === 'Enter' || e.key === ' ') && e.target === card) {
            e.preventDefault();
            openRecipe(parseInt(card.dataset.id));
        }
    });

    expandedModal.addEventListener('click', async (e) => {
        const target = e.target.closest('button, a, .ingredient-item');
        if (!target || !current) return;
        const id = current.id;

        if (target.classList.contains('close-button'))   return history.back();
        if (target.id === 'edit-recipe-button')         return handleEdit(id);
        if (target.id === 'delete-recipe-button')       return handleDelete(id);
        if (target.classList.contains('rv-save'))       return handleSave(id);
        if (target.classList.contains('rv-share'))      return shareRecipe(current);
        if (target.classList.contains('rv-plan'))       return planRecipe(current);
        if (target.classList.contains('rv-servings-btn')) return setServings(view.servings + Number(target.dataset.step));
        if (target.dataset.measure)                     return setMode(target.dataset.measure);
        if (target.id === 'fork-recipe-button') {
            if (await requireLogin('fork recipes and make your own version')) forkRecipe(id);
            return;
        }
        if (target.classList.contains('forked-from-link')) {
            e.preventDefault();
            return openRecipe(parseInt(target.dataset.id));
        }
        // Tap an ingredient to tick it off (the + button adds it to the shopping list instead)
        if (target.classList.contains('ingredient-item')) toggleIngredient(target);
    });

    expandedModal.addEventListener('keydown', (e) => {
        const item = e.target.closest('.ingredient-item');
        if (item && (e.key === 'Enter' || e.key === ' ') && e.target === item) {
            e.preventDefault();
            toggleIngredient(item);
        }
    });

    // After adding, editing or forking: show the result
    document.addEventListener('recipe:saved', (e) => {
        if (e.detail?.open && e.detail.id) openRecipe(e.detail.id);
    });

    // Direct link: /recipe/42
    const match = location.pathname.match(/\/recipe\/(\d+)/);
    if (match) {
        history.replaceState({ type: 'home' }, '', '/');
        openRecipe(parseInt(match[1]));
    }
}

/** Open a recipe and add it to the browser history, so Back closes it. */
export function openRecipe(id) {
    if (!id) return;
    if (expanded) history.replaceState({ type: 'recipe', slug: id }, '', `/recipe/${id}`);   // recipe -> recipe: one Back
    else pushRecipeState(id);
    expandRecipe(id);
}

function toggleIngredient(item) {
    const on = item.getAttribute('aria-pressed') !== 'true';
    item.setAttribute('aria-pressed', String(on));
    const icon = item.querySelector('.ingredient-checkbox');
    icon.classList.toggle('checked', on);
    icon.textContent = on ? 'check_circle' : 'circle';
}

function formatMacro(value) {
    if (value >= 10) return Math.round(value).toString();   
    if (value >= 1)  return value.toFixed(1);               
    return value.toFixed(1);                                
}

function renderMacroWheel(macrosContainer, ingredientMacrosJson, servings = 1) {
    macrosContainer.innerHTML = '';
    if (!ingredientMacrosJson) return null;

    const macros = typeof ingredientMacrosJson === 'string'
        ? JSON.parse(ingredientMacrosJson)
        : ingredientMacrosJson;

    if (!macros?.length) return null;

    const perServing = Math.max(1, servings || 1);

    const included = [];
    const skipped  = [];

    const totals = macros.reduce((t, macro) => {
        if (macro.calories_per_100g == null) {
            skipped.push(macro.ingredient_name);
            return t;
        }

        // The server works out the weight (includes/nutrition.php), the same way the cards and the
        // weekly plan do, so all three show the same numbers
        const grams = macro.grams == null ? null : Number(macro.grams);

        if (grams == null || isNaN(grams)) {
            skipped.push(macro.ingredient_name);
            return t;
        }

        included.push(macro.ingredient_name);
        const f = (grams / perServing) / 100;
        t.calories += macro.calories_per_100g * f;
        t.protein  += (macro.protein_per_100g ?? 0) * f;
        t.carbs    += (macro.carbs_per_100g   ?? 0) * f;
        t.fat      += (macro.fat_per_100g     ?? 0) * f;
        return t;
    }, { calories: 0, protein: 0, carbs: 0, fat: 0 });

    // Nothing matched the nutrition database: say so instead of drawing a ring of zeros
    const section = macrosContainer.closest('.macros');
    if (!included.length) {
        macrosContainer.innerHTML = '<p class="rv-muted">No nutrition data for these ingredients yet.</p>';
        return null;   // no "?" on every ingredient either: the note above already says it
    }
    section?.removeAttribute('hidden');

    const protKcal  = totals.protein * 4;
    const carbKcal  = totals.carbs   * 4;
    const fatKcal   = totals.fat     * 9;
    const totalKcal = protKcal + carbKcal + fatKcal;

    const protPct = totalKcal > 0 ? Math.round((protKcal / totalKcal) * 100) : 0;
    const carbPct = totalKcal > 0 ? Math.round((carbKcal / totalKcal) * 100) : 0;
    const fatPct  = totalKcal > 0 ? Math.round((fatKcal  / totalKcal) * 100) : 0;

    const RADIUS        = 38;
    const CIRCUMFERENCE = 2 * Math.PI * RADIUS;
    const GAP           = 3;

    const protArc = totalKcal > 0 ? Math.max(0, (protKcal / totalKcal) * CIRCUMFERENCE - GAP) : 0;
    const carbArc = totalKcal > 0 ? Math.max(0, (carbKcal / totalKcal) * CIRCUMFERENCE - GAP) : 0;
    const fatArc  = totalKcal > 0 ? Math.max(0, (fatKcal  / totalKcal) * CIRCUMFERENCE - GAP) : 0;

    const protOffset = 0;
    const carbOffset = -(protArc + GAP);
    const fatOffset  = -(protArc + GAP + carbArc + GAP);

    const cal  = Math.round(totals.calories);
    const prot = formatMacro(totals.protein);
    const carb = formatMacro(totals.carbs);
    const fat  = formatMacro(totals.fat);

    macrosContainer.innerHTML = `
        <div class="macro-ring-container">
            <svg class="macro-ring" viewBox="0 0 100 100">
                <circle cx="50" cy="50" r="${RADIUS}" class="macro-ring-background"></circle>
                <circle cx="50" cy="50" r="${RADIUS}" class="macro-ring-protein"
                    transform="rotate(-90 50 50)"
                    stroke-dasharray="${protArc} ${CIRCUMFERENCE}" stroke-dashoffset="${protOffset}"></circle>
                <circle cx="50" cy="50" r="${RADIUS}" class="macro-ring-carbs"
                    transform="rotate(-90 50 50)"
                    stroke-dasharray="${carbArc} ${CIRCUMFERENCE}" stroke-dashoffset="${carbOffset}"></circle>
                <circle cx="50" cy="50" r="${RADIUS}" class="macro-ring-fat"
                    transform="rotate(-90 50 50)"
                    stroke-dasharray="${fatArc} ${CIRCUMFERENCE}" stroke-dashoffset="${fatOffset}"></circle>
                <text x="50" y="48" text-anchor="middle" dominant-baseline="auto" class="macro-calories">${cal}</text>
                <text x="50" y="58" text-anchor="middle" dominant-baseline="auto" class="macro-calories-label">kcal / serving</text>
            </svg>
            <div class="macro-legend">
                <div class="macro-legend-item protein">
                    <span class="macro-label">Protein <span class="macro-pct">(${protPct}%)</span></span>
                    <span class="macro-value">${prot}g</span>
                </div>
                <div class="macro-legend-item carbs">
                    <span class="macro-label">Net Carbs <span class="macro-pct">(${carbPct}%)</span></span>
                    <span class="macro-value">${carb}g</span>
                </div>
                <div class="macro-legend-item fat">
                    <span class="macro-label">Fat <span class="macro-pct">(${fatPct}%)</span></span>
                    <span class="macro-value">${fat}g</span>
                </div>
            </div>
        </div>
    `;

    return {
        included: new Set(included),
        skipped:  new Set(skipped)
    };
}


export function pushRecipeState(id) {
    history.pushState({ type: 'recipe', slug: id }, '', `/recipe/${id}`);
}

function renderIngredients(ingredientsEl, recipeIngredients, recipeSections, coverage = null) {
    const ingredients = parseJson(recipeIngredients);

    if (!ingredients.length) {
        ingredientsEl.innerHTML = '<p class="rv-muted">No ingredients listed.</p>';
        return;
    }

    const groups = groupBySection(ingredients, parseJson(recipeSections));
    const factor = view.servings / view.base;

    ingredientsEl.innerHTML = renderGrouped(groups, ingredient => {
        const measure = formatMeasure(ingredient, factor, view.mode);
        const size    = ingredient.size ? ingredient.size + ' ' : '';
        const name    = ingredient.name;   // raw name for the coverage lookup
        const amount  = measure.text
            ? `<span class="ingredient-amount${measure.converted ? ' approx' : ''}"${measure.converted
                ? ' title="Converted with the ingredient\'s typical density, so roughly"' : ''}>${escapeHtml(measure.text)}</span> `
            : '';

        let badge = '';
        if (coverage?.skipped.has(name)) {
            badge = `<span class="ingredient-macro-badge skipped" title="Not counted in the nutrition (no data, or no amount to weigh)">
                        <span class="material-symbols-outlined">question_mark</span>
                     </span>`;
        }

        return `<div class="ingredient-item" role="button" tabindex="0" aria-pressed="false">
            <span class="material-symbols-outlined ingredient-checkbox" aria-hidden="true">circle</span>
            <p>${amount}${escapeHtml(size)}${escapeHtml(name)}</p>
            ${badge}
            <button type="button" class="ingredient-add-button" title="Add to shopping list" aria-label="Add ${escapeHtml(name)} to shopping list">
                <span class="material-symbols-outlined">add</span>
            </button>
        </div>`;
    });
}

// ── Servings and measures ────────────────────────────────────────────────────

/** A new recipe on screen: start at its own servings, keep the measures the user chose last time */
function resetScale(recipe) {
    const servings = Number(recipe.servings) || 0;
    view.knownServings = servings > 0;
    view.base = servings > 0 ? servings : 1;
    view.servings = view.base;
    renderScaleControls();
}

function setServings(value) {
    const next = Math.min(MAX_SERVINGS, Math.max(1, Math.round(value)));
    if (next === view.servings || !current) return;
    view.servings = next;
    rerenderIngredients();
}

function setMode(mode) {
    if (!MEASURE_MODES.some(m => m.id === mode) || mode === view.mode || !current) return;
    view.mode = mode;
    try { localStorage.setItem(MODE_KEY, mode); } catch { /* private mode: just this visit */ }
    rerenderIngredients();
}

/** Re-draw the list for new servings/measures, keeping what the cook already ticked off */
function rerenderIngredients() {
    const list = expandedModal.querySelector('.ingredient-list');
    const ticked = [...list.querySelectorAll('.ingredient-item')].map(item => item.getAttribute('aria-pressed') === 'true');
    renderIngredients(list, current.recipe_ingredients, current.recipe_ingredient_sections, coverageNow);
    list.querySelectorAll('.ingredient-item').forEach((item, i) => { if (ticked[i]) toggleIngredient(item); });
    renderScaleControls();
}

function renderScaleControls() {
    const q = sel => expandedModal.querySelector(sel);
    const scaled = view.servings !== view.base;
    const label = view.knownServings ? plural(view.servings, 'serving') : `${view.servings}× batch`;

    const value = q('.rv-servings-value');
    if (value) value.textContent = label;
    q('.rv-servings-btn[data-step="-1"]')?.toggleAttribute('disabled', view.servings <= 1);
    q('.rv-servings-btn[data-step="1"]')?.toggleAttribute('disabled', view.servings >= MAX_SERVINGS);

    const units = q('.rv-units');
    if (units && !units.children.length) {
        units.innerHTML = MEASURE_MODES.map(m =>
            `<button type="button" data-measure="${m.id}">${escapeHtml(m.label)}</button>`).join('');
    }
    units?.querySelectorAll('[data-measure]').forEach(b => {
        const on = b.dataset.measure === view.mode;
        b.setAttribute('aria-pressed', String(on));
        b.classList.toggle('selected', on);
    });

    // The header's "Serves" box follows the stepper
    const serves = q('.rv-serves-value');
    if (serves) serves.textContent = String(view.servings);

    // Amounts written inside the steps text can't be scaled: say so
    const note = q('.rv-steps-note');
    if (note) {
        note.hidden = !scaled;
        note.textContent = scaled
            ? `Ingredients are scaled to ${label}. Amounts mentioned in the steps are still for ${view.knownServings ? plural(view.base, 'serving') : 'the original batch'}.`
            : '';
    }
}

function renderGrouped(groups, renderItem) {
    return groups.map(group => {
        const heading = group.name
            ? `<h4 class="section-heading">${escapeHtml(group.name)}</h4>`
            : '';
        return heading + group.items.map(renderItem).join('');
    }).join('');
}

function renderSteps(stepsEl, recipe) {
    const steps = parseJson(recipe.recipe_steps);

    if (!steps.length) {
        stepsEl.innerHTML = '<p class="rv-muted">No steps listed.</p>';
        return;
    }

    const groups = groupBySection(steps, parseJson(recipe.recipe_step_sections));

    // Numbers start again at 01 in every section ("Sauce: 01, 02 … Pasta: 01, 02")
    stepsEl.innerHTML = renderGrouped(groups, (step, index) => {
        const n = String(index + 1).padStart(2, '0');
        return `<div class="flex rv-step">
            <div class="instruction-number-expanded">${escapeHtml(n)}</div>
            <p class="instruction-text">${escapeHtml(step.content)}</p>
        </div>`;
    });
}

// ── Header: who made it, numbers, buttons ────────────────────────────────────

function renderHeader(recipe) {
    const q = sel => expandedModal.querySelector(sel);

    q('.recipe-owner').innerHTML = `
        <a class="recipe-userinfo" href="/user/${encodeURIComponent(recipe.owner_username)}">
            <img class="owner-profile-pic" src="${avatarUrl(recipe.owner_username, recipe.owner_image)}"
                 data-fallback="${avatarUrl(recipe.owner_username, recipe.owner_image, '')}" alt="">
            <span>${ownerVerb(recipe)} <strong class="recipe-owner-username">${escapeHtml(recipe.owner_username)}</strong></span>
        </a>`;

    // Where the recipe comes from: the site, who wrote it, a link to the original
    const source = q('.recipe-source');
    const sourceHtml = sourceLine(recipe);
    source.hidden = !sourceHtml;
    source.innerHTML = sourceHtml;

    q('.recipe-title').textContent = recipe.title;
    q('.recipe-description').textContent = recipe.description || '';

    // Forked from another recipe: link to it (only sent when the original still exists and is visible)
    const forked = q('.recipe-forked-from');
    forked.hidden = !recipe.forked_from_id;
    forked.innerHTML = recipe.forked_from_id
        ? `<span class="material-symbols-outlined" aria-hidden="true">call_split</span>
           Forked from <a href="/recipe/${Number(recipe.forked_from_id)}" class="forked-from-link" data-id="${Number(recipe.forked_from_id)}">${escapeHtml(recipe.forked_from_title)}</a>
           ${recipe.forked_from_username ? `by ${escapeHtml(recipe.forked_from_username)}` : ''}`
        : '';

    const course = getCourseName(recipe);
    q('.course-type').textContent = course ? course[0].toUpperCase() + course.slice(1) : '';
    q('.views').textContent = plural(Number(recipe.view_count) || 0, 'view');
    q('.views').dataset.count = Number(recipe.view_count) || 0;
    q('.rv-saves').textContent = plural(Number(recipe.saves) || 0, 'save');
    q('.rv-saves').dataset.count = Number(recipe.saves) || 0;
    const forks = Number(recipe.fork_count) || 0;
    q('.rv-forks').textContent = forks ? plural(forks, 'fork') : '';
    q('.rv-forks').hidden = !forks;

    const hasPrep = Number(recipe.prep_time_minutes) > 0;
    const servings = Number(recipe.servings) || 0;
    q('.recipe-time').innerHTML = `
        ${hasPrep ? `<div class="recipe-time-section"><h5>Prep</h5><span>${formatMinutes(recipe.prep_time_minutes)}</span></div>` : ''}
        <div class="recipe-time-section"><h5>${hasPrep ? 'Total' : 'Time'}</h5><span>${formatMinutes(recipe.total_time_minutes)}</span></div>
        ${servings ? `<div class="recipe-time-section"><h5>Serves</h5><span class="rv-serves-value">${view.servings}</span></div>` : ''}`;

    q('.recipe-tags').innerHTML = parseJson(recipe.recipe_tags).map(t =>
        `<a href="/results?q=${encodeURIComponent(t.name)}" class="pill">${escapeHtml(t.name)}</a>`).join('');

    const link = safeHttpUrl(recipe.link);
    const share = `<button type="button" class="btn rv-share"><span class="material-symbols-outlined" aria-hidden="true">share</span>Share</button>`;
    const plan = `<button type="button" class="btn rv-plan" title="Add to your weekly plan"><span class="material-symbols-outlined" aria-hidden="true">calendar_add_on</span>Plan</button>`;
    q('.recipe-actions').innerHTML = recipe.is_owner
        ? `<button type="button" class="btn p" id="edit-recipe-button"><span class="material-symbols-outlined" aria-hidden="true">edit</span>Edit</button>
           ${plan}
           ${share}
           <button type="button" class="btn danger-quiet" id="delete-recipe-button"><span class="material-symbols-outlined" aria-hidden="true">delete</span>Delete</button>`
        : `${saveButtonHtml(recipe.is_saved)}
           ${plan}
           ${share}
           <button type="button" class="btn" id="fork-recipe-button"><span class="material-symbols-outlined" aria-hidden="true">call_split</span>Fork</button>
           ${link ? `<a href="${escapeHtml(link)}" target="_blank" rel="noopener noreferrer nofollow" class="btn">
               <span class="material-symbols-outlined" aria-hidden="true">open_in_new</span>Original</a>` : ''}
           ${reportLink(recipe)}`;
}

// "Report": an email to the site's contact address about this recipe (EU Digital Services Act:
// anyone must be able to report illegal content). The address comes from <meta name="contact-email">.
function reportLink(recipe) {
    const to = document.querySelector('meta[name="contact-email"]')?.content;
    if (!to) return '';
    const page = `${location.origin}/recipe/${Number(recipe.id)}`;
    const subject = encodeURIComponent(`Report: recipe ${Number(recipe.id)}`);
    const body = encodeURIComponent(`Recipe: ${page}\n\nWhat is wrong with it, and why:\n\n`);
    return `<a class="btn danger-quiet" href="mailto:${escapeHtml(to)}?subject=${subject}&body=${body}">
               <span class="material-symbols-outlined" aria-hidden="true">flag</span>Report</a>`;
}

// An imported recipe is someone else's: its owner archived it (and maybe changed it), they didn't write it
function ownerVerb(recipe) {
    if (!recipe.imported_at) return 'by';
    return wasAdapted(recipe) ? 'Archived and adapted by' : 'Archived by';
}

// Saved changes after the import (the import itself is not an edit)
function wasAdapted(recipe) {
    if (!recipe.edited_at) return false;
    if (!recipe.imported_at) return true;
    return new Date(recipe.edited_at) - new Date(recipe.imported_at) > 60 * 1000;
}

function hostName(url) {
    try { return new URL(url).hostname.replace(/^www\./, ''); } catch { return ''; }
}

// "From the book Salt, Fat, Acid, Heat by Samin Nosrat, p. 42"
function bookLine(recipe) {
    const author = recipe.original_author ? ` by ${escapeHtml(recipe.original_author)}` : '';
    const page = recipe.book_page ? `, ${/^\d/.test(recipe.book_page) ? 'p. ' : ''}${escapeHtml(recipe.book_page)}` : '';
    return `<span class="material-symbols-outlined" aria-hidden="true">menu_book</span>
        <span>From the book <cite class="recipe-source-book">${escapeHtml(recipe.book_title)}</cite>${author}${page}</span>`;
}

function sourceLine(recipe) {
    if (recipe.book_title) return bookLine(recipe);
    const link = safeHttpUrl(recipe.link);
    if (!link && !recipe.original_author) return '';
    const site = recipe.source_name || hostName(link);
    const siteHtml = link
        ? `<a href="${escapeHtml(link)}" target="_blank" rel="noopener noreferrer nofollow" class="recipe-source-link">${escapeHtml(site || 'original')}<span class="material-symbols-outlined" aria-hidden="true">open_in_new</span></a>`
        : '';
    const author = recipe.original_author ? `by ${escapeHtml(recipe.original_author)}` : '';
    const adapted = recipe.imported_at && wasAdapted(recipe)
        ? `<span class="recipe-source-adapted" title="${escapeHtml(recipe.owner_username)} changed this recipe after saving it">adapted</span>`
        : '';
    return `<span class="material-symbols-outlined" aria-hidden="true">menu_book</span>
        <span>Original recipe${siteHtml ? ' from ' + siteHtml : ''}${author ? (siteHtml ? ', ' : ' ') + author : ''}</span>${adapted}`;
}

function saveButtonHtml(saved) {
    return `<button type="button" class="btn p rv-save" aria-pressed="${saved}">
        <span class="material-symbols-outlined" aria-hidden="true">bookmark</span>${saved ? 'Saved' : 'Save'}</button>`;
}

// ── Opening and closing ──────────────────────────────────────────────────────

export async function expandRecipe(recipeId) {
    if (!expandedModal) return;   // page without a recipe view
    const token = ++openToken;
    expanded = true;
    expandedModal.classList.add('is-loading');
    expandedModal.classList.remove('hidden');
    overlay.classList.remove('hidden');

    let recipe;
    try {
        recipe = await fetchRecipeById(recipeId);
        if (!recipe) throw new Error('This recipe doesn’t exist any more, or it’s private.');
    } catch (error) {
        if (token !== openToken) return;
        toast.error(error.message || 'Could not open the recipe');
        if (history.state?.type === 'recipe') history.back(); else closeRecipe();
        return;
    }
    if (token !== openToken) return;   // the user opened another recipe or closed this one meanwhile

    current = recipe;
    document.title = `${recipe.title} - FoodDecider`;

    resetScale(recipe);
    expandedModal.querySelector('.macros').hidden = false;
    const coverage = coverageNow = renderMacroWheel(expandedModal.querySelector('.macro-list'), recipe.ingredient_macros, recipe.servings);
    renderIngredients(expandedModal.querySelector('.ingredient-list'), recipe.recipe_ingredients, recipe.recipe_ingredient_sections, coverage);
    renderSteps(expandedModal.querySelector('.steps'), recipe);
    renderHeader(recipe);
    expandedModal.querySelector('.expanded-recipe-image').innerHTML = getRecipeImage(recipe);

    expandedModal.classList.remove('is-loading');
    expandedModal.scrollTop = 0;
    expandedModal.querySelector('.close-button')?.focus({ preventScroll: true });

    // Count the view, and show it right away when it counted (once per person)
    api('/api/recipes/register_view.php', { method: 'POST', json: { recipe_id: recipe.id } })
        .then(result => {
            if (result.counted && current?.id === recipe.id) {
                bumpCount(expandedModal.querySelector('.views'), 1, { format: n => plural(n, 'view') });
            }
        })
        .catch(() => { /* a missed view count isn't worth bothering anyone about */ });
}

export function closeRecipe() {
    if (!expandedModal) return;
    openToken++;
    expanded = false;
    current = null;
    expandedModal.classList.add('hidden');
    if (document.getElementById('login-modal')?.classList.contains('hidden') !== false) overlay.classList.add('hidden');
    document.title = 'FoodDecider';
}

// ── Actions ──────────────────────────────────────────────────────────────────

async function shareRecipe(recipe) {
    const url = `${location.origin}/recipe/${recipe.id}`;
    if (await copyText(url)) toast.success('Link copied. Paste it anywhere to share the recipe.');
    else toast.error('Could not copy. The link is ' + url);
}

async function handleDelete(recipeId) {
    if (!await confirmDialog({ title: 'Delete recipe', message: 'Delete the recipe and everything on it? This can’t be undone.', confirmText: 'Delete', danger: true })) return;

    try {
        await api('/api/recipes/delete_recipe.php', { method: 'POST', json: { recipe_id: recipeId } });
    } catch (error) {
        toast.error(error.message || 'Could not delete the recipe');
        return;
    }
    toast.success('Recipe deleted');
    document.dispatchEvent(new CustomEvent('recipe:deleted', { detail: { id: recipeId } }));
    history.back();
}

/**
 * Save / unsave, from a card's bookmark or the recipe view. Everything on screen changes at once;
 * if the server says no, it all goes back and the reason is shown.
 */
export async function handleSave(recipeId) {
    if (!await requireLogin('save recipes to your kitchen')) return;

    const cards = [...document.querySelectorAll(`.recipe-card[data-id="${recipeId}"] .saves`)];
    const viewButton = () => current?.id === recipeId ? expandedModal.querySelector('.rv-save') : null;
    const counter = current?.id === recipeId ? expandedModal.querySelector('.rv-saves') : null;
    const wasSaved = viewButton() ? viewButton().getAttribute('aria-pressed') === 'true'
                                  : cards[0]?.classList.contains('filled') ?? false;

    const show = (saved) => {
        cards.forEach(c => {
            c.classList.toggle('filled', saved);
            c.setAttribute('aria-pressed', String(saved));
        });
        viewButton()?.replaceWith(Object.assign(document.createElement('template'), { innerHTML: saveButtonHtml(saved) }).content);
    };

    show(!wasSaved);
    bumpCount(counter, wasSaved ? -1 : 1, { format: n => plural(n, 'save') });

    try {
        const result = await api('/api/recipes/save_recipe.php', { method: 'POST', json: { recipe_id: recipeId } });
        show(result.saved);                                     // the server's answer wins
        if (counter && result.saves != null) counter.textContent = plural(result.saves, 'save');
        toast.success(result.saved ? 'Saved to your kitchen' : 'Removed from your kitchen');
    } catch (error) {
        show(wasSaved);
        bumpCount(counter, wasSaved ? 1 : -1, { format: n => plural(n, 'save') });
        toast.error(error.message || 'Could not save the recipe');
    }
}

// ── Weekly plan ──────────────────────────────────────────────────────────────

async function planRecipe(recipe) {
    if (!await requireLogin('plan your week')) return;
    const { askPlanDay, addToPlan, dayName, parseDate } = await import('./plan-dialogs.js');
    const choice = await askPlanDay(recipe.title);
    if (!choice) return;
    try {
        const item = await addToPlan(recipe.id, choice.date, choice.servings);
        const when = dayName(parseDate(choice.date));
        if (document.getElementById('plan')) {            // on the plan page: show it there
            document.dispatchEvent(new CustomEvent('plan:added', { detail: item }));
            toast.success(`Added to ${when}`);
        } else {
            toast.success(`Added to your plan for ${when}`, { action: { label: 'See week', href: `/plan?week=${choice.date}` } });
        }
    } catch (error) {
        toast.error(error.message || 'Could not add it to your plan');
    }
}
