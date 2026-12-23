<?php

require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/recipe_fetcher.php';
require_once __DIR__ . '/includes/user_fetcher.php';
require_once __DIR__ . '/includes/modules.php';

$recipe = null;
// The path only, without slashes at the ends: "recipe/12" (the old check looked for "/recipe/",
// which the trim had removed, so a shared link never got its title or preview)
$requestUri = trim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '', '/');

$userLoggedIn = isset($_SESSION['user_id']);

if (preg_match('~^recipe/(\d+)~', $requestUri, $matches)) {
    $recipeId = filter_var($matches[1], FILTER_VALIDATE_INT);
    if ($recipeId) {
        $recipe = getRecipe($recipeId);
    }
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php getHeadAssets(); ?>
    <?php if ($recipe): ?>
        <title><?php echo htmlspecialchars($recipe['title']); ?> - FoodDecider</title>
        <?php recipeLinkPreview($recipe); ?>
    <?php else: ?>
        <title>Decide your next meal</title>
        <?php siteLinkPreview('FoodDecider - decide your next meal'); ?>
    <?php endif; ?>

</head>
<body>
    <div class="modal-overlay hidden" id="modal-overlay"></div>
    <?php getNavBar(); ?>
    <?php getExpandedModal(); ?>
    <?php getFilterMenu(); ?>

    <?php if ($recipe): ?>
        <noscript>
            <div class="recipe-static">
                <h2><?php echo htmlspecialchars($recipe['title']); ?></h2>
                <?php if (!empty($recipe['image_base'])): ?>
                    <img src="/uploads/recipe_pictures/<?php echo rawurlencode($recipe['image_base']); ?>_600.webp" alt="">
                <?php endif; ?>
                <p><?php echo htmlspecialchars($recipe['description']); ?></p>
            </div>
        </noscript>
    <?php endif; ?>
        
    <div class="recipes-container" id="recipes">
        <?php getDecider(); ?>
        <section class="results" aria-labelledby="count">
        <?php getLibraryBar(); ?>

        <div class="filtering-container">
            <div class="sub-category-buttons"></div>
            <div class="filtering">
                <label class="sort-control" for="sort-select">
                    <span class="material-symbols-outlined">sort</span>
                    <select id="sort-select">
                        <option value="">Best match</option>
                        <optgroup label="Alphabetical">
                            <option value="title_asc">A → Z</option>
                            <option value="title_desc">Z → A</option>
                        </optgroup>
                        <optgroup label="Time">
                            <option value="prep_time">Quickest to prep</option>
                            <option value="total_time">Quickest overall</option>
                        </optgroup>
                        <optgroup label="Popularity">
                            <option value="popular">Most popular</option>
                            <?php if (!empty($_SESSION['user_id'])): ?>
                                <option value="go_to">My go-to recipes</option>
                            <?php endif; ?>
                        </optgroup>
                        <optgroup label="Nutrition (per serving)">
                            <option value="calories_asc">Fewest calories</option>
                            <option value="calories_desc">Most calories</option>
                            <option value="protein_desc">Most protein</option>
                            <option value="protein_asc">Least protein</option>
                        </optgroup>
                        <optgroup label="Date">
                            <option value="newest">Newest</option>
                            <option value="oldest">Oldest</option>
                        </optgroup>
                    </select>
                </label>
            </div>
        </div>
        <div class="recipe-card-container" id="recipe-list"></div>
        </section>

        <?php getEmptyStateTemplate(); ?>
    </div>

    <?php if(!$userLoggedIn) {
        echo getLoginModal();
    } else {
        echo addEditModal();
    } ?>
    
    <?php getFooter(); ?>
    <script type="module" src="/assets/main.js"></script>
</body>
</html>
