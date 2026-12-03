"""Run: python -m pytest src/api/LLM_Parser/test_ingredient_parser.py"""
import os
import sys

import pytest

sys.path.insert(0, os.path.dirname(__file__))
from ingredient_parser import (  # noqa: E402
    parse_ingredient_line, repair_model_ingredient, ingredients_from_page, canonical_unit,
)


@pytest.mark.parametrize("line, amount, unit, name, notes", [
    # BBC Good Food style dual measures (the bug in the screenshot)
    ("300g/10½oz pasta shells", "300", "g", "Pasta shells", None),
    ("40g/1½oz butter", "40", "g", "Butter", None),
    ("700ml/1¼ pint milk", "700", "ml", "Milk", None),
    ("200g/7oz mature cheddar, coarsely grated", "200", "g", "Mature cheddar", "coarsely grated"),
    ("2 x 145g cans tuna chunks in brine, drained", "290", "g", "Tuna chunks in brine", "drained, 145g cans"),
    ("1 cup (240ml) whole milk", "240", "ml", "Whole milk", None),
    ("1 x 400g tin chopped tomatoes", "400", "g", "Chopped tomatoes", "400g tin"),
    # Plain
    ("2 tbsp olive oil", "2", "tbsp", "Olive oil", None),
    ("1 1/2 cups all-purpose flour", "1.5", "cup", "All-purpose flour", None),
    ("½ tsp black pepper", "0.5", "tsp", "Black pepper", None),
    ("1 large onion, finely chopped", "1", None, "Large onion", "finely chopped"),
    ("3 garlic cloves, crushed", "3", None, "Garlic cloves", "crushed"),
    ("2 cloves garlic", "2", "clove", "Garlic", None),
    ("salt and pepper", None, None, "Salt and pepper", None),
    ("a pinch of salt", "1", "pinch", "Salt", None),
    ("2-3 tbsp water", "2", "tbsp", "Water", "2-3 tbsp"),
    ("1 Tbsp. butter", "1", "tbsp", "Butter", None),
    ("4 eggs", "4", None, "Eggs", None),
    ("8 fl oz double cream", "8", "fl_oz", "Double cream", None),
    ("1 heaped tsp curry powder", "1", "tsp", "Curry powder", None),
    ("2 (15-ounce) cans black beans", "2", "can", "Black beans", "15-ounce"),
    # Swedish
    ("2 msk olivolja", "2", "tbsp", "Olivolja", None),
    ("1 krm salt", "1", "krm", "Salt", None),
    ("3 dl vispgrädde", "3", "dl", "Vispgrädde", None),
    ("2 st ägg", "2", None, "Ägg", None),
    ("1 förp krossade tomater (400 g)", "400", "g", "Krossade tomater", "1 förp"),
    ("1 burk vita bönor (à 380 g)", "380", "g", "Vita bönor", "1 burk"),
    ("2 burkar kokosmjölk à 400 ml", "800", "ml", "Kokosmjölk", "2 burkar"),
    ("1 huvud isbergssallad", "1", "head", "Isbergssallad", None),
    ("500 g nötfärs", "500", "g", "Nötfärs", None),
    ("0,5 tsk chiliflakes", "0.5", "tsp", "Chiliflakes", None),
    # Things that only look like units
    ("1 cucumber", "1", None, "Cucumber", None),
    ("2 limes", "2", None, "Limes", None),
    ("1 tomato", "1", None, "Tomato", None),
    ("1 lemon, zested", "1", None, "Lemon", "zested"),
    ("1 tsp tomato purée", "1", "tsp", "Tomato purée", None),
])
def test_lines(line, amount, unit, name, notes):
    got = parse_ingredient_line(line)
    assert (got["amount"], got["unit"], got["ingredient"], got["notes"]) == (amount, unit, name, notes), got


def test_model_mixup_is_repaired():
    # What the screenshot shows the model returned
    fixed = repair_model_ingredient({"ingredient": "Pasta shells", "amount": "300", "unit": "g/10½oz", "notes": None})
    assert (fixed["amount"], fixed["unit"], fixed["ingredient"]) == ("300", "g", "Pasta shells")
    fixed = repair_model_ingredient({"ingredient": "Milk", "amount": "700 ml", "unit": None, "notes": None})
    assert (fixed["amount"], fixed["unit"]) == ("700", "ml")


def test_clean_model_output_is_kept():
    kept = repair_model_ingredient({"ingredient": "heavy cream", "amount": "2", "unit": "deciliter", "notes": None})
    assert (kept["amount"], kept["unit"], kept["ingredient"], kept["raw"]) == ("2", "dl", "Heavy cream", "2 dl Heavy cream")


def test_canonical_unit():
    assert canonical_unit("Tablespoons") == "tbsp"
    assert canonical_unit("fl oz") == "fl_oz"
    assert canonical_unit("10½oz") is None


def test_page_lines_get_model_sections():
    lines = ["600g chicken breast", "150g plain yogurt", "2 tbsp oil", "1 onion", "300g basmati rice"]
    model = [
        {"title": "For the marinade", "ingredients": [{"ingredient": "Chicken breast"}, {"ingredient": "Plain yogurt"}]},
        {"title": "For the sauce", "ingredients": [{"ingredient": "Vegetable oil"}, {"ingredient": "Onion"}]},
        {"title": "To serve", "ingredients": [{"ingredient": "Basmati rice"}]},
    ]
    sections = ingredients_from_page(lines, model)
    assert [s["title"] for s in sections] == ["For the marinade", "For the sauce", "To serve"]
    assert [len(s["ingredients"]) for s in sections] == [2, 2, 1]


def test_page_headings_inside_list():
    sections = ingredients_from_page(["For the dough:", "500g flour", "Topping:", "100g sugar"], [])
    assert [(s["title"], len(s["ingredients"])) for s in sections] == [("For the dough", 1), ("Topping", 1)]


def test_packs_with_two_measures():
    # BBC style: "2 x 200g/7oz cans tuna" used to come out as the ingredient "/7oz cans tuna"
    r = parse_ingredient_line("2 x 200g/7oz cans tuna in spring water, drained")
    assert (r["amount"], r["unit"], r["ingredient"]) == ("400", "g", "Tuna in spring water")
    assert "drained" in r["notes"]


def test_container_after_weight_is_a_note():
    r = parse_ingredient_line("198g can sweetcorn, drained")
    assert (r["amount"], r["unit"], r["ingredient"]) == ("198", "g", "Sweetcorn")
    assert "198g can" in r["notes"]
    r = parse_ingredient_line("400g tin of chickpeas")
    assert (r["amount"], r["unit"], r["ingredient"]) == ("400", "g", "Chickpeas")


def test_model_put_the_whole_line_in_notes():
    # vivavinomat: no recipe data, the model left the amount empty and wrote the line in the notes
    from ingredient_parser import repair_model_ingredient
    out = repair_model_ingredient({"ingredient": "Fläskschnitzel", "amount": None, "unit": None,
                                   "notes": "4 fläskschnitzlar eller benfri kotlett"})
    assert (out["amount"], out["unit"]) == ("4", None) and out["ingredient"].startswith("Fläskschnitzlar")
    out = repair_model_ingredient({"ingredient": "Svartpeppar", "notes": "1 krm svartpeppar"})
    assert (out["amount"], out["unit"], out["ingredient"]) == ("1", "krm", "Svartpeppar")
    out = repair_model_ingredient({"ingredient": "Citron", "notes": "saften"})      # nothing to read: unchanged
    assert out["amount"] is None and out["notes"] == "saften"


def test_fractions_without_a_unit():
    assert parse_ingredient_line("1/2 kycklingbuljongtärning")["amount"] == "0.5"
    assert parse_ingredient_line("½ lök")["amount"] == "0.5"


def test_total_weight_in_brackets():
    r = parse_ingredient_line("4 kycklingfiléer (4 filéer motsvarar ca 600 g)")
    assert (r["amount"], r["unit"]) == ("600", "g")
    r = parse_ingredient_line("2 avokador (à 150 g)")
    assert (r["amount"], r["unit"]) == ("300", "g")
    assert parse_ingredient_line("4 port ris")["unit"] == "portion"
