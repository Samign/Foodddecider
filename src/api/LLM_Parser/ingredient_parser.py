"""
Turns one ingredient line ("300g/10½oz pasta shells", "2 x 145g cans tuna", "2 msk olivolja")
into {"amount", "unit", "ingredient", "notes", "raw"} without asking a model.

Used two ways by recipe_parser_service.py:
  * on the page's own schema.org recipeIngredient lines (the most reliable source), and
  * to repair what the model returned when its amount/unit fields are messy
    (e.g. amount "300", unit "10½oz").

Units are normalised to the names the front end knows (recipe-modal.js WEIGHT_TO_G /
VOLUME_TO_ML / COUNT_UNITS), so nutrition can be counted.
"""

from __future__ import annotations

import html
import re
import unicodedata
from difflib import SequenceMatcher
from typing import Optional

# ── Units ────────────────────────────────────────────────────────────────────
# alias (lowercase) -> canonical unit. Longest aliases are tried first.
_UNIT_GROUPS = {
    # weight
    "g": ["g", "gr", "grs", "gram", "grams", "gramme", "grammes", "gramm"],
    "kg": ["kg", "kgs", "kilo", "kilos", "kilogram", "kilograms", "kilogramm"],
    "mg": ["mg", "milligram", "milligrams"],
    "oz": ["oz", "ounce", "ounces"],
    "lb": ["lb", "lbs", "pound", "pounds"],
    # volume
    "ml": ["ml", "millilitre", "millilitres", "milliliter", "milliliters", "mls"],
    "cl": ["cl", "centilitre", "centiliter"],
    "dl": ["dl", "decilitre", "deciliter"],
    "l": ["l", "litre", "litres", "liter", "liters", "ltr"],
    "tsp": ["tsp", "tsps", "teaspoon", "teaspoons", "tsk", "tl", "cdta", "c. à c.", "c.à.c", "cc", "t"],
    "tbsp": ["tbsp", "tbsps", "tbs", "tbl", "tablespoon", "tablespoons", "msk", "el", "cda", "c. à s.", "c.à.s", "T"],
    "krm": ["krm", "kryddmått"],
    "cup": ["cup", "cups", "c"],
    "fl_oz": ["fl oz", "fl. oz", "fl.oz", "floz", "fluid ounce", "fluid ounces"],
    "pint": ["pint", "pints", "pt"],
    # countable
    "pinch": ["pinch", "pinches", "nypa", "nypor"],
    "clove": ["clove", "cloves", "klyfta", "klyftor"],
    "slice": ["slice", "slices", "skiva", "skivor"],
    "can": ["can", "cans", "tin", "tins", "burk", "burkar"],
    "pack": ["pack", "packs", "packet", "packets", "pkg", "förp", "förpackning", "förpackningar", "paket", "påse", "påsar"],
    "bunch": ["bunch", "bunches", "knippe", "knippen"],
    "handful": ["handful", "handfuls", "näve", "nävar"],
    "sprig": ["sprig", "sprigs", "kvist", "kvistar"],
    "stick": ["stick", "sticks"],
    "head": ["head", "heads", "huvud", "kopf", "tête"],
    "portion": ["port", "port.", "portion", "portioner", "portions", "serving", "servings", "portionen"],
    "fillet": ["fillet", "fillets", "filé", "fileer", "filéer"],
    "piece": ["piece", "pieces", "pc", "pcs", "st", "stk", "stck", "stycken"],
}
# Case matters for a couple of aliases ("T" = tbsp, "t" = tsp in US cookbooks), the rest are matched lowercase.
_CASE_SENSITIVE = {"T", "t", "c", "C"}
UNIT_ALIASES: dict[str, str] = {}
for _canon, _aliases in _UNIT_GROUPS.items():
    for _a in _aliases:
        UNIT_ALIASES[_a if _a in _CASE_SENSITIVE else _a.lower()] = _canon

CANONICAL_UNITS = set(_UNIT_GROUPS)
METRIC_UNITS = {"g", "kg", "mg", "ml", "cl", "dl", "l"}
# "piece"/"st" carries no information for display: "2 st ägg" -> "2 ägg"
SILENT_UNITS = {"piece"}
# Packs whose weight is often written next to them: "1 burk (à 380 g)"
PACK_UNITS = {"can", "pack"}

_SIZE_WORDS = r"(?:small|medium|large|extra[- ]large|big|heaped|level|rounded|generous|good|liten|små|stor|stora|medelstor|medelstora|rågad|struken)"

# Sorted so "fl oz" is tried before "fl", "tbsp" before "t", etc.
_unit_alt = "|".join(sorted((re.escape(a) for a in UNIT_ALIASES), key=len, reverse=True))
# A unit ends at a word boundary, or a full stop ("tbsp.").
_UNIT_RE = rf"(?P<unit>{_unit_alt})\.?(?![a-zåäöéü])"

# ── Quantities ───────────────────────────────────────────────────────────────
_FRACTIONS = {"½": "1/2", "¼": "1/4", "¾": "3/4", "⅓": "1/3", "⅔": "2/3", "⅛": "1/8",
              "⅜": "3/8", "⅝": "5/8", "⅞": "7/8", "⅕": "1/5", "⅙": "1/6"}
# Longest form first: "1 1/2", then "1/2", then "1.5" (else "1/2 lök" stops at "1")
_NUM = r"\d+\s+\d+/\d+|\d+/\d+|\d+(?:[.,]\d+)?"
_QTY_RE = rf"(?P<qty>(?:{_NUM})(?:\s*(?:-|–|—|to|till|à|bis)\s*(?:{_NUM}))?)"
_WORD_QTY = {"a": "1", "an": "1", "one": "1", "two": "2", "three": "3", "four": "4", "five": "5",
             "six": "6", "half": "0.5", "half a": "0.5", "en": "1", "ett": "1", "två": "2", "tre": "3",
             "fyra": "4", "fem": "5", "sex": "6", "en halv": "0.5"}


def _clean(text: str) -> str:
    text = html.unescape(re.sub(r"<[^>]+>", " ", str(text or "")))
    for char, frac in _FRACTIONS.items():
        text = re.sub(rf"(\d){re.escape(char)}", rf"\1 {frac}", text)   # "10½" -> "10 1/2"
        text = text.replace(char, frac)
    text = text.replace("⁄", "/").replace(" ", " ")
    text = re.sub(r"(?<=\d)\s*[x×]\s*(?=\d)", " x ", text)               # "2x145g" -> "2 x 145g"
    text = re.sub(r"^[\s•\-*–·▢☐]+", "", text)                           # bullet points
    return re.sub(r"\s+", " ", text).strip()


def _number(qty: str) -> Optional[float]:
    """'1 1/2' -> 1.5, '0,5' -> 0.5, '2-3' -> 2 (the lower bound)."""
    if not qty:
        return None
    first = re.split(r"\s*(?:-|–|—|to|till|à|bis)\s*", qty.strip())[0].replace(",", ".")
    m = re.fullmatch(r"(\d+)\s+(\d+)/(\d+)", first)
    if m:
        return int(m[1]) + int(m[2]) / int(m[3]) if int(m[3]) else None
    m = re.fullmatch(r"(\d+)/(\d+)", first)
    if m:
        return int(m[1]) / int(m[2]) if int(m[2]) else None
    try:
        return float(first)
    except ValueError:
        return None


def format_amount(value: Optional[float]) -> Optional[str]:
    if value is None:
        return None
    rounded = round(value, 3)
    return str(int(rounded)) if rounded == int(rounded) else str(rounded).rstrip("0")


def canonical_unit(unit: Optional[str]) -> Optional[str]:
    """'Tablespoons' -> 'tbsp', 'fl oz' -> 'fl_oz', 'st' -> 'piece'; unknown -> None."""
    if not unit:
        return None
    u = re.sub(r"\s+", " ", str(unit).strip().rstrip("."))
    if u in CANONICAL_UNITS:
        return u
    return UNIT_ALIASES.get(u) or UNIT_ALIASES.get(u.lower())


def _measure_at(text: str, pos: int = 0):
    """Match 'QTY UNIT' at text[pos:]. Returns (amount, unit, end) or None."""
    m = re.compile(rf"\s*{_QTY_RE}\s*(?:{_SIZE_WORDS}\s+)?{_UNIT_RE}", re.I).match(text, pos)
    if not m:
        return None
    unit = canonical_unit(m["unit"]) if m["unit"] not in _CASE_SENSITIVE else UNIT_ALIASES[m["unit"]]
    return _number(m["qty"]), unit, m.end()


def _split_name_notes(rest: str) -> tuple[str, Optional[str]]:
    rest = re.sub(r"^(?:of|av)\s+", "", rest.strip(" ,;:-"), flags=re.I)
    notes = []
    # trailing "(about 2 cups)" / "(optional)"
    while True:
        m = re.search(r"\s*\(([^()]*)\)\s*$", rest)
        if not m:
            break
        notes.insert(0, m[1].strip())
        rest = rest[:m.start()].strip()
    if ", " in rest:
        rest, tail = rest.split(", ", 1)
        notes.insert(0, tail.strip())
    name = rest.strip(" ,;:-")
    note = ", ".join(n for n in notes if n) or None
    return (name[:1].upper() + name[1:]) if name else name, note


def parse_ingredient_line(line: str) -> Optional[dict]:
    """One line -> dict, or None when the line is empty."""
    # Some sites send "a" + combining ring instead of "å", or &auml;: make it one plain character,
    # or Swedish words like "fläsk" never match anything later on
    line = unicodedata.normalize("NFC", html.unescape(str(line or "")))
    text = _clean(line)
    if not text:
        return None
    # What the user sees when editing: the line as the page wrote it (keeps "½")
    raw = re.sub(r"\s+", " ", html.unescape(re.sub(r"<[^>]+>", " ", str(line)))).strip().lstrip("•-*–·▢☐ ")
    amount: Optional[float] = None
    unit: Optional[str] = None
    extra_notes: list[str] = []

    # "a pinch of salt", "one large onion", "en nypa salt"
    word = re.match(r"(?P<w>half an?|half|an?|one|two|three|four|five|six|en halv|en|ett|två|tre|fyra|fem|sex)\s+(?=\S)", text, re.I)
    if word and not re.match(r"\d", text):
        after = text[word.end():]
        unit_m = re.match(rf"(?:{_SIZE_WORDS}\s+)?{_UNIT_RE}", after, re.I)
        if unit_m or word["w"].lower() not in ("a", "an", "en", "ett"):
            text = _WORD_QTY[word["w"].lower()] + " " + after

    # "2-3 tbsp": the amount is the lower bound, the range is kept in the notes
    lead = re.match(rf"\s*{_QTY_RE}", text, re.I)
    range_text = lead["qty"] if lead and re.search(r"\d\s*(?:-|–|—|to|till|à|bis)\s*\d", lead["qty"]) else None

    first = _measure_at(text)
    measure_text = text[:first[2]].strip() if first else None     # "1 burk", as the page wrote it
    if first:
        amount, unit, end = first
        rest = text[end:]
        # Dual measure: "300g/10½oz", "1 cup (240ml)", "700ml / 1¼ pint"
        second = re.match(r"\s*(?:/|\(|or|eller)\s*", rest, re.I)
        if second:
            other = _measure_at(rest, second.end())
            if other:
                close = re.match(r"\s*\)", rest[other[2]:])
                rest = rest[other[2] + (close.end() if close else 0):]
                if other[1] in METRIC_UNITS and unit not in METRIC_UNITS:
                    amount, unit = other[0], other[1]
    else:
        m = re.match(rf"\s*{_QTY_RE}\s*", text, re.I)
        if m:
            amount = _number(m["qty"])
            rest = text[m.end():]
            # "2 x 145g cans tuna" -> 290 g tuna, notes "2 x 145g cans"
            pack = re.match(r"x\s*", rest, re.I)
            inner = _measure_at(rest, pack.end()) if pack else None
            if inner and amount is not None and inner[0] is not None:
                inner_end = inner[2]
                # "2 x 200g/7oz cans": skip the second measure before the container word
                dual = re.match(r"\s*(?:/|\()\s*", rest[inner_end:])
                if dual:
                    other = _measure_at(rest, inner_end + dual.end())
                    if other:
                        close = re.match(r"\s*\)", rest[other[2]:])
                        inner_end = other[2] + (close.end() if close else 0)
                container = re.match(rf"\s*(?:{_unit_alt})\b\.?", rest[inner_end:], re.I)
                tail = rest[inner_end + (container.end() if container else 0):]
                desc = rest[pack.end():inner_end + (container.end() if container else 0)].strip()
                extra_notes.append(re.sub(r"(?<=\d)\s+(?=[a-zA-Z])", "", desc))   # "145g cans": the count is in the amount
                amount, unit, rest = amount * inner[0], inner[1], tail
            else:
                # "2 (400g) cans chickpeas", "1 large onion", "3 garlic cloves"
                size_pack = re.match(rf"\(\s*{_QTY_RE}\s*-?\s*{_UNIT_RE}\s*\)\s*", rest, re.I)
                if size_pack:
                    extra_notes.append(size_pack.group(0).strip(" ()"))
                    rest = rest[size_pack.end():]
                    cont = re.match(rf"{_UNIT_RE}\s*", rest, re.I)
                    if cont:
                        unit = canonical_unit(cont["unit"])
                        rest = rest[cont.end():]
        else:
            rest = text

    # "198g can sweetcorn", "400 g tin chopped tomatoes": the container is a note, not part of the food
    if unit in METRIC_UNITS or unit in ("oz", "lb"):
        holder = re.match(r"\s*(?P<c>cans?|tins?|jars?|packs?|packets?|bags?|tubs?|bottles?|cartons?|pots?|burkar?|förp(?:ackning)?|paket|påsar?)\b\.?\s*(?:of\s+)?", rest, re.I)
        if holder and rest[holder.end():].strip():
            extra_notes.append(f"{format_amount(amount)}{unit} {holder['c'].lower()}" if amount is not None else holder["c"].lower())
            rest = rest[holder.end():]

    if unit in SILENT_UNITS:
        unit = None
    if range_text and not extra_notes and _number(range_text) == amount:
        extra_notes.append(re.sub(r"\s*[-–—]\s*", "-", range_text) + (f" {unit.replace('_', ' ')}" if unit else ""))
    # "1 burk vita bönor (à 380 g)", "2 cans chickpeas (400 g each), drained", "2 burkar kokosmjölk à 400 ml":
    # the pack's weight is the real amount; the note keeps "1 burk" as the page wrote it
    pack_size = None
    if unit in PACK_UNITS:
        size_re = r"(?:à|á|a|each|per|ca\.?|about)?\s*(\d+(?:[.,]\d+)?)\s*(g|kg|ml|cl|dl|l)\b(?:\s*(?:each|styck|st))?"
        found = re.search(rf"\s*\(\s*{size_re}\s*\)", rest, re.I) or re.search(rf"\s+(?=à|á){size_re}", rest, re.I)
        if found:
            pack_size = (float(found[1].replace(",", ".")), canonical_unit(found[2]))
            rest = (rest[:found.start()] + rest[found.end():]).strip()
    name, notes = _split_name_notes(rest)
    if pack_size:
        extra_notes.append(measure_text or f"{format_amount(amount) or 1} {unit}")
        amount, unit = (amount or 1) * pack_size[0], pack_size[1]
    # "4 kycklingfiléer (4 filéer motsvarar ca 600 g)", "2 chicken breasts (about 300 g)": counted
    # things with their total weight in brackets -> use the weight
    if unit is None and amount is not None and notes:
        total = re.search(r"(?:motsvarar|motsvarande|totalt|total|ca\.?|cirka|about|approx\.?|roughly|=|≈)\s*(?:ca\.?\s*)?"
                          r"(\d+(?:[.,]\d+)?)\s*(g|kg)\b", notes, re.I)
        each = re.search(r"(?:^|\s)(?:à|á|each|per st|styck)\s*(?:ca\.?\s*)?(\d+(?:[.,]\d+)?)\s*(g|kg)\b", notes, re.I)
        if each:                                           # "2 avokador (à 150 g)" -> 300 g
            amount, unit = amount * float(each[1].replace(",", ".")), canonical_unit(each[2])
        elif total and not re.search(r"\b(each|styck|st\.?|per|à)\b", notes, re.I):
            amount, unit = float(total[1].replace(",", ".")), canonical_unit(total[2])
    if extra_notes:
        notes = ", ".join([notes] + extra_notes if notes else extra_notes)
    if not name:
        return None
    return {"ingredient": name, "amount": format_amount(amount), "unit": unit, "notes": notes, "raw": raw}


def is_section_heading(line: str) -> bool:
    """Some sites put 'For the sauce:' inside recipeIngredient."""
    t = _clean(line)
    return bool(t) and t.endswith(":") and not re.match(r"\d", t) and len(t) < 60


def _looks_clean(ing: dict) -> bool:
    """Model output we can keep as is: amount is a plain number, unit a known unit, nothing measured in the name."""
    amount, unit = ing.get("amount"), ing.get("unit")
    if amount not in (None, "") and not re.fullmatch(_QTY_RE, _clean(str(amount)), re.I):
        return False
    if unit not in (None, "") and canonical_unit(unit) is None:
        return False
    if re.match(r"\s*\d", str(ing.get("ingredient") or "")):
        return False
    return True


def repair_model_ingredient(ing: dict) -> dict:
    """Fix the model's {"ingredient","amount","unit","notes"}; re-parses the whole line when the fields are mixed up."""
    # The model sometimes leaves the amount empty and puts the page's whole line in the notes:
    # {"ingredient": "Fläskschnitzel", "notes": "4 fläskschnitzlar eller benfri kotlett"}. Read that line.
    if ing.get("amount") in (None, "") and not ing.get("unit"):
        for text in (ing.get("notes"), ing.get("raw")):
            if isinstance(text, str) and re.match(r"\s*(\d|[½¼¾⅓⅔⅛])", text):
                parsed = parse_ingredient_line(text)
                if parsed and parsed.get("amount"):
                    parsed["raw"] = build_raw(parsed)
                    return parsed
    if _looks_clean(ing):
        amount = _number(_clean(str(ing["amount"]))) if ing.get("amount") not in (None, "") else None
        unit = canonical_unit(ing.get("unit"))
        name = str(ing.get("ingredient") or "").strip()
        out = {"ingredient": name[:1].upper() + name[1:], "amount": format_amount(amount),
               "unit": None if unit in SILENT_UNITS else unit, "notes": (ing.get("notes") or None)}
    else:
        line = " ".join(str(p).strip() for p in (ing.get("amount"), ing.get("unit"), ing.get("ingredient")) if p)
        out = parse_ingredient_line(line) or {"ingredient": str(ing.get("ingredient") or ""), "amount": None,
                                              "unit": None, "notes": None}
        if ing.get("notes"):
            out["notes"] = ", ".join(n for n in (out.get("notes"), ing["notes"]) if n)
    out["raw"] = build_raw(out)
    return out


def build_raw(ing: dict) -> str:
    unit = ing.get("unit")
    main = " ".join(str(p).strip() for p in (ing.get("amount"), unit.replace("_", " ") if unit else None,
                                             ing.get("ingredient")) if p)
    notes = (ing.get("notes") or "").strip()
    return f"{main}, {notes}" if notes else main


def _similar(a: str, b: str) -> float:
    a, b = a.lower(), b.lower()
    if a and b and (a in b or b in a):
        return 1.0
    return SequenceMatcher(None, a, b).ratio()


def ingredients_from_page(lines: list, model_sections: list) -> list:
    """The page's recipeIngredient lines, parsed, grouped under the model's section titles.

    lines:          schema.org recipeIngredient (complete and exact, but has no sections)
    model_sections: [{"title", "ingredients": [{"ingredient", ...}]}] from the model (has sections, may be sloppy)
    """
    parsed: list[tuple[Optional[str], dict]] = []      # (heading from the page itself, ingredient)
    heading = None
    for line in lines or []:
        if not isinstance(line, str):
            continue
        if is_section_heading(line):
            heading = _clean(line).rstrip(":").strip()
            continue
        ing = parse_ingredient_line(line)
        if ing:
            parsed.append((heading, ing))
    if not parsed:
        return []

    titled = [s for s in model_sections or [] if s.get("ingredients")]
    use_model_titles = len(titled) > 1 and not any(h for h, _ in parsed)

    if not use_model_titles:
        sections: list[dict] = []
        for head, ing in parsed:
            if not sections or sections[-1]["title"] != head:
                sections.append({"title": head, "ingredients": []})
            sections[-1]["ingredients"].append(ing)
        return sections

    # Put each page line under the section of the model ingredient it most resembles.
    # Sections only move forward, the page lists them in order.
    sections = [{"title": s.get("title") or None, "ingredients": []} for s in titled]
    current = 0
    for _, ing in parsed:
        best, best_score = current, 0.0
        for idx in range(current, len(titled)):
            for m in titled[idx]["ingredients"]:
                score = _similar(ing["ingredient"], str(m.get("ingredient") or ""))
                if score > best_score + 0.05:
                    best, best_score = idx, score
        if best_score >= 0.6:
            current = best
        sections[current]["ingredients"].append(ing)
    return [s for s in sections if s["ingredients"]]
