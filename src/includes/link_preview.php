<?php
/**
 * Link previews: the card Discord, Slack, iMessage, WhatsApp, Messenger, X... show when someone
 * pastes a link to a recipe or a profile.
 *
 * Those sites don't run JavaScript: they download the page once and read the <meta property="og:...">
 * tags in its <head>. So the tags are printed here by PHP, from the database, for:
 *   /recipe/12        title, "45 min · Serves 4 · 520 kcal · 38 g protein" + description, the photo
 *   /user/anna        "Anna on FoodDecider", bio, profile picture
 *   everything else   the site's name and what it does
 *
 * Images: our pictures are WebP, which some of those sites (LinkedIn, older Facebook/WhatsApp
 * crawlers) don't show. So the first time a page is shared, a JPEG copy is made next to the photo:
 *   recipes   1200 x 630, the shape every one of them shows as a large picture
 *   profiles  512 x 512
 * Private recipes get no preview: the crawler isn't logged in, so getRecipe() doesn't return them.
 */

require_once __DIR__ . '/config.php';

const SITE_NAME        = 'FoodDecider';
const SITE_DESCRIPTION = 'Save recipes from any site, decide what to cook, plan your week and share shopping lists.';
const PREVIEW_COLOR    = '#E0563F';   // --berry: the stripe beside the Discord card

/** Prints the tags. $p: title, description, url (path), image (absolute URL or null), image_w, image_h, type, large */
function printLinkPreview(array $p): void {
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $url = appUrl() . ($p['url'] ?? '/');
    $title = $p['title'] ?? SITE_NAME;
    $description = previewText($p['description'] ?? SITE_DESCRIPTION, 200);

    echo "\n    <!-- Link preview cards (Discord, Slack, iMessage...): includes/link_preview.php -->\n";
    echo "    <meta name=\"description\" content=\"{$e($description)}\">\n";
    echo "    <link rel=\"canonical\" href=\"{$e($url)}\">\n";
    echo "    <meta property=\"og:site_name\" content=\"" . SITE_NAME . "\">\n";
    echo "    <meta property=\"og:type\" content=\"{$e($p['type'] ?? 'website')}\">\n";
    echo "    <meta property=\"og:title\" content=\"{$e($title)}\">\n";
    echo "    <meta property=\"og:description\" content=\"{$e($description)}\">\n";
    echo "    <meta property=\"og:url\" content=\"{$e($url)}\">\n";
    if (!empty($p['image'])) {
        echo "    <meta property=\"og:image\" content=\"{$e($p['image'])}\">\n";
        if (str_ends_with(parse_url($p['image'], PHP_URL_PATH) ?? '', '.jpg')) {
            echo "    <meta property=\"og:image:type\" content=\"image/jpeg\">\n";
        }
        if (!empty($p['image_w'])) {
            echo "    <meta property=\"og:image:width\" content=\"" . (int)$p['image_w'] . "\">\n";
            echo "    <meta property=\"og:image:height\" content=\"" . (int)$p['image_h'] . "\">\n";
        }
        echo "    <meta property=\"og:image:alt\" content=\"{$e($p['image_alt'] ?? $title)}\">\n";
    }
    $card = !empty($p['image']) && !empty($p['large']) ? 'summary_large_image' : 'summary';
    echo "    <meta name=\"twitter:card\" content=\"$card\">\n";
    echo "    <meta name=\"theme-color\" content=\"" . PREVIEW_COLOR . "\">\n";
}

/** One line of plain text, cut at a word near $max characters. */
function previewText(?string $text, int $max): string {
    $text = trim(preg_replace('/\s+/u', ' ', strip_tags((string)$text)));
    if (mb_strlen($text) <= $max) return $text;
    $cut = mb_substr($text, 0, $max - 1);
    $space = mb_strrpos($cut, ' ');
    if ($space !== false && $space > $max * 0.6) $cut = mb_substr($cut, 0, $space);
    return rtrim($cut, " ,.;:-") . '…';
}

function formatMinutes(?int $minutes): ?string {
    if (!$minutes || $minutes <= 0) return null;
    if ($minutes < 60) return "$minutes min";
    $h = intdiv($minutes, 60);
    $m = $minutes % 60;
    return $m ? "{$h} h {$m} min" : "{$h} h";
}

/** Tags for a recipe page. $recipe: a row from getRecipe(). */
function recipeLinkPreview(array $recipe): void {
    $facts = [];
    if ($t = formatMinutes((int)($recipe['total_time_minutes'] ?: $recipe['prep_time_minutes']))) $facts[] = "⏱ $t";
    if (!empty($recipe['servings'])) $facts[] = 'Serves ' . (int)$recipe['servings'];

    // Calories and protein per serving, when most of the ingredients have nutrition
    try {
        require_once __DIR__ . '/nutrition.php';
        $n = recipeNutrition([(int)$recipe['id']])[(int)$recipe['id']] ?? null;
        if ($n && $n['kcal'] && $n['total'] && $n['matched'] / $n['total'] >= 0.6) {
            $facts[] = $n['kcal'] . ' kcal';
            if ($n['protein']) $facts[] = round($n['protein']) . ' g protein';
            $facts[count($facts) - 1] .= ' per serving';
        }
    } catch (Throwable $e) {
        error_log('recipeLinkPreview nutrition: ' . $e->getMessage());
    }

    $by = $recipe['original_author'] ?: ($recipe['source_name'] ?? null) ?: $recipe['owner_username'];
    if (!empty($recipe['book_title'])) {          // from a cookbook: "by Jamie Oliver, from “5 Ingredients”"
        $book = '“' . $recipe['book_title'] . '”';
        $by = $recipe['original_author'] ? $recipe['original_author'] . ", from $book" : null;
        $fromBook = $by ? null : $book;
    }
    $line = implode(' · ', $facts);
    $about = trim((string)$recipe['description']);
    $description = trim($line . ($line && $about ? ' — ' : '') . $about);
    if ($description === '') $description = 'A recipe on ' . SITE_NAME;
    if ($by) $description = previewText($description, 170) . " · by $by";
    elseif (!empty($fromBook)) $description = previewText($description, 170) . " · from $fromBook";

    $image = previewImage('recipe', $recipe['image_base'] ?? null);
    printLinkPreview([
        'type'        => 'article',
        'title'       => $recipe['title'],
        'description' => $description,
        'url'         => '/recipe/' . (int)$recipe['id'],
        'image'       => $image['url'] ?? null,
        'image_w'     => $image['w'] ?? null,
        'image_h'     => $image['h'] ?? null,
        'image_alt'   => $recipe['title'],
        'large'       => true,
    ]);
}

/** Tags for a profile page. $user: a row from grabUserInfo(). */
function userLinkPreview(array $user): void {
    $bio = trim((string)($user['bio'] ?? ''));
    $count = null;
    try {
        $stmt = db()->prepare("SELECT COUNT(*) FROM recipes WHERE owner_id = :id AND is_public = '1'");
        $stmt->execute([':id' => $user['id']]);
        $count = (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        // no count then
    }
    $facts = [];
    if ($count) $facts[] = $count === 1 ? '1 recipe' : "$count recipes";
    if (!empty($user['followers_count'])) $facts[] = $user['followers_count'] . ' followers';
    $line = implode(' · ', $facts);

    $image = previewImage('profile', $user['image_base'] ?? null);
    printLinkPreview([
        'type'        => 'profile',
        'title'       => $user['username'] . ' on ' . SITE_NAME,
        'description' => trim($line . ($line && $bio ? ' — ' : '') . $bio) ?: 'Recipes by ' . $user['username'] . ' on ' . SITE_NAME,
        'url'         => '/user/' . rawurlencode($user['username']),
        'image'       => $image['url'] ?? null,
        'image_w'     => $image['w'] ?? null,
        'image_h'     => $image['h'] ?? null,
        'large'       => false,
    ]);
}

/**
 * The JPEG copy of a picture for previews, made the first time it's needed:
 * ['url' => absolute URL, 'w' => ..., 'h' => ...], or null (no picture, or it couldn't be made).
 * The file name has the picture's own random part, so a new photo gets a new preview image.
 */
function previewImage(string $type, ?string $base): ?array {
    if (!$base || !preg_match('/^[A-Za-z0-9_.-]+$/', $base)) return null;
    [$w, $h] = $type === 'recipe' ? [1200, 630] : [512, 512];

    $dir = __DIR__ . '/../uploads/preview_pictures';
    $file = "$dir/{$base}.jpg";
    $url = appUrl() . '/uploads/preview_pictures/' . rawurlencode($base) . '.jpg';
    if (is_file($file)) return ['url' => $url, 'w' => $w, 'h' => $h];

    $source = __DIR__ . "/../uploads/{$type}_pictures/{$base}.webp";
    if (!is_file($source)) return null;
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return null;

    try {
        if (class_exists('Imagick')) {
            $img = new Imagick($source);
            $img->setImageBackgroundColor('white');
            $img = $img->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);   // transparent PNGs: white, not black
            $img->cropThumbnailImage($w, $h);                            // fill the frame, crop the overflow (centered)
            $img->setImagePage(0, 0, 0, 0);
            $img->setImageFormat('jpeg');
            $img->setImageCompressionQuality(84);
            $img->stripImage();
            $bytes = $img->getImageBlob();
            $img->clear();
        } else {
            $src = @imagecreatefromwebp($source);
            if (!$src) return null;
            $sw = imagesx($src);
            $sh = imagesy($src);
            $scale = max($w / $sw, $h / $sh);
            $cw = (int)round($w / $scale);
            $chh = (int)round($h / $scale);
            $dst = imagecreatetruecolor($w, $h);
            imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
            imagecopyresampled($dst, $src, 0, 0, (int)(($sw - $cw) / 2), (int)(($sh - $chh) / 2), $w, $h, $cw, $chh);
            ob_start();
            imagejpeg($dst, null, 84);
            $bytes = ob_get_clean();
        }
    } catch (Throwable $e) {
        error_log("previewImage $base: " . $e->getMessage());
        return null;
    }

    // Write next to it and rename, so a crawler never gets half a file
    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (!$bytes || file_put_contents($tmp, $bytes) === false || !rename($tmp, $file)) {
        @unlink($tmp);
        return null;
    }
    return ['url' => $url, 'w' => $w, 'h' => $h];
}

/** Tags for every other page. */
function siteLinkPreview(string $title = SITE_NAME, string $path = '/'): void {
    printLinkPreview(['title' => $title, 'url' => $path, 'description' => SITE_DESCRIPTION]);
}
