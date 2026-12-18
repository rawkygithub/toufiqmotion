<?php
declare(strict_types=1);

@ini_set('display_errors', '0');

require_once __DIR__ . '/api/config/config.php';
require_once __DIR__ . '/api/core/Database.php';
require_once __DIR__ . '/api/core/Request.php';
require_once __DIR__ . '/api/services/HeadTagsService.php';

$method = Request::method();
$path   = Request::path();
$rawUri = $_SERVER['REQUEST_URI'] ?? '/';
$qPos   = strpos($rawUri, '?');
$rawPath = $qPos === false ? $rawUri : substr($rawUri, 0, $qPos);
$rawQuery = $qPos === false ? '' : substr($rawUri, $qPos);

// 0. Canonical Host (www -> non-www) & Trailing Slash Normalization (301) for GET/HEAD
if ($method === 'GET' || $method === 'HEAD') {
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    if (str_starts_with($host, 'www.')) {
        $canonicalHost = substr($host, 4);
        header("Location: https://{$canonicalHost}{$rawUri}", true, 301);
        exit;
    }
    if (
        $rawPath !== '/' &&
        str_ends_with($rawPath, '/') &&
        !str_starts_with($rawPath, '/api/') &&
        !str_starts_with($rawPath, '/assets/') &&
        !str_starts_with($rawPath, '/uploads/')
    ) {
        $trimmed = '/' . trim($rawPath, '/');
        header("Location: {$trimmed}{$rawQuery}", true, 301);
        exit;
    }
}

// 1. Dynamic XML Sitemap (/sitemap.xml)
if ($path === '/sitemap.xml') {
    try {
        $pdo = Database::getConnection();
        $baseUrl = Database::canonicalDomain();

        // 1. Only published, indexable articles with non-empty slug
        $articles = $pdo->query("SELECT `slug`, `updated_at`, `created_at` FROM `articles` WHERE `published` = 1 AND `no_index` = 0 AND `slug` IS NOT NULL AND `slug` != ''")->fetchAll();

        // 2. Only published, indexable custom pages with non-empty slug
        $customPages = [];
        try {
            $customPages = $pdo->query("SELECT `slug`, `updated_at`, `created_at` FROM `pages` WHERE `status` = 'published' AND `no_index` = 0 AND `slug` IS NOT NULL AND `slug` != ''")->fetchAll();
        } catch (Throwable $e) {}

        // 3. Authoritative Core Live Pages (All 200 OK)
        $staticPages = [
            ['loc' => "{$baseUrl}/",          'priority' => '1.0', 'changefreq' => 'daily'],
            ['loc' => "{$baseUrl}/travel",    'priority' => '0.9', 'changefreq' => 'weekly'],
            ['loc' => "{$baseUrl}/lifestyle", 'priority' => '0.9', 'changefreq' => 'weekly'],
            ['loc' => "{$baseUrl}/health",    'priority' => '0.9', 'changefreq' => 'weekly'],
            ['loc' => "{$baseUrl}/work",      'priority' => '0.8', 'changefreq' => 'monthly'],
            ['loc' => "{$baseUrl}/about",     'priority' => '0.8', 'changefreq' => 'monthly'],
            ['loc' => "{$baseUrl}/contact",   'priority' => '0.8', 'changefreq' => 'monthly'],
        ];

        $xml  = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        $xml .= "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\" xmlns:news=\"http://www.google.com/schemas/sitemap-news/0.9\" xmlns:image=\"http://www.google.com/schemas/sitemap-image/1.1\">\n";

        foreach ($staticPages as $p) {
            $loc = htmlspecialchars($p['loc'], ENT_XML1, 'UTF-8');
            $xml .= "  <url>\n    <loc>{$loc}</loc>\n    <changefreq>{$p['changefreq']}</changefreq>\n    <priority>{$p['priority']}</priority>\n  </url>\n";
        }

        foreach ($articles as $a) {
            $rawDate = (string)($a['updated_at'] ?: ($a['created_at'] ?: date('Y-m-d')));
            $lastmod = explode('T', explode(' ', $rawDate)[0])[0];
            $cleanSlug = trim((string)$a['slug'], '/');
            $loc = htmlspecialchars("{$baseUrl}/article/{$cleanSlug}", ENT_XML1, 'UTF-8');
            $xml .= "  <url>\n    <loc>{$loc}</loc>\n    <lastmod>{$lastmod}</lastmod>\n    <changefreq>weekly</changefreq>\n    <priority>0.90</priority>\n  </url>\n";
        }

        foreach ($customPages as $cp) {
            $cleanSlug = trim((string)$cp['slug'], '/');
            if (in_array(strtolower($cleanSlug), ['travel', 'lifestyle', 'health', 'work', 'about', 'contact', 'home'], true)) {
                continue;
            }
            $rawDate = (string)($cp['updated_at'] ?: ($cp['created_at'] ?: date('Y-m-d')));
            $lastmod = explode('T', explode(' ', $rawDate)[0])[0];
            $loc = htmlspecialchars("{$baseUrl}/{$cleanSlug}", ENT_XML1, 'UTF-8');
            $xml .= "  <url>\n    <loc>{$loc}</loc>\n    <lastmod>{$lastmod}</lastmod>\n    <changefreq>weekly</changefreq>\n    <priority>0.85</priority>\n  </url>\n";
        }
        $xml .= "</urlset>";

        header('Content-Type: application/xml; charset=utf-8');
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');
        echo $xml;
        exit;
    } catch (Throwable $e) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo '<!-- Error generating sitemap -->';
        exit;
    }
}

// 2. Dynamic Robots.txt (/robots.txt)
if ($path === '/robots.txt') {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-cache, must-revalidate');
    try {
        $pdo = Database::getConnection();
        $stmt = $pdo->query("SELECT `value` FROM `seo_settings` WHERE `key` = 'robots_txt' LIMIT 1");
        $row = $stmt->fetch();
        $baseUrl = Database::canonicalDomain();
        $sitemapUrl = "{$baseUrl}/sitemap.xml";
        $defaultRobots = "User-agent: *\nAllow: /\nDisallow: /admin\nDisallow: /api/\n\nSitemap: {$sitemapUrl}";
        $robotsBody = ($row && !empty(trim((string)$row['value']))) ? (string)$row['value'] : $defaultRobots;
        // Automatically replace any stale localhost sitemap URL with the real canonical domain
        $robotsBody = preg_replace('#^Sitemap:\s*https?://(?:localhost|127\.0\.0\.1)(?::\d+)?/.*$#im', "Sitemap: {$sitemapUrl}", $robotsBody) ?? $robotsBody;
        if (!preg_match('#^Sitemap:\s*https?://#im', $robotsBody)) {
            $robotsBody = rtrim($robotsBody) . "\n\nSitemap: {$sitemapUrl}";
        }
        echo $robotsBody;
    } catch (Throwable $e) {
        echo "User-agent: *\nAllow: /\nDisallow: /admin\nDisallow: /api/\n\nSitemap: https://toufiqmotion.com/sitemap.xml";
    }
    exit;
}

// 3. Affiliate Link Cloaker & Conversion Redirect (/go/:slug)
if (preg_match('#^/go/([^/]+)$#', $path, $m)) {
    $slug = strtolower(trim(urldecode($m[1])));
    try {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT * FROM `affiliate_links` WHERE LOWER(`slug`) = ? AND `is_active` = 1 LIMIT 1');
        $stmt->execute([$slug]);
        $link = $stmt->fetch();

        if ($link) {
            $pdo->prepare('UPDATE `affiliate_links` SET `clicks_count` = `clicks_count` + 1, `last_clicked_at` = CURRENT_TIMESTAMP WHERE `id` = ?')
                ->execute([$link['id']]);

            $clickId = 'clk-' . (int)round(microtime(true) * 1000) . '-' . substr(bin2hex(random_bytes(2)), 0, 4);
            $pdo->prepare('
                INSERT INTO `affiliate_clicks` (`id`, `link_id`, `slug`, `merchant`, `referer`, `user_agent`, `ip`, `created_at`)
                VALUES (?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
            ')->execute([
                $clickId,
                $link['id'],
                $link['slug'],
                $link['merchant'],
                $_SERVER['HTTP_REFERER'] ?? 'Direct Navigation',
                $_SERVER['HTTP_USER_AGENT'] ?? 'Browser',
                Request::ip(),
            ]);

            header('Location: ' . $link['target_url'], true, 302);
            exit;
        }
    } catch (Throwable $e) {
        // Fallback to home on error
    }
    header('Location: /', true, 302);
    exit;
}

// 4. SEO 301/302 Redirects & Legacy Crawler 404 Logger (on GET/HEAD)
if ($method === 'GET' || $method === 'HEAD') {
    $cleanPath = strtolower(rtrim($path, '/'));
    if ($cleanPath === '') $cleanPath = '/';

    // Built-in canonical section aliases
    if ($cleanPath === '/work-with-us') {
        header('Location: /work', true, 301);
        exit;
    }
    if (preg_match('#^/category/(travel|lifestyle|health(?:-wellbeing)?)$#', $cleanPath, $catM)) {
        $dest = str_starts_with($catM[1], 'health') ? 'health' : $catM[1];
        header('Location: /' . $dest, true, 301);
        exit;
    }

    try {
        $pdo = Database::getConnection();

        // Check custom user redirects in seo_redirects table
        $redStmt = $pdo->prepare('SELECT * FROM `seo_redirects` WHERE LOWER(`source_path`) = ? LIMIT 1');
        $redStmt->execute([$cleanPath]);
        $redirect = $redStmt->fetch();

        if ($redirect) {
            $pdo->prepare('UPDATE `seo_redirects` SET `hits_count` = `hits_count` + 1, `last_accessed` = CURRENT_TIMESTAMP WHERE `id` = ?')
                ->execute([$redirect['id']]);
            $target = (string)$redirect['target_path'];
            // Collapse known redirect chains to a single 301 hop
            if (strtolower(rtrim($target, '/')) === '/work-with-us') {
                $target = '/work';
            }
            if (strtolower(rtrim($cleanPath, '/')) === '/contact-us' && strtolower(rtrim($target, '/')) === '/about') {
                $target = '/contact';
            }
            header('Location: ' . $target, true, (int)($redirect['redirect_code'] ?: 301));
            exit;
        }

        // Bare article slug redirect: /my-story-slug -> /article/my-story-slug
        $slugCand = trim($cleanPath, '/');
        $reserved = ['travel', 'lifestyle', 'health', 'work', 'about', 'contact', 'admin', 'api', 'uploads', 'sitemap.xml', 'robots.txt'];
        if ($slugCand !== '' && !in_array($slugCand, $reserved, true) && !str_starts_with($slugCand, 'article/')) {
            $artStmt = $pdo->prepare('SELECT `slug` FROM `articles` WHERE LOWER(`slug`) = ? AND `published` = 1 LIMIT 1');
            $artStmt->execute([$slugCand]);
            $foundArt = $artStmt->fetch();
            if ($foundArt) {
                header('Location: /article/' . $foundArt['slug'], true, 301);
                exit;
            }
        }
    } catch (Throwable $e) {}

    $isCrawlErrorPath = $path !== '/index.php' && (
        str_contains($path, '.php') ||
        str_starts_with($path, '/wp-') ||
        str_starts_with($path, '/feed') ||
        str_starts_with($path, '/tag/') ||
        str_starts_with($path, '/archives/') ||
        str_contains($path, '.asp')
    );

    if ($isCrawlErrorPath) {
        try {
            $pdo = Database::getConnection();
            $errId = 'err-' . (int)round(microtime(true) * 1000);
            $pdo->prepare('
                INSERT INTO `seo_crawl_errors` (`id`, `path`, `hits_count`, `referer`, `user_agent`, `ip`, `status`, `last_detected`)
                VALUES (?, ?, 1, ?, ?, ?, "active", CURRENT_TIMESTAMP)
                ON DUPLICATE KEY UPDATE `hits_count` = `hits_count` + 1, `last_detected` = CURRENT_TIMESTAMP
            ')->execute([
                $errId,
                $path,
                $_SERVER['HTTP_REFERER'] ?? 'Direct Navigation',
                $_SERVER['HTTP_USER_AGENT'] ?? 'Search Crawler',
                Request::ip(),
            ]);
        } catch (Throwable $e) {}

        http_response_code(404);
        echo '<!-- 404 Crawl Error Logged in SEO Command Center --> Not Found';
        exit;
    }
}

// 5. Resolve Route, Per-Page Server-Side SEO Meta, Real HTTP 404 & Serve SPA Shell
header('Cache-Control: no-store, no-cache, must-revalidate, proxy-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
header('Content-Type: text/html; charset=utf-8');

$canonicalBase = 'https://toufiqmotion.com';
$seoMap = [];
try {
    $canonicalBase = Database::canonicalDomain();
    $seoMap = HeadTagsService::getSettingsMap();
} catch (Throwable $e) {}

$defaultDesc = trim((string)($seoMap['meta_description'] ?? '')) ?: 'A visual storytelling journal documenting mindful travel, slow living, and conscious wellbeing around the globe.';
$defaultOgImg = trim((string)($seoMap['og_image'] ?? ''));
$siteName = trim((string)($seoMap['knowledge_name'] ?? '')) ?: 'Toufiq Motion';
$twitterCard = trim((string)($seoMap['twitter_card'] ?? '')) ?: 'summary_large_image';

$cleanRoute = strtolower(rtrim($path, '/'));
if ($cleanRoute === '') $cleanRoute = '/';

$coreRoutes = [
    '/' => [
        'title' => 'Toufiq Motion — Travel, Lifestyle & Wellbeing Editorial',
        'description' => $defaultDesc,
    ],
    '/travel' => [
        'title' => 'Travel Guides & Visual Stories — Toufiq Motion',
        'description' => 'Mindful travel guides, destination itineraries, hidden escapes, and cinematic photography from around the world.',
    ],
    '/lifestyle' => [
        'title' => 'Lifestyle & Slow Living — Toufiq Motion',
        'description' => 'Stories on coffee culture, mindful design, minimalist rituals, and intentional slow living.',
    ],
    '/health' => [
        'title' => 'Health & Wellbeing — Toufiq Motion',
        'description' => 'Practical habits, mental clarity, nutrition notes, and conscious wellbeing practices for everyday balance.',
    ],
    '/work' => [
        'title' => 'Work With Us & Partnerships — Toufiq Motion',
        'description' => 'Partner with Toufiq Motion for editorial campaigns, destination storytelling, photography, and brand collaborations.',
    ],
    '/about' => [
        'title' => 'About Toufiq Motion — Editorial Journal',
        'description' => 'Meet Toufiq Motion — photographer, filmmaker, and storyteller behind the travel, lifestyle, and wellbeing journal.',
    ],
    '/contact' => [
        'title' => 'Contact — Toufiq Motion',
        'description' => 'Get in touch with Toufiq Motion for editorial inquiries, collaborations, press, or reader questions.',
    ],
];

$httpStatus = 200;
$pageMeta = null;

if ($cleanRoute === '/admin' || str_starts_with($cleanRoute, '/admin/')) {
    $pageMeta = [
        'title' => 'Admin Studio — Toufiq Motion',
        'description' => 'Toufiq Motion Editorial CMS.',
        'robots' => 'noindex, nofollow',
        'siteName' => $siteName,
        'twitterCard' => $twitterCard,
    ];
} elseif (isset($coreRoutes[$cleanRoute])) {
    $canonicalUrl = $cleanRoute === '/' ? "{$canonicalBase}/" : "{$canonicalBase}{$cleanRoute}";
    $pageMeta = [
        'title' => $coreRoutes[$cleanRoute]['title'],
        'description' => $coreRoutes[$cleanRoute]['description'],
        'canonical' => $canonicalUrl,
        'robots' => 'index, follow',
        'ogType' => 'website',
        'ogImage' => $defaultOgImg,
        'siteName' => $siteName,
        'twitterCard' => $twitterCard,
    ];
} elseif (preg_match('#^/article/([^/]+)$#', $cleanRoute, $artMatch)) {
    $slugLookup = urldecode($artMatch[1]);
    $article = null;
    try {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT * FROM `articles` WHERE LOWER(`slug`) = ? AND `published` = 1 LIMIT 1');
        $stmt->execute([$slugLookup]);
        $article = $stmt->fetch();
    } catch (Throwable $e) {}

    if ($article) {
        $artSlug = (string)$article['slug'];
        $rawArtTitle = trim((string)($article['meta_title'] ?: $article['title']));
        $artTitle = stripos($rawArtTitle, 'toufiq motion') !== false ? $rawArtTitle : "{$rawArtTitle} — Toufiq Motion Editorial";
        $artDesc = trim((string)($article['meta_description'] ?: $article['excerpt'])) ?: $defaultDesc;
        $artCanon = trim((string)($article['canonical_url'] ?? ''));
        $isSameHostBareCanonical = $artCanon !== ''
            && preg_match('#^https?://(?:www\.)?toufiqmotion\.com/#i', $artCanon)
            && !preg_match('#^https?://(?:www\.)?toufiqmotion\.com/article/#i', $artCanon);
        if ($artCanon === '' || $isSameHostBareCanonical) {
            $artCanon = "{$canonicalBase}/article/{$artSlug}";
        }
        $artImg = trim((string)($article['og_image'] ?: ($article['image'] ?: $defaultOgImg)));
        if ($artImg !== '' && str_starts_with($artImg, '/')) {
            $artImg = $canonicalBase . $artImg;
        }
        $isNoIndex = !empty($article['no_index']);
        $pubDate = (string)($article['created_at'] ?: $article['date']);
        $modDate = (string)($article['updated_at'] ?: $pubDate);

        $jsonLd = [
            '@context' => 'https://schema.org',
            '@type' => 'BlogPosting',
            'headline' => (string)$article['title'],
            'description' => $artDesc,
            'image' => $artImg !== '' ? [$artImg] : [],
            'datePublished' => $pubDate,
            'dateModified' => $modDate,
            'author' => [
                [
                    '@type' => 'Person',
                    'name' => (string)($article['author_name'] ?: $siteName),
                    'jobTitle' => (string)($article['author_role'] ?: 'Editor'),
                ],
            ],
            'publisher' => [
                '@type' => 'Organization',
                'name' => $siteName,
                'logo' => [
                    '@type' => 'ImageObject',
                    'url' => "{$canonicalBase}/favicon.svg",
                ],
            ],
            'mainEntityOfPage' => [
                '@type' => 'WebPage',
                '@id' => $artCanon,
            ],
        ];

        $pageMeta = [
            'title' => $artTitle,
            'description' => $artDesc,
            'canonical' => $artCanon,
            'robots' => $isNoIndex ? 'noindex, nofollow' : 'index, follow, max-image-preview:large',
            'ogType' => 'article',
            'ogTitle' => trim((string)($article['meta_title'] ?: $article['title'])),
            'ogDescription' => $artDesc,
            'ogImage' => $artImg,
            'ogUrl' => $artCanon,
            'siteName' => $siteName,
            'twitterCard' => $twitterCard,
            'jsonLd' => $jsonLd,
        ];
    } else {
        $httpStatus = 404;
        $pageMeta = [
            'title' => 'Story Not Found — Toufiq Motion',
            'description' => 'The requested story could not be found.',
            'robots' => 'noindex, nofollow',
            'siteName' => $siteName,
            'twitterCard' => $twitterCard,
        ];
    }
} else {
    $pageSlug = trim($cleanRoute, '/');
    $customPage = null;
    if ($pageSlug !== '' && !str_contains($pageSlug, '/')) {
        try {
            $pdo = Database::getConnection();
            $stmt = $pdo->prepare("SELECT * FROM `pages` WHERE LOWER(`slug`) = ? AND `status` = 'published' LIMIT 1");
            $stmt->execute([urldecode($pageSlug)]);
            $customPage = $stmt->fetch();
        } catch (Throwable $e) {}
    }

    if ($customPage) {
        $cpSlug = trim((string)$customPage['slug'], '/');
        $rawCpTitle = trim((string)($customPage['meta_title'] ?: $customPage['title']));
        $cpTitle = stripos($rawCpTitle, 'toufiq motion') !== false ? $rawCpTitle : "{$rawCpTitle} • Toufiq Motion";
        $cpDesc = trim((string)($customPage['meta_description'] ?: $defaultDesc));
        $cpCanon = trim((string)($customPage['canonical_url'] ?? '')) ?: "{$canonicalBase}/{$cpSlug}";
        $isNoIndex = !empty($customPage['no_index']);

        $pageMeta = [
            'title' => $cpTitle,
            'description' => $cpDesc,
            'canonical' => $cpCanon,
            'robots' => $isNoIndex ? 'noindex, nofollow' : 'index, follow',
            'ogType' => 'website',
            'ogTitle' => trim((string)($customPage['meta_title'] ?: $customPage['title'])),
            'ogDescription' => $cpDesc,
            'ogImage' => $defaultOgImg,
            'ogUrl' => $cpCanon,
            'siteName' => $siteName,
            'twitterCard' => $twitterCard,
        ];
    } else {
        // Real HTTP 404 prevents Soft 404 issues in Google Search Console while still rendering the SPA UI
        $httpStatus = 404;
        $pageMeta = [
            'title' => 'Page Not Found — Toufiq Motion',
            'description' => 'The page you are looking for does not exist.',
            'robots' => 'noindex, nofollow',
            'siteName' => $siteName,
            'twitterCard' => $twitterCard,
        ];
    }
}

$shellFile = is_file(APP_SHELL_HTML)
    ? APP_SHELL_HTML
    : (is_file(__DIR__ . '/index.html') ? __DIR__ . '/index.html' : null);

if ($shellFile === null) {
    http_response_code(404);
    echo 'Frontend build not found (missing app-shell.html).';
    exit;
}

http_response_code($httpStatus);
$rawHtml   = (string)file_get_contents($shellFile);
$finalHtml = HeadTagsService::injectHeadTagsIntoHtml($rawHtml, $pageMeta);
echo $finalHtml;
