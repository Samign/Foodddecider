<?php
// The weekly plan page (/plan). assets/plan.js builds the week from api/plan/plan.php.
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/modules.php';

$loggedIn = isset($_SESSION['user_id']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php getHeadAssets(); ?>
    <title>Weekly plan - FoodDecider</title>
</head>
<body>
    <div class="modal-overlay hidden" id="modal-overlay"></div>
    <?php getNavBar(); ?>
    <?php getExpandedModal(); ?>

    <main class="plan-page" id="plan" <?= $loggedIn ? '' : 'data-guest' ?>>
        <header class="plan-head">
            <div>
                <h1>Your week</h1>
                <p class="plan-lead">Plan what you’ll cook and see what it adds up to: calories, protein and fiber, per day and for the week.</p>
            </div>
            <?php if ($loggedIn): ?>
            <div class="week-nav" role="group" aria-label="Choose week">
                <button type="button" class="icon-btn" data-week="-1" aria-label="Previous week">
                    <span class="material-symbols-outlined" aria-hidden="true">chevron_left</span>
                </button>
                <span class="week-label" id="week-label" aria-live="polite"></span>
                <button type="button" class="icon-btn" data-week="1" aria-label="Next week">
                    <span class="material-symbols-outlined" aria-hidden="true">chevron_right</span>
                </button>
                <button type="button" class="btn week-today" data-week="0">This week</button>
            </div>
            <?php endif; ?>
        </header>

        <?php if (!$loggedIn): ?>
            <div class="empty plan-guest">
                <h3>Plan your week, see your totals</h3>
                <p>Add the recipes you want to cook to each day and FoodDecider adds up the calories, protein and fiber for you.</p>
                <button type="button" class="btn p" id="plan-login">Log in or sign up to start</button>
            </div>
        <?php else: ?>
            <section class="plan-summary" aria-label="This week in numbers">
                <div class="plan-metrics" id="plan-metrics"></div>
                <div class="plan-summary-actions">
                    <button type="button" class="btn" id="plan-goals">
                        <span class="material-symbols-outlined" aria-hidden="true">flag</span>Daily goals
                    </button>
                    <button type="button" class="btn" id="plan-repeat">
                        <span class="material-symbols-outlined" aria-hidden="true">content_copy</span>Repeat last week
                    </button>
                </div>
                <p class="plan-note" id="plan-note" hidden></p>
            </section>

            <div class="plan-days" id="plan-days" aria-busy="true">
                <p class="rv-muted">Loading your week…</p>
            </div>
        <?php endif; ?>
    </main>

    <?php $loggedIn ? addEditModal() : getLoginModal(); ?>

    <?php getFooter(); ?>
    <script type="module" src="/assets/main.js"></script>
</body>
</html>
