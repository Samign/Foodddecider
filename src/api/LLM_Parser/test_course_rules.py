"""Course from the dish's name.  Run: python -m pytest -q"""
import pytest

from recipe_parser_service import course_from_name

COURSES = {"breakfast": 1, "brunch": 2, "lunch": 3, "dinner": 4, "dessert": 5, "snack": 6, "sauce": 7, "drink": 8}
NAMES = {v: k for k, v in COURSES.items()}


@pytest.mark.parametrize("title, course", [
    ("Bearnaisesås", "sauce"), ("Hemgjord ketchup", "sauce"), ("Tzatziki", "sauce"), ("Vitlökssmör", "sauce"),
    ("Basic tomato sauce", "sauce"),
    ("Jordgubbssmoothie", "drink"), ("Glögg", "drink"), ("Varm choklad", "drink"), ("Iced latte", "drink"),
    ("Chokladbiskvier", "dessert"), ("Kladdkaka", "dessert"), ("Kanelbullar", "dessert"), ("Ostkaka", "dessert"),
    ("Overnight oats", "breakfast"),
    # the dish is what the name ENDS with, before "med"/"with"
    ("Pasta med pestosås", None), ("Pestopasta", None), ("Smörstekt lax", None), ("Köttbullar med potatismos", None),
    ("Fiskkaka", None), ("Paj med kyckling", None), ("Marry me chicken", None),
])
def test_course_from_name(title, course):
    assert NAMES.get(course_from_name(title, COURSES)) == course
