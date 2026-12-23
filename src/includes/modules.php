<?php

require_once __DIR__ . '/session.php';
require_once __DIR__ . '/user_fetcher.php';
require_once __DIR__ . '/upload_image.php';   // photo limits, shared with assets/photo-check.js
require_once __DIR__ . '/google_auth.php';    // the Google button only shows when it's set up
require_once __DIR__ . '/link_preview.php';   // og: tags for Discord, iMessage, Slack... previews


/**
 * Current user, or null. Cached for the request so the several modules
 * that call it don't each hit the database.
 */
function getUser()
{
    static $user = false;

    if ($user === false) {
        $user = isset($_SESSION['user_id']) ? grabUserInfo($_SESSION['user_id']) : null;
    }
    return $user;
}

/**
 * Fonts and stylesheets, the same on every page that uses getNavBar().
 * theme-init.js sets the saved theme before first paint so dark mode doesn't flash light.
 */
function getHeadAssets()
{
    ?>
    <meta name="csrf-token" content="<?= htmlspecialchars(csrfToken()) ?>">
    <meta name="contact-email" content="<?= htmlspecialchars(siteContactEmail()) ?>">
    <script src="/assets/csrf.js"></script>
    <script src="/assets/theme-init.js"></script>
    <link rel="preload" href="/assets/fonts/figtree-latin-wght-normal.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="/assets/fonts/material-symbols-outlined.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="/assets/style.css">
    <?php
}

/**
 * Top bar: logo, search, Groups, Shopping list, Saved, Add recipe, avatar.
 * #add-button lives here now; logged-out visitors get a hidden copy so JS that binds it doesn't break.
 */
function getNavBar()
{
    $user = getUser();

    ?>
    <header class="top">
        <a href="/" class="logo">FoodDecider</a>
        <form action="/results" method="GET" class="sbox">
            <input class="search" id="q" type="search" name="q" placeholder="Search ingredients, dishes, users" aria-label="Search ingredients, dishes, users" autocomplete="off">
            <kbd>⌘K</kbd>
        </form>
        <?php if ($user): ?>
            <a class="tbtn hm" href="/plan"<?php echo strtok($_SERVER['REQUEST_URI'] ?? '', '?') === '/plan' ? ' aria-current="page"' : ''; ?>>Weekly plan</a>
            <button type="button" class="tbtn hm social-tab">Groups<span class="badge hidden">0</span></button>
            <button type="button" class="tbtn shopping-list-button">Shopping list</button>
            <i class="vr hm" aria-hidden="true"></i>
            <button type="button" class="tbtn pill hm" id="nav-saved">Saved</button>
            <button type="button" class="add" id="add-button">+ Add recipe</button>
            <div class="current-user" role="button" tabindex="0" aria-label="Profile menu" title="Profile">
                <?php if ($user['image_base']): ?>
                    <img src="/uploads/profile_pictures/<?php echo htmlspecialchars($user['image_base']); ?>.webp" alt="" class="profile-picture">
                <?php else: ?>
                    <img src="/uploads/profile_pictures/<?php echo htmlspecialchars($user['username']); ?>_avatar.svg" alt="" class="profile-picture">
                <?php endif; ?>
            </div>
        <?php else: ?>
            <button type="button" class="add hm" id="add-button">+ Add recipe</button>   <!-- asks visitors to log in (landing-page.js) -->
            <button type="button" id="log-in" class="add">Sign up / Log in</button>
        <?php endif; ?>
    </header>
    <?php getFlash(); ?>
    
    <?php if ($user): ?>
    <div class="modal hidden" id="social-modal" role="dialog" aria-modal="true" aria-labelledby="groups-title">
        <button type="button" class="close-button" aria-label="Close">&times;</button>
        <div class="dlg">
            <h2 id="groups-title">Groups</h2>
            <p class="rv-muted">Groups share shopping lists. Invite the people you cook and shop with.</p>
            <div class="social-content" id="social-content">
                <section class="group-section" id="invitations-section" hidden>
                    <h3>Invitations</h3>
                    <div class="group-invitations" id="group-invitations"></div>
                </section>
                <section class="group-section">
                    <h3>Your groups</h3>
                    <div class="group-list" id="group-list"></div>
                </section>
                <button type="button" class="btn p create-group">
                    <span class="material-symbols-outlined" aria-hidden="true">group_add</span>Create a group
                </button>
            </div>
        </div>
    </div>

    <div class="modal hidden" id="create-group-modal">
        <div>
            <span class="close-button">&times;</span>
            <h2 id="create-group-add-edit-title">Create Group</h2>
            <form id="create-group-form">
                <label for="group_name">Group Name</label>
                <input type="text" name="group_name" id="group_name" required>

                <h3>Suggested members</h3>
                <div id="suggested-members" class="suggested-members"></div>

                <h3>Members</h3>
                <div class="users-container"></div>
                <button type="button" id="add-member-btn">+ Add another user</button>

                <button type="submit" id="create-group-submit">Create Group</button>
            </form>
        </div>
    </div>

    <div class="modal hidden" id="shopping-list-modal" role="dialog" aria-modal="true" aria-labelledby="sl-title">
        <button type="button" class="close-button" aria-label="Close">&times;</button>
        <div class="dlg sl-wrap">
            <div class="sl-head">
                <h2 class="sl-title" id="sl-title" tabindex="0">Shopping list</h2>
                <button type="button" class="icon-btn sl-rename" aria-label="Rename this list" title="Rename" hidden>
                    <span class="material-symbols-outlined" aria-hidden="true">edit</span>
                </button>
            </div>
            <div class="sl-toolbar">
                <select name="lists" id="lists" aria-label="Switch shopping list"></select>
                <button type="button" class="btn" id="share-list-button" hidden>
                    <span class="material-symbols-outlined" aria-hidden="true">group</span>Share
                </button>
                <button type="button" class="btn danger-quiet delete-list-button" hidden>
                    <span class="material-symbols-outlined" aria-hidden="true">delete</span>Delete
                </button>
            </div>
            <div class="share-panel" hidden></div>
            <p class="sl-hint">Hold an item (or the list name) to edit it. Tick items as they go in the basket.</p>

            <div class="shopping-list-content" id="shopping-list-content">
                <form id="shopping-list-form">

                    <div class="shopping-rows"></div>

                    <details class="shopping-archive" hidden>
                        <summary>In the basket (<span class="archive-count">0</span>), cleared after 2 days</summary>
                        <div class="shopping-archive-rows"></div>
                    </details>

                </form>
            </div>
        </div>
    </div>

    <div class="modal hidden" id="invitation-modal">
        <div>
            <span class="close-button">&times;</span>
            <h2>Pending Invitations</h2>
            <div class="invitation-list" id="invitation-list">
            </div>
        </div>
    </div>
    
    <?php
    endif;
}

/**
 * Hero: headline, filters (From / How long / What kind / Tags), the plate, and the answer container.
 * assets/hero-filters.js drives the chips by writing into #filter-form, so recipes.js
 * stays the only place that fetches recipes. The plate is #random-button (recipes.js).
 */
function getDecider()
{
    $user = getUser();
    $courses = [1 => 'Breakfast', 2 => 'Brunch', 3 => 'Lunch', 4 => 'Dinner', 5 => 'Dessert', 6 => 'Snack', 7 => 'Sauce', 8 => 'Drink'];
    $times = [15 => 'Under 15 min', 30 => 'Under 30 min', 60 => 'Under 1 hour'];
    $scope = $user ? 'mine' : 'all';
    ?>
    <section class="hero">
        <div class="hero-head">
            <h1>What are we eating today?</h1>
            <p>Tap a few things below, or let us choose for you.</p>
        </div>
        <div class="decide">
            <div class="decide-text">
                <b>Feeling indecisive?</b>
                <p>We’ll pick from your matches</p>
            </div>
            <button type="button" class="decide-btn" id="random-button">
                <span>Decide<br>for me</span>
            </button>
        </div>

        <section class="panel" aria-label="Filters">
            <div class="row"><b>From</b>
                <div class="chips" id="r-from">
                    <div class="seg recipe-category-buttons" role="group" aria-label="Whose recipes">
                        <?php if ($user): ?>
                            <button type="button" class="nav-buttons" id="all-recipes">Everyone’s</button>
                            <button type="button" class="nav-buttons active" id="personal-recipes">My kitchen</button>
                            <button type="button" class="nav-buttons" id="friends-recipes">Following</button>
                        <?php endif; ?>
                        <button type="button" class="nav-buttons <?= $user ? '' : 'active' ?>" id="public-recipes">Discover</button>
                    </div>
                    <?php if ($user): ?>
                        <button type="button" class="chip" id="go-to-chip" aria-pressed="false">Only my go-tos</button>
                    <?php endif; ?>
                    <p class="hint" id="scope-hint"
                       data-any="Yours, people you follow, and the community."
                       data-mine="Recipes you’ve saved or written."
                       data-follow="Recipes from people you follow."
                       data-all="Public recipes from the community."><?= $scope === 'all'
                        ? 'Public recipes from the community.'
                        : 'Recipes you’ve saved or written.' ?></p>
                </div>
            </div>
            <div class="row"><b>How long</b>
                <div class="chips" id="r-time">
                    <?php foreach ($times as $min => $label): ?>
                        <button type="button" class="chip" data-time="<?= $min ?>" aria-pressed="false"><?= $label ?></button>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="row"><b>What kind</b>
                <div class="chips" id="r-course">
                    <?php foreach ($courses as $id => $label): ?>
                        <button type="button" class="chip" data-course="<?= $id ?>" aria-pressed="false"><?= $label ?></button>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="row"><b>I have</b>
                <div>
                    <div class="chips" id="r-ing">
                        <?php foreach (['Chicken', 'Tofu', 'Eggs', 'Chickpeas', 'Mushrooms', 'Noodles', 'Potatoes'] as $ing): ?>
                            <button type="button" class="chip" data-ing="<?= $ing ?>" aria-pressed="false"><?= $ing ?></button>
                        <?php endforeach; ?>
                    </div>
                    <button type="button" class="chip" id="ing-all" aria-pressed="false" hidden>Must use all of them</button>
                    <div class="ing-search">
                        <input class="in-t" id="iq" type="text" autocomplete="off" placeholder="Add what’s in your kitchen, like tofu" aria-label="Add an ingredient you have">
                        <div class="autocomplete-list"></div>
                    </div>
                </div>
            </div>
            <div class="row"><b>Tags</b>
                <div>
                    <div class="chips">
                        <span class="chips contents" id="r-tags"></span>
                        <button type="button" class="chip more" id="more-tags" aria-expanded="false" aria-controls="pop">More tags</button>
                    </div>
                    <div class="tag-find" id="pop" hidden>
                        <input class="in-t" id="tq" type="search" placeholder="Find a tag, like spicy or one-pot" aria-label="Find a tag">
                        <div class="chips" id="tl"></div>
                    </div>
                </div>
            </div>
            <div class="row" id="more-choices" hidden><b>Nutrition</b>
                <div class="nutrition-filters">
                    <div class="range-filter">
                        <div class="range-header">
                            <span>Calories <small>per serving</small></span>
                            <div class="range-numbers">
                                <input form="filter-form" type="number" class="num-min" name="min_kcal" min="0" step="1" placeholder="0" aria-label="Minimum calories">
                                <span>–</span>
                                <input form="filter-form" type="number" class="num-max" name="max_kcal" min="0" step="1" placeholder="1500+" aria-label="Maximum calories">
                                <span>kcal</span>
                            </div>
                        </div>
                        <div class="range-slider">
                            <input form="filter-form" type="range" class="range-min" min="0" max="1500" step="10" value="0" aria-label="Minimum calories slider">
                            <input form="filter-form" type="range" class="range-max" min="0" max="1500" step="10" value="1500" aria-label="Maximum calories slider">
                        </div>
                    </div>
                    <div class="range-filter">
                        <div class="range-header">
                            <span>Protein <small>per serving</small></span>
                            <div class="range-numbers">
                                <input form="filter-form" type="number" class="num-min" name="min_protein" min="0" step="1" placeholder="0" aria-label="Minimum protein">
                                <span>–</span>
                                <input form="filter-form" type="number" class="num-max" name="max_protein" min="0" step="1" placeholder="100+" aria-label="Maximum protein">
                                <span>g</span>
                            </div>
                        </div>
                        <div class="range-slider">
                            <input form="filter-form" type="range" class="range-min" min="0" max="100" step="1" value="0" aria-label="Minimum protein slider">
                            <input form="filter-form" type="range" class="range-max" min="0" max="100" step="1" value="100" aria-label="Maximum protein slider">
                        </div>
                    </div>
                </div>
            </div>
            <div class="panel-foot">
                <p>Pick what’s in the fridge and we’ll show what you can make, best matches first.</p>
                <button type="button" class="link-btn" id="more-choices-btn" aria-expanded="false" aria-controls="more-choices">More choices</button>
                <button type="button" class="link-btn quiet" id="clear-filters">Clear all</button>
            </div>
        </section>
    </section>

    <div id="pick" hidden></div>
    <?php
}

/**
 * Results heading: "4 recipes in your kitchen" on the left, a quiet note on the right.
 * JS fills both; the data- attributes hold the wording per scope.
 */
function getLibraryBar()
{
    ?>
    <div class="bar">
        <h2 id="count"
            data-any="to choose from" data-mine="in your kitchen"
            data-follow="from people you follow" data-all="from the community">Recipes</h2>
        <span class="sub" id="csub"
            data-any="Showing every recipe" data-mine="Showing all saved recipes"
            data-follow="Showing recipes from people you follow" data-all="Showing public recipes"></span>
    </div>
    <?php
}

/** Inert template for JS to clone into #recipe-list when nothing matches. */
function getEmptyStateTemplate()
{
    ?>
    <template id="empty-state-template">
        <div class="empty">
            <h3 class="empty-title">Nothing fits all of that yet</h3>
            <p class="empty-text">Try loosening a filter, or look in Discover.</p>
            <button type="button" class="btn empty-clear">Clear filters</button>
        </div>
    </template>
    <?php
}

function getExpandedModal()
{
    ?>
    <!-- Recipe view. assets/recipe-modal.js fills it; ingredients stay in view while the steps scroll. -->
    <div class="modal hidden" id="expanded-modal" role="dialog" aria-modal="true" aria-labelledby="recipe-view-title">
        <button type="button" class="close-button" aria-label="Close">&times;</button>
        <div class="dlg rv">
            <div class="rvh">
                <div class="expanded-recipe-image"></div>
                <div class="rv-info">
                    <div class="recipe-owner"></div>
                    <h2 class="recipe-title" id="recipe-view-title"></h2>
                    <p class="recipe-forked-from" hidden></p>
                    <p class="recipe-source" hidden></p>
                    <div class="recipe-description"></div>
                    <div class="rv-stats">
                        <span class="course"><span class="course-type"></span></span>
                        <span class="views"></span>
                        <span class="rv-saves"></span>
                        <span class="rv-forks"></span>
                    </div>
                    <div class="recipe-meta"><div class="recipe-time"></div></div>
                    <div class="recipe-actions"></div>
                    <div class="recipe-tags"></div>
                </div>
            </div>
            <div class="rvb">
                <aside class="ingredients">
                    <div class="flex">
                        <h3>Ingredients</h3>
                        <button type="button" class="add-all-button">Add to list</button>
                    </div>
                    <!-- Servings and measures: assets/recipe-modal.js + assets/measure.js -->
                    <div class="rv-scale">
                        <div class="rv-servings" role="group" aria-label="Servings">
                            <button type="button" class="rv-servings-btn" data-step="-1" aria-label="Fewer servings">
                                <span class="material-symbols-outlined" aria-hidden="true">remove</span></button>
                            <span class="rv-servings-value" aria-live="polite"></span>
                            <button type="button" class="rv-servings-btn" data-step="1" aria-label="More servings">
                                <span class="material-symbols-outlined" aria-hidden="true">add</span></button>
                        </div>
                        <div class="rv-units" role="group" aria-label="Show measures as"></div>
                    </div>
                    <p class="rv-hint">Tap an ingredient to tick it off while you cook.</p>
                    <div class="ingredient-list"></div>
                    <div class="macros">
                        <h3>Nutrition <small>per serving</small></h3>
                        <div class="macro-list"></div>
                    </div>
                </aside>
                <div class="rv-steps">
                    <h3>Steps</h3>
                    <p class="rv-steps-note" hidden></p>
                    <div class="steps"></div>
                </div>
            </div>
        </div>
    </div>
    
    <?php
        $user = getUser();
        if (!$user) return;
    ?>

    <div class="modal hidden" id="profile-modal">
        <div class="user-info"><?php echo htmlspecialchars($user['username']); ?></div>
        <div class="flex">
            <a href="/user/<?php echo htmlspecialchars($user['username']); ?>"><span class="material-symbols-outlined" aria-hidden="true">person</span> View profile</a>
            <!-- Phones hide these in the top bar, so they live here too -->
            <a class="sm-only" href="/plan"><span class="material-symbols-outlined" aria-hidden="true">calendar_month</span> Weekly plan</a>
            <a class="sm-only" href="#" data-proxy=".social-tab"><span class="material-symbols-outlined" aria-hidden="true">group</span> Groups</a>
            <a class="sm-only" href="#" data-proxy="#nav-saved"><span class="material-symbols-outlined" aria-hidden="true">bookmark</span> Saved</a>
            <a href="/account"><span class="material-symbols-outlined" aria-hidden="true">settings</span> Account and privacy</a>
            <!-- A form, not a link: logging out changes state, so it is a POST (another site can't trigger it) -->
            <form method="POST" action="/auth/logout.php" class="menu-form">
                <?= csrfField() ?>
                <button type="submit" class="menu-link"><span class="material-symbols-outlined" aria-hidden="true">logout</span> Log out</button>
            </form>
        </div>
        <button type="button" id="theme-toggle">
            <span class="material-symbols-outlined">dark_mode</span>
            <span class="theme-label">Dark mode</span>
        </button>
    </div>
    <?php
}

/** A one-time message after a redirect (account changes, Google connected, account deleted). */
function getFlash()
{
    foreach (['flash' => 'flash', 'flash_error' => 'flash flash-error'] as $key => $class) {
        if (empty($_SESSION[$key])) continue;
        echo '<p class="' . $class . '" role="status">' . htmlspecialchars((string)$_SESSION[$key]) . '</p>';
        unset($_SESSION[$key]);
    }
}

/** Links every visitor must be able to find: privacy policy, terms, contact and reporting content. */
function getFooter()
{
    $mail = htmlspecialchars(siteContactEmail());
    ?>
    <footer class="site-foot">
        <a href="/privacy">Privacy policy</a>
        <a href="/terms">Terms</a>
        <a href="mailto:<?= $mail ?>?subject=FoodDecider">Contact</a>
        <a href="mailto:<?= $mail ?>?subject=Report%20content%20on%20FoodDecider">Report content</a>
    </footer>
    <?php
}

function getLoginModal()
{
    ?>
    <div id="login-modal" class="modal hidden" role="dialog" aria-modal="true" aria-labelledby="login-title">
        <button type="button" class="close-button" aria-label="Close">&times;</button>
        <div class="dlg auth">
            <h2 id="login-title">Welcome to FoodDecider</h2>
            <p class="auth-lead">Save recipes, write your own, and share shopping lists with the people you cook with.</p>

            <div class="seg auth-tabs" role="tablist">
                <button type="button" role="tab" class="selected" aria-selected="true" data-tab="login">Log in</button>
                <button type="button" role="tab" aria-selected="false" data-tab="signup">Sign up</button>
            </div>

            <form id="login-form" method="POST" action="/auth/login.php" class="fm" data-tab-panel="login">
                <?= csrfField() ?>
                <div><label class="l" for="login-user">Email or username</label>
                    <input class="in-t" id="login-user" type="text" name="user" autocomplete="username" required></div>
                <div><label class="l" for="login-password">Password</label>
                    <input class="in-t" id="login-password" type="password" name="password" autocomplete="current-password" required></div>
                <p class="form-error" role="alert" hidden></p>
                <button type="submit" class="btn p">Log in</button>
            </form>

            <!-- method/action: without them a press of Enter before the script loads sent the password in the URL (GET) -->
            <form id="signup-form" class="fm" data-tab-panel="signup" method="POST" action="/auth/signup.php" enctype="multipart/form-data" hidden>
                <?= csrfField() ?>
                <div><label class="l" for="email">Email</label>
                    <input class="in-t" autocomplete="email" id="email" type="email" name="email" required></div>
                <div><label class="l" for="username">Username</label>
                    <input class="in-t" autocomplete="username" id="username" type="text" name="username" required
                           minlength="3" maxlength="30" pattern="[A-Za-z0-9][A-Za-z0-9_.\-]{2,29}"
                           title="3-30 letters, numbers, dots, dashes or underscores"></div>
                <div><label class="l" for="password">Password</label>
                    <input class="in-t" id="password" type="password" name="password" autocomplete="new-password" required minlength="8">
                    <small class="field-hint">At least 8 characters</small></div>
                <div><label class="l" for="picture">Profile picture <small>(optional)</small></label>
                    <input id="picture" type="file" name="picture" accept="image/jpeg,image/png,image/webp,image/gif"
                           <?= imageRulesAttributes() ?> aria-describedby="signup-photo-message">
                    <p class="photo-message" id="signup-photo-message" role="alert" hidden></p></div>
                <label class="auth-terms"><input type="checkbox" name="accept_terms" value="1" required>
                    <span>I am at least 13 and accept the <a href="/terms" target="_blank">terms</a>. I have read the <a href="/privacy" target="_blank">privacy policy</a>.</span></label>
                <p class="form-error" role="alert" hidden></p>
                <button type="submit" class="btn p">Create account</button>
            </form>

            <?php if (googleConfigured()): ?>
                <div class="auth-or"><span>or</span></div>
                <a class="btn auth-google" href="/auth/google.php?return=<?= rawurlencode(safeReturnPath($_SERVER['REQUEST_URI'] ?? '/')) ?>">
                    <svg class="auth-google-icon" width="18" height="18" viewBox="0 0 48 48" aria-hidden="true">
                        <path fill="#EA4335" d="M24 9.5c3.5 0 6.6 1.2 9.1 3.6l6.8-6.8C35.8 2.4 30.3 0 24 0 14.6 0 6.6 5.4 2.6 13.3l7.9 6.2C12.4 13.7 17.7 9.5 24 9.5z"/>
                        <path fill="#4285F4" d="M46.1 24.5c0-1.6-.1-3.1-.4-4.5H24v9h12.4c-.5 2.9-2.2 5.3-4.6 6.9l7.4 5.7c4.3-4 6.9-9.9 6.9-17.1z"/>
                        <path fill="#FBBC05" d="M10.5 28.6c-.5-1.4-.8-3-.8-4.6s.3-3.2.8-4.6l-7.9-6.2C.9 16.6 0 20.2 0 24s.9 7.4 2.6 10.8l7.9-6.2z"/>
                        <path fill="#34A853" d="M24 48c6.5 0 11.9-2.1 15.9-5.8l-7.4-5.7c-2.1 1.4-4.8 2.3-8.5 2.3-6.3 0-11.6-4.2-13.5-10l-7.9 6.2C6.6 42.6 14.6 48 24 48z"/>
                    </svg>Continue with Google</a>
                <p class="auth-legal">Continuing with Google creates an account if you don’t have one, under our <a href="/terms" target="_blank">terms</a> and <a href="/privacy" target="_blank">privacy policy</a>.</p>
            <?php endif; ?>
        </div>
    </div>
    <?php
}

function getFilterMenu()
{
    ?>
    <!-- Holds the filter state that the home page filters write into (assets/hero-filters.js).
         Every filter is shown in the hero now, so this is never opened. -->
    <div class="modal hidden" id="filter-menu" aria-hidden="true">
        <span class="close-button">&times;</span>
        <form id="filter-form">
            <fieldset>
                <legend>Filter recipes</legend>
                <div class="meta-data-container">
                    <div class="course-types-container">
                        <p>Course types</p>
                    </div>
                    <div class="tags-container">
                        <p>Tags</p>
                        <div class="tags"></div>
                        <div class="tag-input-row">
                            <input type="text" id="custom-tag-input" maxlength="30" placeholder="Add your own tag" autocomplete="off">
                            <button type="button" id="add-tag-button">Add</button>
                            <div id="tag-suggestions" class="autocomplete-list"></div>
                        </div>
                        <div id="selected-tags-list" class="selected-tags-list"></div>
                    </div>
                    <input type="hidden" name="tags" id="selected-tags" value="[]">
                </div>
                <!-- <input type="hidden" name="tags" id="selected-tags"> -->
                <input type="hidden" name="course" id="selected-course">

                <div class="ingredients-container" data-plain-ingredients>
                    <p>Ingredients</p>
                    <div id="ingredient-list">
                        <div class="ingredient-item">
                            <span>•</span>
                            <input class="ingredient-text" name="ingredients[]" placeholder="Enter an ingredient" autocomplete="off">
                            <button type="button" class="remove-ingredient" aria-label="Remove ingredient">×</button>
                            <div class="autocomplete-list"></div>
                        </div>
                    </div>
                    <button type="button" id="add-ingredient">+ Add ingredient</button>
                    <label>Recipe must contain
                        <select name="ingredients_match">
                            <option value="all">all of them</option>
                            <option value="any">any of them</option>
                        </select>
                    </label>
                </div>

                <div class="time-filter-container flex">
                    <div>
                        <label for="time">Time</label>
                        <input type="text" name="time" id="time">
                    </div>
                    <div>
                        <label for="include_cook_time">Include cook time?</label>
                        <input type="checkbox" name="include_cook_time" id="include_cook_time">
                    </div>
                </div>
                
                <input type="submit" value="Apply filters">
                <button type="reset">Clear Filters</button>
            </fieldset>
        </form>
    </div>
    <?php
}

function addEditModal()
{
    ?>
    <div class="modal hidden" id="add-choice" role="dialog" aria-modal="true" aria-labelledby="add-choice-title">
        <button type="button" class="close-button" aria-label="Close">&times;</button>
        <h2 id="add-choice-title">Add a recipe</h2>
        <p class="choice-sub">How would you like to start?</p>
        <div class="add-options">
            <button type="button" class="add-option" id="add-from-url">
                <span class="material-symbols-outlined icon-background" aria-hidden="true">link</span>
                <span class="add-option-text">
                    <strong>Import from a link</strong>
                    <small>Paste a recipe page. We fill in the ingredients, steps and tags for you.</small>
                </span>
                <span class="material-symbols-outlined add-option-go" aria-hidden="true">arrow_forward</span>
            </button>
            <button type="button" class="add-option" id="add-manually">
                <span class="material-symbols-outlined icon-background" aria-hidden="true">edit_note</span>
                <span class="add-option-text">
                    <strong>Write it yourself</strong>
                    <small>Start from an empty recipe. Perfect for family classics.</small>
                </span>
                <span class="material-symbols-outlined add-option-go" aria-hidden="true">arrow_forward</span>
            </button>
        </div>
    </div>

    <div class="modal hidden" id="add-from-url-modal" role="dialog" aria-modal="true" aria-labelledby="import-title">
        <button type="button" class="close-button" aria-label="Close">&times;</button>
        <form id="import-url-form">
            <span class="material-symbols-outlined icon-background" aria-hidden="true">link</span>
            <h2 id="import-title">Import from a link</h2>
            <p class="choice-sub">Paste the address of a recipe page. We read it and save it to My kitchen, so you can check it over.</p>
            <label class="l" for="url">Recipe link</label>
            <input class="in-t" type="text" name="url" id="url" placeholder="https://" inputmode="url" autocomplete="off" required>
            <p class="import-status" id="import-status" role="status" hidden></p>
            <button type="submit" class="btn p">Import recipe</button>
            <small class="import-note">Reading a page can take up to a minute. You can keep the window open while it works.</small>
        </form>
    </div>

    <div class="modal hidden" id="add-menu" role="dialog" aria-modal="true" aria-labelledby="form-title">
        <form id="add-recipe-form" class="fm dlg">
            <header class="form-head">
                <div>
                    <h2 class="form-title" id="form-title">Add a recipe</h2>
                    <p class="form-sub">Only a title, ingredients and steps are needed. The rest is up to you.</p>
                </div>
                <button type="button" class="close-button" aria-label="Close">&times;</button>
            </header>

            <section class="form-card" aria-labelledby="fs-basics">
                <h3 class="form-step" id="fs-basics"><span>1</span>The basics</h3>
                <div class="top2">
                    <div class="upload-box" id="uploadBox" <?= imageRulesAttributes() ?>>
                        <input name="picture" type="file" id="picture" accept="image/jpeg,image/png,image/webp,image/gif" hidden aria-describedby="photo-message">
                        <label for="picture" class="upload-label">
                            <div class="upload-content" id="uploadContent">
                                <span class="material-symbols-outlined icon-background">add_a_photo</span>
                                <p>Add a photo</p>
                                <p>Click or drop a JPG, PNG, WEBP or GIF, up to <?= (int)(IMAGE_MAX_BYTES / 1024 / 1024) ?> MB</p>
                            </div>
                            <img id="preview" class="preview hidden" alt="">
                        </label>
                        <p class="photo-message" id="photo-message" role="alert" hidden></p>
                    </div>
                    <div class="fm">
                        <div><label class="l" for="name">Title <span class="req">needed</span></label><input class="in-t" type="text" name="name" id="name" autocomplete="off" maxlength="255" placeholder="e.g. Grandma’s tomato soup" required></div>
                        <div><label class="l" for="description">One line about it</label><input class="in-t" type="text" name="description" id="description" placeholder="What makes it good, in a sentence"></div>
                        <fieldset class="origin">
                            <legend>Where it’s from</legend>
                            <div class="origin-choice" role="radiogroup" aria-label="Where it’s from">
                                <label><input type="radio" name="origin" value="link" checked><span>Website</span></label>
                                <label><input type="radio" name="origin" value="book"><span>Book</span></label>
                            </div>
                            <div class="origin-link">
                                <input class="in-t" type="text" name="link" id="link" inputmode="url" placeholder="A link to the original, if there is one" aria-label="Link to the original">
                            </div>
                            <div class="origin-book" hidden>
                                <input class="in-t" type="text" name="book_title" id="book_title" maxlength="255" placeholder="Book title, e.g. Salt, Fat, Acid, Heat" aria-label="Book title">
                                <input class="in-t" type="text" name="book_author" id="book_author" maxlength="255" placeholder="Author" aria-label="Book author">
                                <input class="in-t" type="text" name="book_page" id="book_page" maxlength="20" inputmode="numeric" placeholder="Page" aria-label="Page">
                            </div>
                        </fieldset>
                    </div>
                </div>
            </section>

            <section class="form-card" aria-labelledby="fs-details">
                <h3 class="form-step" id="fs-details"><span>2</span>Details</h3>
                <div class="details-grid">
                    <div>
                        <label class="l" for="course">What kind of meal</label>
                        <select class="course-dropdown in-t" name="course" id="course"></select>
                    </div>
                    <div>
                        <label class="l" for="servings">Servings</label>
                        <input class="in-t" type="number" name="servings" id="servings" min="1" max="100" value="4">
                    </div>
                    <fieldset class="details-time">
                        <legend>How long does it take?</legend>
                        <div class="tbox">
                            <div class="tin">
                                <div id="prep-wrap" hidden><label for="prep">Prep</label><input type="number" name="prep" id="prep" min="0"></div>
                                <div><label for="cook" id="cook-label">Total time</label><input type="number" name="cook" id="cook" min="1" placeholder="30"></div>
                                <span class="u">min</span>
                                <span class="u" id="time-sum"></span>
                            </div>
                            <label class="sw"><input type="checkbox" id="split-time" role="switch"><span>Split into prep and cook time</span></label>
                        </div>
                    </fieldset>
                </div>
            </section>

            <section class="form-card" aria-labelledby="fs-tags">
                <h3 class="form-step" id="fs-tags"><span>3</span>Tags</h3>
                <p class="form-hint">A few tags help people (and the decider) find it. Tap to add.</p>
                <div class="tags-container"><div class="tags chips" aria-label="Chosen tags"></div></div>
                <div class="tag-search">
                    <input type="text" class="in-t tag_search" placeholder="Search or make your own tag" aria-label="Search or make your own tag">
                    <button type="button" id="add-tag" class="btn">Add</button>
                    <div class="search-results"></div>
                </div>
                <div class="tag-suggestions"><div class="suggested-tags chips"></div></div>
            </section>

            <div class="rvb form-lists">
                <section class="form-card" aria-labelledby="fs-ingredients">
                    <h3 class="form-step" id="fs-ingredients"><span>4</span>Ingredients <span class="req">needed</span></h3>
                    <p class="form-hint">One per line, amount first: “300 g pasta”. Enter adds the next line.</p>
                    <div id="ingredients">
                        <div class="section-group" data-section="0">
                            <?php titleInput('ingredient_sections'); ?>
                            <div class="ingredients-container">
                                <div class="ingredient-item">
                                    <span aria-hidden="true">•</span>
                                    <input type="text" name="ingredient_sections[0][ingredients][]" class="ingredient-text" autocomplete="off" placeholder="e.g. 300 g pasta" aria-label="Ingredient">
                                    <button type="button" class="row-remove" aria-label="Remove this line">&times;</button>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="list-actions">
                        <button type="button" class="btn" id="add-ingredient"><span class="material-symbols-outlined" aria-hidden="true">add</span>Ingredient</button>
                        <?php addSection('add-ingredient-section'); ?>
                    </div>
                    <div class="autocomplete-list"></div>
                </section>
                <section class="form-card" aria-labelledby="fs-steps">
                    <h3 class="form-step" id="fs-steps"><span>5</span>Steps <span class="req">needed</span></h3>
                    <p class="form-hint">Short steps are easier to follow at the stove.</p>
                    <div id="instructions">
                        <div class="section-group" data-section="0">
                            <?php titleInput('step_sections'); ?>
                            <div class="instruction-container">
                                <div class="instruction-box">
                                    <span class="instruction-number">01</span>
                                    <input class="instruction-text" type="text" name="step_sections[0][steps][]" placeholder="Describe the step" aria-label="Step">
                                    <button type="button" class="row-remove" aria-label="Remove this step">&times;</button>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="list-actions">
                        <button type="button" class="btn" id="add-step"><span class="material-symbols-outlined" aria-hidden="true">add</span>Step</button>
                        <?php addSection('add-step-section'); ?>
                    </div>
                </section>
            </div>

            <div class="save">
                <div class="seg" id="public-checkbox-container" role="group" aria-label="Who can see it">
                    <button type="button" class="private-button" id="private">Private</button>
                    <button type="button" class="public-button selected" id="public">Public</button>
                    <input type="hidden" name="public" id="save-as-public" value="1">
                </div>
                <span class="form-status" id="form-status" aria-live="polite"></span>
                <button type="submit" class="btn p save-recipe-button">Save recipe</button>
            </div>
        </form>
    </div>

    <?php
}

function addSection($id) {
    ?>
    <button type="button" class="add-section" id="<?php echo htmlspecialchars($id); ?>">
        <span class="material-symbols-outlined" aria-hidden="true">segment</span>
        <span>Add a section</span>
    </button>
    <?php
}

function titleInput($name){
    ?>
    <div class="flex section-title">
        <input class="section-title-input" type="text" name="<?php echo htmlspecialchars($name); ?>[0][title]"
        placeholder="Section name, like “For the sauce” (optional)" value="" aria-label="Section name">
    </div>
    <?php
}
?>
