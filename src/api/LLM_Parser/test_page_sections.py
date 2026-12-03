"""Section headings read from the page, and the ingredient translator.  Run: python -m pytest -q"""
import asyncio
import json

from bs4 import BeautifulSoup

from page_sections import ingredient_sections_from_html, step_sections_from_html, titles_by_similarity
from ingredient_translator import IngredientTranslator

# Like most recipe sites: flat structured data, headings only in the visible page
WITH_LD = """
<html lang="sv"><body><main>
<section class="recipe-ingredients"><h2>Ingredienser</h2>
  <div class="ingredient-group"><h3 class="ingredient-group__title">Bröd</h3><ul>
    <li><span>1 burk</span> <span>vita bönor (à 380 g)</span></li><li><span>3</span> <span>ägg</span></li></ul></div>
  <div class="ingredient-group"><h3 class="ingredient-group__title">Pulled chicken</h3><ul>
    <li><span>600 g</span> <span>kycklinglårfilé</span></li><li><span>1</span> <span>gul lök</span></li>
    <li><span>1 tsk</span> <span>salt</span></li></ul></div>
  <div class="ingredient-group"><h3 class="ingredient-group__title">Till servering</h3><ul>
    <li><span>2</span> <span>avokador</span></li><li><span>1 tsk</span> <span>salt</span></li></ul></div>
</section>
<section class="recipe-instructions"><h2>Gör så här</h2>
  <h3>Bröd</h3><ol><li><p>Sätt ugnen på 200 grader och skölj bönorna.</p></li><li><p>Mixa allt och grädda i 25 minuter.</p></li></ol>
  <h3>Pulled chicken</h3><ol><li><p>Bryn kycklingen med löken i en gryta.</p></li></ol>
</section>
<section class="related"><h2>Fler recept</h2><ul><li>Kycklinggryta</li></ul></section>
</main></body></html>"""
LD_LINES = ["1 burk vita bönor (à 380 g)", "3 ägg", "600 g kycklinglårfilé", "1 gul lök", "1 tsk salt", "2 avokador", "1 tsk salt"]
LD_STEPS = ["Sätt ugnen på 200 grader och skölj bönorna.", "Mixa allt och grädda i 25 minuter.", "Bryn kycklingen med löken i en gryta."]

# No structured data, headings written as <p><strong>…:</strong></p>
NO_LD = """
<html><body><div class="cookie">Vi använder kakor.</div>
<div class="ingredients">
  <p><strong>Deg:</strong></p><p>5 dl vetemjöl</p><p>25 g jäst</p>
  <p><strong>Fyllning:</strong></p><p>100 g smör</p><p>1 dl socker</p>
</div>
<div class="method"><h4>Deg</h4><ol><li>Smält smöret.</li><li>Knåda degen.</li></ol>
<h4>Fyllning</h4><ol><li>Rör ihop fyllningen.</li></ol></div>
</body></html>"""


def titles(sections):
    return [s["title"] for s in sections]


def test_ingredient_headings_from_page():
    sections = ingredient_sections_from_html(BeautifulSoup(WITH_LD, "html.parser"), LD_LINES)
    assert titles(sections) == ["Bröd", "Pulled chicken", "Till servering"]
    assert [len(s["ingredients"]) for s in sections] == [2, 3, 2]          # the repeated "1 tsk salt" lands right
    beans = sections[0]["ingredients"][0]
    assert (beans["ingredient"], beans["amount"], beans["unit"]) == ("Vita bönor", "380", "g")


def test_step_headings_from_page():
    sections = step_sections_from_html(BeautifulSoup(WITH_LD, "html.parser"), LD_STEPS)
    assert titles(sections) == ["Bröd", "Pulled chicken"]
    assert [len(s["steps"]) for s in sections] == [2, 1]


def test_page_without_structured_data():
    soup = BeautifulSoup(NO_LD, "html.parser")
    ing = ingredient_sections_from_html(soup, None)
    assert titles(ing) == ["Deg", "Fyllning"]
    assert [i["ingredient"] for i in ing[0]["ingredients"]] == ["Vetemjöl", "Jäst"]
    steps = step_sections_from_html(soup, None)
    assert titles(steps) == ["Deg", "Fyllning"]


def test_no_headings_means_no_sections():
    html = "<ul><li>2 ägg</li><li>1 dl mjölk</li></ul>"
    assert ingredient_sections_from_html(BeautifulSoup(html, "html.parser"), ["2 ägg", "1 dl mjölk"]) == []


def test_model_step_titles_on_page_steps():
    model = [{"title": "Sauce", "steps": ["Make the tomato sauce"]}, {"title": "Pasta", "steps": ["Boil the pasta"]}]
    out = titles_by_similarity(["Make the tomato sauce and simmer.", "Boil the pasta in salted water."], model, "steps")
    assert titles(out) == ["Sauce", "Pasta"]


class FakeLLM:
    def __init__(self, answer):
        self.answer, self.calls = answer, 0

    async def generate(self, prompt):
        self.calls += 1
        return self.answer


def test_translator_keeps_order_and_caches():
    llm = FakeLLM('Sure! ["white beans, canned", "chicken thigh fillet"]')
    t = IngredientTranslator(llm)
    out = asyncio.run(t.translate(["Vita bönor", "Kycklinglårfilé"], ["1 burk vita bönor", "600 g kycklinglårfilé"]))
    assert out == ["white beans, canned", "chicken thigh fillet"]
    again = asyncio.run(t.translate(["vita bönor"]))
    assert again == ["white beans, canned"] and llm.calls == 1


def test_translator_survives_a_bad_answer():
    t = IngredientTranslator(FakeLLM('["only one"]'))
    assert asyncio.run(t.translate(["a", "b"])) == [None, None]


def test_english_pages_skip_the_model():
    llm = FakeLLM(json.dumps(["x"]))
    out = asyncio.run(IngredientTranslator(llm).translate(["Olive oil"], lang="en-GB"))
    assert out == ["Olive oil"] and llm.calls == 0


# Pages built with JavaScript (recept.se): no visible lists, the groups are in a component's JSON prop
def _vue_page():
    recipe = {"ingredient_groups": [
        {"title": "Pulled chicken", "sort_order": 0, "ingredients": [{"id": 1}, {"id": 2}]},
        {"title": "Hamburgerbröd av vita bönor", "sort_order": 1, "ingredients": [{"id": 3}, {"id": 4}, {"id": 5}]},
        {"title": "Montering", "sort_order": 2, "ingredients": [{"id": 6}]}],
        "instruction_groups": [{"title": None, "sort_order": 0, "instructions": [{"id": 1}, {"id": 2}]}]}
    attr = json.dumps(recipe, ensure_ascii=False).replace("&", "&amp;").replace('"', "&quot;")
    return f'<html><body><page-recipe :recipe="{attr}"></page-recipe></body></html>'


def test_groups_from_embedded_json():
    lines = ["700 g kycklingklubbor", "2 msk japansk soja", "1 förp vita bönor", "3 ägg", "2 tsk bakpulver", "3 avokador"]
    sections = ingredient_sections_from_html(BeautifulSoup(_vue_page(), "html.parser"), lines)
    assert titles(sections) == ["Pulled chicken", "Hamburgerbröd av vita bönor", "Montering"]
    assert [len(s["ingredients"]) for s in sections] == [2, 3, 1]


def test_embedded_json_must_add_up():
    lines = ["700 g kycklingklubbor", "2 msk japansk soja", "1 förp vita bönor"]       # 3 lines, JSON has 6
    assert ingredient_sections_from_html(BeautifulSoup(_vue_page(), "html.parser"), lines) == []


def test_step_headings_written_in_the_text():
    from page_sections import steps_from_prefixes
    steps = ["Sätt ugnen på 175 grader.", "Mixa marinaden.", "Hamburgerbröd: Skölj bönorna.", "Forma bröden.",
             "Montering: Skiva avokadon."]
    out = steps_from_prefixes(steps, "Pulled chicken")
    assert titles(out) == ["Pulled chicken", "Hamburgerbröd", "Montering"]
    assert out[1]["steps"] == ["Skölj bönorna.", "Forma bröden."]
    assert steps_from_prefixes(["Obs: ugnen ska vara varm.", "Koka pastan."]) == []   # one prefix is just a note


def test_blog_post_recipe():
    """fredriksfika-style post: no recipe data, lines split with <br>, "Gör så här:" lists."""
    from page_sections import recipe_from_article
    post = ("<p>Jag bakar ofta biskvier!</p><h2>Chokladbiskvier, ca 25 st</h2><p>200 g mandelmassa<br>1 äggvita</p>"
            "<p><strong>Gör så här:</strong><br>1. Sätt ugnen på 175 grader.<br>2. Riv mandelmassan och rör ihop.</p>"
            "<p><strong>Chokladsmörkräm:</strong><br>150 g smör<br>1 dl florsocker</p>"
            "<p><strong>Doppning:</strong><br>200 g mörk choklad (ca 50%) Man kan doppa i vit choklad också.</p>"
            "<p><strong>Gör så här:</strong><br>1. Vispa smöret fluffigt.<br>2. Doppa i chokladen.</p>"
            "<p>Vill du ha fler tips på smaker och varianter av biskvier så hittar du massor här.</p>")
    ing, steps = recipe_from_article(post)
    assert titles(ing) == [None, "Chokladsmörkräm", "Doppning"]
    assert ing[2]["ingredients"][0]["ingredient"] == "Mörk choklad"
    assert titles(steps) == [None, "Chokladsmörkräm & Doppning"]
    assert [len(s["steps"]) for s in steps] == [2, 2]                 # the closing sentence isn't a step


def test_rows_with_group_in_their_class_are_not_headings():
    """ICA-style rows: class names contain "group" but they are ingredients, not headings."""
    html = ('<div class="ingredients-list-group"><div class="ingredients-list-group__title">Till servering</div>'
            '<div class="ingredients-list-group__card"><span class="ingredients-list-group__card__ingr">sallad</span></div>'
            '<div class="ingredients-list-group__card"><span class="ingredients-list-group__card__ingr">parmesan</span></div></div>')
    page = '<div class="ingredients-list-group"><div class="ingredients-list-group__card">' \
           '<span class="ingredients-list-group__card__qty">2 msk</span> <span class="ingredients-list-group__card__ingr">olivolja</span></div>' \
           '<div class="ingredients-list-group__card"><span class="ingredients-list-group__card__ingr">salt</span></div></div>' + html
    sections = ingredient_sections_from_html(BeautifulSoup(page, "html.parser"), ["2 msk olivolja", "salt", "sallad", "parmesan"])
    assert titles(sections) == [None, "Till servering"]
    assert [len(s["ingredients"]) for s in sections] == [2, 2]
