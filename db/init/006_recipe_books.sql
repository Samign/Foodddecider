-- A recipe can come from a cookbook: its title and page. The book's author goes in original_author,
-- like the author of an imported recipe. The PHP side adds these by itself on existing databases
-- (ensureBookColumns in includes/helpers/recipe_helper.php), so running this by hand isn't needed.

ALTER TABLE recipes ADD COLUMN IF NOT EXISTS book_title VARCHAR(255);
ALTER TABLE recipes ADD COLUMN IF NOT EXISTS book_page  VARCHAR(20);
