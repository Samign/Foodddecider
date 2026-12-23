<?php
// /privacy: the privacy policy (GDPR article 13). Keep it true: when the site starts storing something
// new, or uses a new outside service, update this page in the same change.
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
    <title>Privacy policy - FoodDecider</title>
    <?php siteLinkPreview('Privacy policy - FoodDecider', '/privacy'); ?>
</head>
<body>
    <div class="modal-overlay hidden" id="modal-overlay"></div>
    <?php getNavBar(); ?>
    <?php getExpandedModal(); ?>

    <main class="text-page">
        <h1>Privacy policy</h1>
        <p class="updated">Last updated 17 December 2026</p>

        <p>FoodDecider is run by <?= $owner ?>, who is responsible for your personal data here (the “controller” under the EU General Data Protection Regulation, GDPR). Questions, requests and complaints: <a href="mailto:<?= $mail ?>"><?= $mail ?></a>.</p>
        <p>In short: we keep what you need to use FoodDecider, nothing for advertising, no tracking or analytics, and you can download or delete all of it yourself under <a href="/account">Account and privacy</a>.</p>

        <h2>What we store, why, and on what legal basis</h2>
        <table>
            <tr><th>What</th><th>Why</th><th>Legal basis</th></tr>
            <tr><td>Your account: email, username, password (stored only as a one-way hash), or your Google account id if you use Google sign-in, and when you joined</td>
                <td>To give you an account and let you log in</td><td>Our agreement with you (GDPR art. 6(1)(b))</td></tr>
            <tr><td>Your profile picture: the one you upload, the picture from your Google account if you sign up with Google, or a generated pattern</td>
                <td>To show who wrote a recipe or is in a group</td><td>Our agreement with you</td></tr>
            <tr><td>What you add: recipes and their photos, tags, saved recipes, who you follow, groups and invitations, shopping lists, your weekly plan and daily nutrition goals</td>
                <td>That is the service</td><td>Our agreement with you</td></tr>
            <tr><td>Which recipes you opened, for 90 days</td>
                <td>View counts, and sorting by “My go-to recipes”</td><td>Legitimate interest (art. 6(1)(f)): a useful site. You can object, see below</td></tr>
            <tr><td>Your IP address and browser details in the server’s logs; scrambled (hashed) IP addresses and account names in our anti-abuse counters</td>
                <td>Keeping the site running and safe: stopping password guessing, spam sign-ups and overload</td><td>Legitimate interest (security)</td></tr>
        </table>
        <p>Photo metadata, including where a photo was taken, is removed from every picture before it is stored.</p>

        <h2>Who can see what</h2>
        <p><strong>Everyone, also without an account:</strong> your username, profile picture, the recipes you make public, how many people follow you and whom you follow, and who follows you.</p>
        <p><strong>Only you:</strong> your email, private recipes, saved recipes, weekly plan and goals, and your own shopping lists. <strong>People in your groups:</strong> the group members and the shopping lists you share with that group.</p>
        <p>Recipes you import from a link are public unless you change that, like recipes you write.</p>

        <h2>Cookies and storage in your browser</h2>
        <p>One cookie keeps you logged in. Your browser also remembers your light or dark theme, your preferred measures, and the shopping list you opened last. All of this is needed for the site to work as you asked, so we don’t ask for consent. There are no analytics, advertising or tracking cookies, and no third-party scripts.</p>

        <h2>Other companies involved</h2>
        <ul>
            <!-- Running on a rented server (VPS)? Add the hosting company here: it holds the data too. -->
            <li><strong>Cloudflare, Inc.</strong> carries the traffic between your browser and our server, and in doing so handles your IP address and the pages you request. It acts on our behalf, under its data processing terms.</li>
            <li><strong>Google</strong>, only if you choose “Continue with Google”: Google tells us your name, email address, profile picture and account id, and knows that you signed in to FoodDecider. Google handles that under <a href="https://policies.google.com/privacy" rel="noopener">its own privacy policy</a>.</li>
        </ul>
        <p>Both are US companies. Transfers to them rely on the EU–US Data Privacy Framework (the European Commission’s adequacy decision of July 2023) and the EU’s standard contractual clauses. Fonts and icons are served from our own server, so loading a page doesn’t contact Google.</p>
        <p>When you import a recipe from a link, our server fetches that page and its photo, so the other site sees our server, not you. The recipe is read by an AI model that runs on our own server; nothing is sent to an outside AI service. We never sell your data or share it for advertising.</p>

        <h2>How long we keep it</h2>
        <ul>
            <li>Your account and everything in it: until you delete your account. Deleting removes it from the live site at once; our backups roll over and are gone within 7 days.</li>
            <li>Which recipes you opened: 90 days.</li>
            <li>Anti-abuse counters: one day. Server logs: overwritten automatically as they fill up, normally within a few weeks.</li>
        </ul>

        <h2>Your rights</h2>
        <p>You can ask to see your data, to correct it, to have it deleted, to limit how we use it, to get it in a format you can take elsewhere, and to object to what we do on the basis of legitimate interest. Most of this you can do yourself under <a href="/account">Account and privacy</a>: download all your data, change your email or password, delete your account. For anything else, write to <a href="mailto:<?= $mail ?>"><?= $mail ?></a>; we answer within a month.</p>
        <p>You can also complain to the Swedish data protection authority, <a href="https://www.imy.se" rel="noopener">Integritetsskyddsmyndigheten (IMY)</a>, or the authority where you live.</p>

        <h2>Children</h2>
        <p>You must be at least 13 to have an account.</p>

        <h2>Security</h2>
        <p>Passwords are stored as one-way hashes, traffic is encrypted (HTTPS), and access to the server and database is limited. If a breach puts your data at risk, we tell the supervisory authority within 72 hours and tell you when the risk to you is high.</p>

        <h2>Changes</h2>
        <p>When this policy changes, the date at the top changes. For important changes we tell logged-in users on the site.</p>
    </main>

    <?php $loggedIn ? addEditModal() : getLoginModal(); ?>
    <?php getFooter(); ?>
    <script type="module" src="/assets/main.js"></script>
</body>
</html>
