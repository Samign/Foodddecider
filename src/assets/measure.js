// assets/measure.js
// Scaling an ingredient to another number of servings, and showing it in the measures the cook wants:
//   'original' - the recipe's own units (scaled; 1400 ml becomes 1.4 l)
//   'weight'   - grams/kg; volumes are weighed with the ingredient's density when we know it
//                (the database's, else a common value for flour, sugar, butter, milk...)
//   'volume'   - l / dl / tbsp / tsp; weights become volumes with the density when we know it
// Without a density nothing is guessed: the amount stays in its own kind of measure (made metric).
// Pure functions, no DOM: recipe-modal.js renders the result.

const WEIGHT_G = { mg: 0.001, g: 1, kg: 1000, oz: 28.3495, lb: 453.592 };
// Kitchen spoons are metric here (Swedish/EU msk = 15 ml, tsk = 5 ml, krm = 1 ml)
const VOLUME_ML = { ml: 1, cl: 10, dl: 100, l: 1000, krm: 1, tsp: 5, tbsp: 15, cup: 240, fl_oz: 29.57, pint: 568 };
// Shown with fractions (½ tbsp, 1¼ cup), the rest with decimals
const FRACTION_UNITS = new Set(['tsp', 'tbsp', 'cup', 'dl', 'krm', 'oz', 'lb', 'pint', 'fl_oz']);

export const MEASURE_MODES = [
    { id: 'original', label: 'As written' },
    { id: 'weight',   label: 'Grams' },
    { id: 'volume',   label: 'dl / tbsp' },
];

// When the database has no density for an ingredient: common pantry items, g per ml.
// Checked in order, so the specific names come before the general ones.
const FALLBACK_DENSITY = [
    [/powdered sugar|icing sugar|florsocker/, 0.5],
    [/brown sugar|farinsocker|muscovado/, 0.83],
    [/sugar|socker/, 0.85],
    [/self[- ]raising|plain flour|all[- ]purpose|flour|vetemjöl|mjöl/, 0.53],
    [/cocoa|kakao/, 0.42],
    [/rolled oats|oats|havregryn/, 0.41],
    [/\brice\b|\bris\b/, 0.85],
    [/honey|honung|syrup|sirap/, 1.4],
    [/butter|smör/, 0.91],
    [/\boil\b|olja/, 0.92],
    [/cream|grädde|crème fraîche|creme fraiche/, 1.0],
    [/milk|mjölk|yogh?urt|filmjölk/, 1.03],
    [/water|vatten|stock|buljong|broth/, 1.0],
    [/\bsalt\b/, 1.2],
    [/grated cheese|parmesan|riven ost/, 0.4],
    [/sweetcorn|\bcorn|majs/, 0.7],
    [/peas|ärtor/, 0.6],
    [/crème|creme|gräddfil/, 1.03],
    [/vinegar|vinäger|soy|soja|juice|saft|wine|\bvin\b/, 1.02],
    [/tomato|tomat|passata/, 1.03],
    [/baking powder|bakpulver|bicarbonate|baking soda|bikarbonat/, 0.9],
    [/spice|cumin|paprika|cinnamon|kanel|pepper|peppar|curry|oregano|thyme|timjan|chilli|chili/, 0.5],
];

export function densityOf(ingredient) {
    if (Number(ingredient.grams_per_ml) > 0) return Number(ingredient.grams_per_ml);
    const name = String(ingredient.name ?? '').toLowerCase();
    return FALLBACK_DENSITY.find(([re]) => re.test(name))?.[1] ?? null;
}

const unitKey = unit => (unit ?? '').toString().trim().toLowerCase().replace(/\s+/g, '_');
export const isWeight = unit => unitKey(unit) in WEIGHT_G;
export const isVolume = unit => unitKey(unit) in VOLUME_ML;

/** Grams in a metric weight unit that reads well: 1250 g -> 1.25 kg */
function weightFromGrams(grams) {
    return grams >= 1000 ? { amount: grams / 1000, unit: 'kg' } : { amount: grams, unit: 'g' };
}

/** Millilitres in the kitchen measure a person would use */
function volumeFromMl(ml) {
    if (ml >= 1000) return { amount: ml / 1000, unit: 'l' };
    if (ml >= 100)  return { amount: ml / 100,  unit: 'dl' };
    if (ml >= 15)   return { amount: ml / 15,   unit: 'tbsp' };
    return { amount: ml / 5, unit: 'tsp' };
}

/** Same unit family, bigger unit when it reads better (only metric g/ml, never changes the cook's spoons) */
function tidyMetric(amount, unit) {
    const u = unitKey(unit);
    if (u === 'g' && amount >= 1000)  return { amount: amount / 1000, unit: 'kg' };
    if (u === 'kg' && amount < 1)     return { amount: amount * 1000, unit: 'g' };
    if (u === 'ml' && amount >= 1000) return { amount: amount / 1000, unit: 'l' };
    if (u === 'l' && amount < 1)      return { amount: amount * 10, unit: 'dl' };
    return { amount, unit };
}

/**
 * ingredient: { amount, unit, grams_per_ml }   factor: new servings / recipe servings
 * Returns { amount, unit, converted } (amount null when the recipe gives none, e.g. "salt to taste").
 */
export function convertIngredient(ingredient, factor = 1, mode = 'original') {
    const unit = ingredient.unit || null;
    if (ingredient.amount == null || ingredient.amount === '' || !Number.isFinite(Number(ingredient.amount))) {
        return { amount: null, unit, converted: false };
    }
    const amount = Number(ingredient.amount) * factor;
    const u = unitKey(unit);
    const density = densityOf(ingredient);

    if (mode === 'weight') {
        if (u in WEIGHT_G) return { ...weightFromGrams(amount * WEIGHT_G[u]), converted: false };
        if (u in VOLUME_ML) {
            const ml = amount * VOLUME_ML[u];
            if (density) return { ...weightFromGrams(ml * density), converted: true };
            // can't weigh it without a density: leave it as written
        }
    }
    if (mode === 'volume') {
        if (u in VOLUME_ML) return { ...volumeFromMl(amount * VOLUME_ML[u]), converted: false };
        if (u in WEIGHT_G) {
            const grams = amount * WEIGHT_G[u];
            if (density) return { ...volumeFromMl(grams / density), converted: true };
            if (u === 'oz' || u === 'lb') return { ...weightFromGrams(grams), converted: false };
        }
    }
    return { ...tidyMetric(amount, unit), converted: false };          // 'original', and pieces in any mode
}

const GLYPHS = [[0, ''], [1 / 8, '⅛'], [1 / 4, '¼'], [1 / 3, '⅓'], [1 / 2, '½'], [2 / 3, '⅔'], [3 / 4, '¾'], [1, '']];
// Fractions a measuring set actually has: no "4¾ tbsp" or "⅔ dl"
const ALLOWED = {
    tbsp: ['', '½'],
    tsp:  ['', '⅛', '¼', '½', '¾'],
    krm:  ['', '½'],
    dl:   ['', '¼', '½', '¾'],
    cup:  ['', '¼', '⅓', '½', '⅔', '¾'],
};

/** 1.5 -> "1½", 0.333 -> "⅓", 435.2 -> "435", 1.25 (kg) -> "1.25" */
export function formatQuantity(amount, unit) {
    if (amount == null) return '';
    const u = unitKey(unit);
    const n = Math.abs(amount);

    if (u === '' || FRACTION_UNITS.has(u) || !(u in WEIGHT_G || u in VOLUME_ML)) {
        if (n >= 10) return String(Math.round(n));
        let whole = Math.floor(n);
        let best = GLYPHS[0];
        const allowed = ALLOWED[u] ?? ['', '¼', '⅓', '½', '⅔', '¾'];
        const glyphs = GLYPHS.filter(g => allowed.includes(g[1]) || g[0] === 1);
        for (const g of glyphs) if (Math.abs(n - whole - g[0]) < Math.abs(n - whole - best[0])) best = g;
        if (best[0] === 1) { whole += 1; best = GLYPHS[0]; }
        if (whole === 0 && !best[1]) return n > 0 ? '⅛' : '0';   // tiny, but not nothing
        return `${whole || ''}${best[1]}`;
    }

    // g, ml, kg, l: plain numbers rounded to what a scale or jug shows
    let rounded;
    if (u === 'kg' || u === 'l') rounded = Math.round(n * 100) / 100;
    else if (n >= 100) rounded = Math.round(n / 5) * 5;
    else if (n >= 10)  rounded = Math.round(n);
    else               rounded = Math.round(n * 10) / 10;
    return String(rounded);
}

export const unitLabel = unit => (unit ? String(unit).replace('_', ' ') : '');

/** "1½ tbsp" / "435 g" / "≈ 120 g" (weighed via density, so approximate) / "2" */
export function formatMeasure(ingredient, factor, mode) {
    const { amount, unit, converted } = convertIngredient(ingredient, factor, mode);
    const text = [converted ? '≈' : '', formatQuantity(amount, unit), unitLabel(unit)].filter(Boolean).join(' ');
    return { text, converted };
}
