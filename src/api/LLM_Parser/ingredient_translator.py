"""
Ingredient names in any language -> short English food names, so the nutrition lookup (which uses
USDA's English names) works for every recipe: "kycklinglårfilé" -> "chicken thigh fillet",
"Hähnchenbrust" -> "chicken breast", "pomodori pelati" -> "canned tomatoes".

The model gets the whole ingredient line for context ("1 burk vita bönor" tells it the beans are
canned) and answers with a JSON list in the same order. Anything odd in the answer is dropped, so a
bad reply only means that ingredient is matched on its original name, as before.
Results are kept in memory; the PHP side also keeps them in the database (ingredient_translations).
"""

import json
import logging
import re
from typing import Optional

from json_repair import repair_json

logger = logging.getLogger(__name__)

BATCH = 30            # names per model call
MAX_CACHE = 5000

PROMPT = """You translate recipe ingredients into plain English food names for a nutrition database lookup (USDA).

Rules:
- One short generic English food name per item, lowercase, like "chicken thigh fillet", "white beans, canned", "smoked paprika".
- Keep what changes the nutrition: canned, dried, smoked, fresh, frozen, cooked, ground, whole grain, low fat, light.
- Drop brands, amounts, sizes, and how it is cut or prepared ("finely chopped", "to serve").
- If the item is already English, return its food name unchanged.
- Never explain. Answer with ONLY a JSON array of strings, the same length and order as the input.

- Translate the exact cut of meat: drumstick is not breast, thigh is not breast, mince is ground meat.

Example input:
["1 burk vita bönor (à 380 g)", "600 g kycklinglårfilé", "700 g kycklingklubbor med skinn", "1 msk rökt paprikapulver", "½ dl ättiksprit 12 %", "2 Eier", "200 g pomodori pelati", "1 tbsp olive oil"]
Example answer:
["white beans, canned", "chicken thigh fillet", "chicken drumstick with skin", "smoked paprika", "vinegar", "egg", "canned tomatoes", "olive oil"]

Input:
{items}
Answer:
"""


class IngredientTranslator:
    def __init__(self, llm_client):
        self.llm = llm_client
        self.cache: dict[str, str] = {}

    @staticmethod
    def _key(text: str) -> str:
        return re.sub(r"\s+", " ", (text or "").strip().lower())

    async def translate(self, names: list[str], lines: Optional[list[str]] = None,
                        lang: Optional[str] = None) -> list[Optional[str]]:
        """English name per input name (None where the model gave nothing usable).
        lines: the full ingredient lines, same order, shown to the model for context.
        lang: the page's language; English pages are returned as they are, no model call."""
        names = [str(n or "").strip() for n in names]
        if lang and lang.lower().startswith("en"):
            return [n or None for n in names]
        lines = lines if lines and len(lines) == len(names) else names

        out: list[Optional[str]] = [self.cache.get(self._key(n)) for n in names]
        todo = [i for i, n in enumerate(names) if n and out[i] is None]
        for start in range(0, len(todo), BATCH):
            chunk = todo[start:start + BATCH]
            try:
                answers = await self._ask([str(lines[i] or names[i]) for i in chunk])
            except Exception as e:                      # model down or slow: match on the original names
                logger.warning(f"Ingredient translation failed: {e}")
                break
            for i, english in zip(chunk, answers):
                if english:
                    out[i] = english
                    if len(self.cache) < MAX_CACHE:
                        self.cache[self._key(names[i])] = english
        return out

    async def _ask(self, items: list[str]) -> list[Optional[str]]:
        raw = await self.llm.generate(PROMPT.replace("{items}", json.dumps(items, ensure_ascii=False)))
        text = raw.strip()
        start, end = text.find("["), text.rfind("]")
        if start != -1 and end > start:
            text = text[start:end + 1]
        try:
            data = json.loads(text)
        except json.JSONDecodeError:
            data = json.loads(repair_json(text))
        if isinstance(data, dict):                      # some models answer {"item": "english", ...}
            data = list(data.values())
        if not isinstance(data, list) or len(data) != len(items):
            raise ValueError(f"expected {len(items)} names, got {len(data) if isinstance(data, list) else type(data).__name__}")
        return [self._clean(x) for x in data]

    @staticmethod
    def _clean(value) -> Optional[str]:
        if not isinstance(value, str):
            return None
        value = re.sub(r"\s+", " ", value).strip().strip('."').lower()
        if not value or len(value) > 60 or not re.search(r"[a-z]{2}", value) or re.search(r"[{}\[\]<>]", value):
            return None
        return value
