"""
Reads ingredient and step SECTIONS ("Bröd", "Pulled chicken", "For the sauce") straight from a
recipe page's HTML, without the model.

Why: the page's structured data (schema.org recipeIngredient / recipeInstructions) is complete and
exact, but it's a flat list: the section headings only exist in the visible page. Asking the model to
put them back is unreliable with a small local model, so we look them up in the HTML instead:

  1. Find each structured-data line in the page ("1 burk vita bönor" in <li>1 burk <span>vita bönor</span></li>).
  2. The heading just above it in the page (an <h3>, a <strong>, a "group-title" class...) is its section.

Pages built with JavaScript (recept.se, Next.js / Nuxt / Vue sites) have no visible lists in the HTML
at all. Their data sits in JSON inside the page instead: <script type="application/json">,
__NEXT_DATA__, or a component attribute like <page-recipe :recipe="{...}">. There we look for a list
of groups ({"title": "Bröd", "ingredients": [...]}) whose sizes add up to the structured-data lines.

Steps written as "Hamburgerbröd: Sätt ugnen på..." carry their section in the text: see
steps_from_prefixes().

Pages without structured data: look for the ingredient / instruction blocks by their class or id
("ingredients", "recipe-ingredients", "instructions", "method", "gor-sa-har") and read lines and
headings from there.

Everything returns the same shape as the model output:
    [{"title": "Bröd" | None, "ingredients": [...]}]   and   [{"title": ..., "steps": [...]}]
"""

import json
import re
import unicodedata
from difflib import SequenceMatcher
from typing import Optional

from bs4 import BeautifulSoup, Tag

try:
    from .ingredient_parser import parse_ingredient_line, is_section_heading
except ImportError:
    from ingredient_parser import parse_ingredient_line, is_section_heading

HEADING_TAGS = {"h2", "h3", "h4", "h5", "h6"}
# Class or id words that mark a heading inside an ingredient / step list
# Whole class tokens only: "ingredient-group__title" is a heading, "ingredients-list-group__card" (a row) is not
HEADING_CLASS = re.compile(r"(?:^|[\s_-])(heading|header|title|subtitle|headline|group-?name|section-?name|rubrik|underrubrik)(?:$|[\s_-])", re.I)
# Headings that name the whole block, not a section of it ("Ingredienser", "Gör så här")
GENERIC_HEADINGS = re.compile(
    r"^(ingredien\w*|ingrediënten|zutaten|ingrédients|ingredientes|ainekset|ingredienser|du behöver|"
    r"you(?:'| wi)ll need|what you need|instructions?|method|directions?|preparation|steps?|how to make( it)?|"
    r"gör så här|så gör du|tillagning|instruktioner?|beskrivning|zubereitung|préparation|preparación|"
    r"bereiding|valmistus|fremgangsmåte|fremgangsmåde|portion\w*|servings?|nutrition|näringsvärde\w*)\b", re.I)
INGREDIENT_BLOCK = re.compile(r"ingredien|ingrediens|zutat|ainekse", re.I)
STEP_BLOCK = re.compile(r"instruction|method|direction|preparation|step|gor-sa-har|gorsahar|tillagning|"
                        r"instruktion|beskrivning|zubereitung|bereiding|valmistus|steg", re.I)
SKIP_TAGS = ["script", "style", "noscript", "nav", "footer", "header", "form", "button", "svg", "iframe"]


def _norm(text: str) -> str:
    """Comparable text: no accents differences in spacing, case, punctuation or bullets."""
    text = unicodedata.normalize("NFKC", text or "").lower().replace("\xa0", " ")
    text = re.sub(r"^[\s•·\-–*▪◦]+", "", text)
    text = re.sub(r"[^\w½¼¾⅓⅔%]+", " ", text)
    return re.sub(r"\s+", " ", text).strip()


def _similar(a: str, b: str) -> float:
    if not a or not b:
        return 0.0
    if a == b:
        return 1.0
    return SequenceMatcher(None, a, b).ratio()


def _own_text(el: Tag) -> str:
    return re.sub(r"\s+", " ", el.get_text(" ", strip=True))


def _looks_measured(text: str) -> bool:
    """'2 dl mjölk', '½ tsk salt': an ingredient line, never a heading."""
    parsed = parse_ingredient_line(text)
    return bool(parsed and (parsed.get("amount") or parsed.get("unit")))


def _attr_words(el: Tag) -> str:
    return " ".join(el.get("class") or []) + " " + (el.get("id") or "")


def _heading_text(el: Tag) -> Optional[str]:
    """The text if this element is a section heading inside a recipe list, else None."""
    text = _own_text(el)
    if not text or len(text) > 60 or re.match(r"\d", text):
        return None
    if el.name in HEADING_TAGS:
        pass
    elif el.name in ("strong", "b", "dt", "th", "caption", "legend"):
        # <p><strong>Bröd:</strong></p>: the strong is the whole paragraph
        parent = el.parent
        if parent is not None and _own_text(parent) != text:
            return None
    elif el.name in ("p", "div", "span", "li") and HEADING_CLASS.search(_attr_words(el)):
        if el.find(["li", "ul", "ol"]):
            return None
    elif el.name == "p" and text.endswith(":"):
        pass
    else:
        return None
    title = text.rstrip(":").strip()
    return title or None


def _body(soup: BeautifulSoup) -> BeautifulSoup:
    body = BeautifulSoup(str(soup), "html.parser")
    for tag in body(SKIP_TAGS):
        tag.decompose()
    return body


def _walk(root: Tag):
    """Elements in page order."""
    for el in root.descendants:
        if isinstance(el, Tag):
            yield el


def _assign_headings(root: Tag, targets: list[str], threshold: float) -> list[Optional[str]]:
    """For each target text (in order), the section heading above where it appears in the page.
    Returns one title (or None) per target; [] when the targets can't be found in the page."""
    wanted = [_norm(t) for t in targets]
    wanted_set = set(wanted)
    titles: list[Optional[str]] = [None] * len(wanted)
    found = [False] * len(wanted)
    heading: Optional[str] = None
    gap = 0                       # text blocks since the heading: a heading far above doesn't count
    next_i = 0

    for el in _walk(root):
        h = _heading_text(el)
        # A heading is never one of the lines themselves ("salt", "Riv osten" can be short and bold)
        if h is not None and _norm(h) not in wanted_set and not _looks_measured(h):
            heading = None if GENERIC_HEADINGS.match(h) else h
            gap = 0
            continue
        if el.name not in ("li", "p", "div", "span", "td", "dd"):
            continue
        text = _norm(_own_text(el))
        if not text:
            continue
        # Lines appear in order: look a few ahead so one missing line doesn't stop the rest
        hit = None
        for i in range(next_i, min(len(wanted), next_i + 4)):
            if not found[i] and (text == wanted[i] or _similar(text, wanted[i]) >= threshold):
                hit = i
                break
        if hit is None:
            # a leaf with real text that isn't one of ours, between heading and lines
            if not el.find(True) and len(text) > 25:
                gap += 1
            continue
        found[hit] = True
        titles[hit] = heading if gap < 4 else None
        next_i = hit + 1

    if sum(found) < max(2, len(wanted) // 2):
        return []
    # A line not found in the page goes with the line before it
    for i in range(len(titles)):
        if not found[i] and i > 0:
            titles[i] = titles[i - 1]
    return titles


# ── Sections from JSON embedded in the page ──────────────────────────────────

TITLE_KEYS = ("title", "name", "heading", "header", "label", "group_name", "groupName", "section", "section_title")
ING_KEY = re.compile(r"ingredient|items|lines|products", re.I)
STEP_KEY = re.compile(r"instruction|step|method|direction", re.I)


def _embedded_json(soup: BeautifulSoup) -> list:
    """Every JSON value found in script tags and in attributes (Vue/React props, data-page...)."""
    found = []
    for script in soup.find_all("script"):
        kind = (script.get("type") or "").lower()
        if "ld+json" in kind:
            continue
        text = (script.string or "").strip()
        if "json" in kind or script.get("id") == "__NEXT_DATA__":
            try:
                found.append(json.loads(text))
            except (ValueError, TypeError):
                pass
    for el in soup.find_all(True):
        for value in el.attrs.values():
            if isinstance(value, str) and len(value) > 200 and value.lstrip()[:1] in "{[":
                try:
                    found.append(json.loads(value))
                except ValueError:
                    pass
    return found


def _group_lists(data, key_re: re.Pattern, depth: int = 0):
    """Yield (groups, items_key): lists of dicts that each have a title and a list of items."""
    if depth > 12:
        return
    if isinstance(data, dict):
        for key, value in data.items():
            if isinstance(value, list) and len(value) >= 2 and all(isinstance(g, dict) for g in value):
                items_key = _items_key(value[0], key_re)
                if items_key and all(isinstance(g.get(items_key), list) for g in value):
                    if key_re.search(key) or key_re.search(items_key):
                        yield value, items_key
            yield from _group_lists(value, key_re, depth + 1)
    elif isinstance(data, list):
        for value in data[:200]:
            yield from _group_lists(value, key_re, depth + 1)


def _items_key(group: dict, key_re: re.Pattern) -> Optional[str]:
    lists = [k for k, v in group.items() if isinstance(v, list)]
    named = [k for k in lists if key_re.search(k)]
    return (named or lists or [None])[0]


def _group_title(group: dict) -> Optional[str]:
    for key in TITLE_KEYS:
        value = group.get(key)
        if isinstance(value, str) and value.strip() and len(value.strip()) <= 60:
            title = value.strip().rstrip(":")
            return None if GENERIC_HEADINGS.match(title) else title
    return None


def titles_from_embedded_json(soup: BeautifulSoup, count: int, key_re: re.Pattern) -> list[Optional[str]]:
    """One title per item (in order) when the page's JSON has groups holding exactly `count` items
    and at least one group has a title; else []."""
    if count < 2:
        return []
    best = None
    for data in _embedded_json(soup):
        for groups, items_key in _group_lists(data, key_re):
            sizes = [len(g[items_key]) for g in groups]
            if sum(sizes) != count or not any(_group_title(g) for g in groups):
                continue
            # sorted the way the page shows them, if the groups say so
            if all(isinstance(g.get("sort_order"), (int, float)) for g in groups):
                groups = sorted(groups, key=lambda g: g["sort_order"])
            titles = [t for g in groups for t in [_group_title(g)] * len(g[items_key])]
            if best is None or sum(1 for t in titles if t) > sum(1 for t in best if t):
                best = titles
    return best or []


# ── "Montering: Skiva avokadon..." ────────────────────────────────────────────

STEP_PREFIX = re.compile(r"^\s*([^\W\d_][\w'’&\- ]{1,38}?)\s*:\s+(\S.*)$", re.S)


def steps_from_prefixes(steps: list[str], first_title: Optional[str] = None) -> list[dict]:
    """Steps whose text starts with a short "Heading: " become sections. Needs at least two such
    headings; steps before the first one get first_title (the first ingredient section, usually)."""
    found = []
    for step in steps:
        m = STEP_PREFIX.match(step or "")
        ok = m and len(m[1].split()) <= 4 and not re.search(r"\d", m[1]) and not GENERIC_HEADINGS.match(m[1])
        found.append((m[1].strip(), m[2].strip()) if ok else None)
    if sum(1 for f in found if f) < 2:
        return []
    titles = {f[0].lower() for f in found if f}
    title = first_title if first_title and first_title.lower() not in titles and found[0] is None else None
    sections: list[dict] = []
    for step, hit in zip(steps, found):
        if hit:
            title, step = hit
        if not sections or sections[-1]["title"] != title or hit:
            sections.append({"title": title, "steps": []})
        sections[-1]["steps"].append(step)
    return [s for s in sections if s["steps"]]


def _group(items: list, titles: list[Optional[str]], key: str) -> list[dict]:
    sections: list[dict] = []
    for item, title in zip(items, titles):
        if not sections or sections[-1]["title"] != title:
            sections.append({"title": title, key: []})
        sections[-1][key].append(item)
    return sections


def ingredient_sections_from_html(soup: BeautifulSoup, ld_lines: Optional[list]) -> list[dict]:
    """[{"title", "ingredients": [parsed lines]}], or [] when the page shows no section headings."""
    body = _body(soup)
    lines = [l for l in (ld_lines or []) if isinstance(l, str) and l.strip()]

    if lines:
        # Headings written inside the structured data itself ("Till såsen:") are already handled elsewhere
        if any(is_section_heading(l) for l in lines):
            return []
        # Pages built with JavaScript: the groups are in the page's JSON
        titles = titles_from_embedded_json(soup, len(lines), ING_KEY)
        if not titles:
            titles = _assign_headings(body, lines, threshold=0.86)
        if not titles or not any(titles):
            return []
        parsed = [(parse_ingredient_line(l), t) for l, t in zip(lines, titles)]
        parsed = [(p, t) for p, t in parsed if p]
        return _group([p for p, _ in parsed], [t for _, t in parsed], "ingredients")

    # No structured data: read the ingredient block
    block = _find_block(body, INGREDIENT_BLOCK)
    if block is None:
        return []
    items, titles, heading = [], [], None
    for el in _walk(block):
        h = _heading_text(el)
        if h is not None:
            heading = None if GENERIC_HEADINGS.match(h) else h
            continue
        if el.name in ("li", "p") and not el.find(["li", "p"]):
            text = _own_text(el)
            if not text or _heading_text(el) is not None:
                continue
            if el.find(["strong", "b"]) and _own_text(el.find(["strong", "b"])) == text:
                continue                      # <p><strong>Bröd</strong></p> handled as heading
            parsed = parse_ingredient_line(text)
            if parsed:
                items.append(parsed)
                titles.append(heading)
    if len(items) < 2:
        return []
    return _group(items, titles, "ingredients")


def step_sections_from_html(soup: BeautifulSoup, ld_steps: Optional[list]) -> list[dict]:
    """[{"title", "steps": [...]}] with the page's step headings, or [] when there are none.
    ld_steps: the flat step texts from structured data, if the page has them."""
    body = _body(soup)
    steps = [s for s in (ld_steps or []) if isinstance(s, str) and s.strip()]

    if steps:
        titles = titles_from_embedded_json(soup, len(steps), STEP_KEY) or _assign_headings(body, steps, threshold=0.8)
        if not titles or not any(titles):
            return []
        return _group(steps, titles, "steps")

    block = _find_block(body, STEP_BLOCK)
    if block is None:
        return []
    items, titles, heading = [], [], None
    for el in _walk(block):
        h = _heading_text(el)
        if h is not None:
            heading = None if GENERIC_HEADINGS.match(h) else h
            continue
        if el.name in ("li", "p") and not el.find(["li", "p"]):
            text = re.sub(r"^\s*\d+[.)]\s*", "", _own_text(el)).strip()
            if len(text) > 3 and _heading_text(el) is None:
                items.append(text)
                titles.append(heading)
    if len(items) < 1 or not any(titles):
        return []
    return _group(items, titles, "steps")


def _find_block(body: BeautifulSoup, pattern: re.Pattern) -> Optional[Tag]:
    """The smallest element whose class/id names the block and that holds several lines."""
    best = None
    for el in _walk(body):
        if el.name in ("html", "body") or not pattern.search(_attr_words(el)):
            continue
        lines = el.find_all(["li", "p"])
        if len(lines) >= 2 and (best is None or len(_own_text(el)) < len(_own_text(best))):
            best = el
    return best


def titles_by_similarity(flat: list[str], model_sections: list[dict], key: str) -> list[dict]:
    """Flat page items -> the model's sections, by which model item each resembles most.
    Used for steps when the page HTML has no headings but the model found sections."""
    titled = [s for s in model_sections or [] if s.get(key) and s.get("title")]
    if len(titled) < 2 or not flat:
        return []
    out = [{"title": s["title"], key: []} for s in titled]
    current = 0
    for item in flat:
        best, best_score = current, 0.0
        for idx in range(current, len(titled)):
            for m in titled[idx][key]:
                score = _similar(_norm(item), _norm(str(m)))
                if score > best_score + 0.05:
                    best, best_score = idx, score
        if best_score >= 0.55:
            current = best
        out[current][key].append(item)
    return [s for s in out if s[key]]


# ── Recipes written as a blog post ───────────────────────────────────────────
#
# <h2>Chokladbiskvier, ca 25 st</h2><p>200 g mandelmassa<br>1 äggvita</p>
# <p><strong>Gör så här:</strong><br>1. Sätt ugnen på 175 grader.<br>2. ...</p>
# <p><strong>Chokladsmörkräm:</strong><br>150 g rumsvarmt smör<br>...</p>
#
# No recipe data, no lists: just lines. Headings end in ":" or are bold/h2-h4, steps are numbered,
# ingredients have an amount. A "Gör så här" heading starts steps for the groups written above it.

STEP_HEADINGS = re.compile(
    r"^(gör så här|så gör du|så här gör du|tillagning|instruktioner?|beskrivning|instructions?|method|directions?|"
    r"how to make( it)?|steps?|preparation|zubereitung|préparation|preparación|bereiding|valmistus|fremgangsmåte)\b", re.I)
NUMBERED = re.compile(r"^\s*(\d{1,2})[.)]\s+(\S.*)$")
SENTENCE_TAIL = re.compile(r"(?<=[).])\s+(?=[A-ZÅÄÖÆØÜ][a-zåäöæøü]+\s)")


def _lines(fragment: Tag) -> list[tuple[str, bool]]:
    """(text, is_heading) per visual line, in order."""
    out: list[tuple[str, bool]] = []
    blocks = fragment.find_all(["p", "h1", "h2", "h3", "h4", "h5", "li", "div"], recursive=True)
    blocks = [b for b in blocks if not b.find(["p", "h1", "h2", "h3", "h4", "h5", "li", "div"])] or [fragment]
    for block in blocks:
        heading_block = block.name in ("h1", "h2", "h3", "h4", "h5")
        bold = {_norm(b.get_text(" ", strip=True)) for b in block.find_all(["strong", "b"])}
        for br in block.find_all("br"):
            br.replace_with("\n")
        for raw in block.get_text("").split("\n"):
            text = re.sub(r"\s+", " ", raw.replace("\xa0", " ")).strip()
            if not text:
                continue
            is_heading = heading_block or (_norm(text) in bold and len(text) <= 60) or \
                (text.endswith(":") and len(text) <= 50 and not re.match(r"\d", text))
            out.append((text, is_heading))
    return out


def recipe_from_article(fragment) -> tuple[list[dict], list[dict]]:
    """(ingredient_sections, step_sections) read from loose recipe text, or ([], []) when it doesn't
    look like a recipe (needs at least 2 measured ingredients and 1 numbered step)."""
    if isinstance(fragment, str):
        fragment = BeautifulSoup(fragment, "html.parser")
    ing_sections: list[dict] = []
    step_sections: list[dict] = []
    heading: Optional[str] = None            # last ingredient-group heading seen
    since_steps: list[Optional[str]] = []    # group titles written since the last steps
    mode = "ingredients"

    for text, is_heading in _lines(fragment):
        if is_heading:
            title = text.rstrip(":").strip()
            if STEP_HEADINGS.match(title):
                mode = "steps"
                named = [t for t in since_steps if t]
                step_sections.append({"title": " & ".join(dict.fromkeys(named)) or None, "steps": []})
                since_steps = []
            elif not GENERIC_HEADINGS.match(title):
                # "Chokladbiskvier, ca 25 st" names the whole recipe, not a group
                heading = None if re.search(r"\d", title) else title
                mode = "ingredients"
            continue

        numbered = NUMBERED.match(text)
        if numbered and (mode == "steps" or len(text) > 40):
            if not step_sections or mode != "steps":
                step_sections.append({"title": None, "steps": []})
                mode = "steps"
            step_sections[-1]["steps"].append(numbered[2].strip())
            step_sections[-1]["numbered"] = True
            continue
        if mode == "steps" and step_sections:
            # Unnumbered paragraphs are steps only in a list that has no numbers at all; after
            # "1. … 6." they're the blog talking again ("Here's a video…")
            if not step_sections[-1].get("numbered") and len(text) > 60 and not _looks_measured(text):
                step_sections[-1]["steps"].append(text)
            continue

        # An ingredient: "200 g mörk choklad (ca 50%) Man kan doppa i ..." -> keep the line, the
        # sentence after it becomes a note
        line, *tail = SENTENCE_TAIL.split(text, maxsplit=1)
        if len(line) > 90:
            continue
        parsed = parse_ingredient_line(line)
        if not parsed:
            continue
        measured = bool(parsed.get("amount") or parsed.get("unit"))
        group_open = ing_sections and mode == "ingredients" and ing_sections[-1]["title"] == heading
        if not measured and not (group_open and len(line) <= 40):
            continue                                          # prose, not an ingredient
        if tail:
            parsed["notes"] = "; ".join(filter(None, [parsed.get("notes"), tail[0].strip()]))
        if mode != "ingredients" or not ing_sections or ing_sections[-1]["title"] != heading:
            ing_sections.append({"title": heading, "ingredients": []})
            since_steps.append(heading)
            mode = "ingredients"
        ing_sections[-1]["ingredients"].append(parsed)

    ing_sections = [s for s in ing_sections if s["ingredients"]]
    step_sections = [{"title": s["title"], "steps": s["steps"]} for s in step_sections if s["steps"]]
    measured = sum(1 for s in ing_sections for i in s["ingredients"] if i.get("amount") or i.get("unit"))
    if measured < 2 or not step_sections:
        return [], []
    return ing_sections, step_sections


def article_html(soup: BeautifulSoup) -> Optional[str]:
    """The post's HTML from Article/BlogPosting structured data (sites that build the page with
    JavaScript keep the whole post there), else None."""
    for script in soup.find_all("script", type="application/ld+json"):
        try:
            data = json.loads(script.string or "")
        except (ValueError, TypeError):
            continue
        stack = [data]
        while stack:
            node = stack.pop()
            if isinstance(node, list):
                stack.extend(node)
            elif isinstance(node, dict):
                body = node.get("articleBody")
                if isinstance(body, str) and len(body) > 200:
                    return body
                stack.extend(v for k, v in node.items() if k in ("@graph", "mainEntity", "mainEntityOfPage"))
    return None
