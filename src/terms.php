<?php
// /terms: terms of use, including how to report content and how moderation works
// (EU Digital Services Act articles 14, 16 and 17).
require_once __DIR__ . '/includes/session.php';
require_once __DIR__ . '/includes/modules.php';

$loggedIn = isset($_SESSION['user_id']);
$mail = htmlspecialchars(siteContactEmail());
$owner = htmlspecialchars(SITE_OWNER_NAME);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php getHeadAssets(); ?>
    <title>Terms - FoodDecider</title>
    <?php siteLinkPreview('Terms - FoodDecider', '/terms'); ?>
</head>
<body>
    <div class="modal-overlay hidden" id="modal-overlay"></div>
    <?php getNavBar(); ?>
    <?php getExpandedModal(); ?>

    <main class="text-page">
        <h1>Terms of use</h1>
        <p class="updated">Last updated 17 December 2026</p>

        <p>FoodDecider is a free service run by <?= $owner ?> (contact: <a href="mailto:<?= $mail ?>"><?= $mail ?></a>). By creating an account you accept these terms. How we handle personal data is in the <a href="/privacy">privacy policy</a>.</p>

        <h2>Your account</h2>
        <ul>
            <li>You must be at least 13 years old.</li>
            <li>Keep your password to yourself. You are responsible for what happens in your account.</li>
            <li>You can delete your account at any time under <a href="/account">Account and privacy</a>.</li>
        </ul>

        <h2>Your content</h2>
        <p>Recipes, photos and other things you add stay yours. You let FoodDecider store and show them as the site works: public recipes to everyone, private ones only to you, shared shopping lists to your group. This permission ends when you delete the content or your account, except for copies other people made with “Fork”, which belong to them.</p>
        <p>Only add what you have the right to share. When you import a recipe from another site, FoodDecider keeps a copy with a link to the original and its author. If you hold the rights to something here and want it removed, write to us (see below) and we will take it down.</p>

        <h2>Rules</h2>
        <p>Don’t use FoodDecider to post anything illegal; to harass, threaten or impersonate anyone; to spam; or to attack, overload or scrape the site. Don’t use the recipe importer for anything other than recipes.</p>

        <h2 id="report">Reporting content, and moderation</h2>
        <p>To report something you think is illegal or breaks these rules, email <a href="mailto:<?= $mail ?>?subject=Report%20content%20on%20FoodDecider"><?= $mail ?></a> or use “Report” on the recipe. Say which page (the link), what the problem is and why, and, if you like, your name and email so we can reply. Every report is read by a person.</p>
        <p>We may remove or hide content, or suspend an account, when it is illegal or breaks these rules. If we do, we tell the person who posted it what we did and why, unless the law or safety stops us, and they can reply to the same address to ask us to look again. We don’t use automated moderation.</p>

        <h2>Nutrition information</h2>
        <p>Calories, protein and other nutrition figures are estimates worked out from public food databases. They aren’t medical or dietary advice.</p>

        <h2>The service</h2>
        <p>FoodDecider is provided free, as it is. We work to keep it running and your data safe, but we can’t promise it will always be available, and we may change or end features. If we ever close FoodDecider, we will give you time to download your data. Nothing in these terms limits rights you have as a consumer under the law where you live.</p>

        <h2>Law</h2>
        <p>These terms follow Swedish law. If they change in an important way, we tell logged-in users on the site before the change takes effect.</p>
    </main>

    <?php $loggedIn ? addEditModal() : getLoginModal(); ?>
    <?php getFooter(); ?>
    <script type="module" src="/assets/main.js"></script>
</body>
</html>
