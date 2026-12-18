<?php
declare(strict_types=1);

class HeadTagsService
{
    private const DUMMY_GOOGLE_VERIFICATION = ['google-site-verification=toufiqmotion2026seo', 'toufiqmotion2026seo'];
    private const DUMMY_GA_IDS = ['G-TOUFIQ2026'];
    private const DUMMY_GTM_IDS = ['GTM-N9XYZ77'];

    public static function getSettingsMap(): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->query("SELECT `key`, `value` FROM `seo_settings`");
        $s = [];
        foreach ($stmt->fetchAll() as $row) {
            $s[(string)$row['key']] = (string)$row['value'];
        }
        return $s;
    }

    public static function normalizeGoogleVerification(string $raw): string
    {
        $gsc = trim($raw);
        if ($gsc === '' || in_array(strtolower($gsc), self::DUMMY_GOOGLE_VERIFICATION, true)) {
            return '';
        }
        if (str_starts_with($gsc, '<meta') || str_starts_with($gsc, '<')) {
            return $gsc;
        }
        if (stripos($gsc, 'google-site-verification=') === 0) {
            $gsc = trim(substr($gsc, strlen('google-site-verification=')));
        }
        if ($gsc === '' || in_array(strtolower($gsc), self::DUMMY_GOOGLE_VERIFICATION, true)) {
            return '';
        }
        return $gsc;
    }

    public static function isPlaceholderAnalyticsId(string $id, array $placeholders): bool
    {
        return $id === '' || in_array(strtoupper(trim($id)), $placeholders, true);
    }

    public static function buildHeadTagsHtml(): string
    {
        try {
            $s = self::getSettingsMap();
            $head = "\n    <!-- Injected SEO, Analytics & Custom Head Tags -->\n";

            // 1. Google Site Verification (skip dummy seed values & strip accidental prefix)
            $gsc = self::normalizeGoogleVerification($s['google_site_verification'] ?? '');
            if ($gsc !== '') {
                if (str_starts_with($gsc, '<meta') || str_starts_with($gsc, '<')) {
                    $head .= "    {$gsc}\n";
                } else {
                    $safe = htmlspecialchars($gsc, ENT_QUOTES, 'UTF-8');
                    $head .= "    <meta name=\"google-site-verification\" content=\"{$safe}\" />\n";
                }
            }

            // 2. Bing Webmaster Verification
            $bing = trim($s['bing_site_verification'] ?? '');
            if ($bing !== '' && strtolower($bing) !== 'bing-verification-toufiq2026') {
                if (str_starts_with($bing, '<meta') || str_starts_with($bing, '<')) {
                    $head .= "    {$bing}\n";
                } else {
                    $safe = htmlspecialchars($bing, ENT_QUOTES, 'UTF-8');
                    $head .= "    <meta name=\"msvalidate.01\" content=\"{$safe}\" />\n";
                }
            }

            // 3. Google Analytics 4 (GA4)
            $gaId = trim($s['google_analytics_id'] ?? '');
            if (!self::isPlaceholderAnalyticsId($gaId, self::DUMMY_GA_IDS)) {
                $safeGa = htmlspecialchars($gaId, ENT_QUOTES, 'UTF-8');
                $head .= "    <!-- Google Analytics (GA4) -->\n";
                $head .= "    <script async src=\"https://www.googletagmanager.com/gtag/js?id={$safeGa}\"></script>\n";
                $head .= "    <script>\n";
                $head .= "      window.dataLayer = window.dataLayer || [];\n";
                $head .= "      function gtag(){dataLayer.push(arguments);}\n";
                $head .= "      gtag('js', new Date());\n";
                $head .= "      gtag('config', '{$safeGa}');\n";
                $head .= "    </script>\n";
            }

            // 4. Google Tag Manager (GTM)
            $gtmId = trim($s['google_tag_manager_id'] ?? '');
            if (!self::isPlaceholderAnalyticsId($gtmId, self::DUMMY_GTM_IDS)) {
                $safeGtm = htmlspecialchars($gtmId, ENT_QUOTES, 'UTF-8');
                $head .= "    <!-- Google Tag Manager -->\n";
                $head .= "    <script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':\n";
                $head .= "    new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],\n";
                $head .= "    j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src=\n";
                $head .= "    'https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);\n";
                $head .= "    })(window,document,'script','dataLayer','{$safeGtm}');</script>\n";
            }

            // 5. Custom User Head Tags (pixels, fonts, verification tags, custom styles/scripts)
            $customHead = trim($s['custom_head_tags'] ?? '');
            if ($customHead !== '') {
                $head .= "    <!-- Custom User Head Code -->\n";
                $head .= "    {$customHead}\n";
            }

            $head .= "    <!-- End Injected SEO, Analytics & Custom Head Tags -->\n";
            return $head;
        } catch (Throwable $e) {
            return '';
        }
    }

    public static function injectHeadTagsIntoHtml(string $html, ?array $pageMeta = null): string
    {
        // 0. Remove any orphan svg text snippet if ever left behind in templates
        $html = str_replace(["<text y='.9em' font-size='90'>✨</text></svg>\" />", "✨\" />"], '', $html);
        $html = preg_replace('/<text\s+y=[^>]*>.*?<\/svg>["\']?\s*\/?>/is', '', $html);

        // 1. Apply per-page dynamic <title>, <meta name="description">, <link rel="canonical">, robots, OG/Twitter & JSON-LD
        if ($pageMeta !== null) {
            $title       = trim((string)($pageMeta['title'] ?? ''));
            $description = trim((string)($pageMeta['description'] ?? ''));
            $canonical   = trim((string)($pageMeta['canonical'] ?? ''));
            $robots      = trim((string)($pageMeta['robots'] ?? 'index, follow'));
            $ogTitle     = trim((string)($pageMeta['ogTitle'] ?? $title));
            $ogDesc      = trim((string)($pageMeta['ogDescription'] ?? $description));
            $ogImage     = trim((string)($pageMeta['ogImage'] ?? ''));
            $ogType      = trim((string)($pageMeta['ogType'] ?? 'website'));
            $ogUrl       = trim((string)($pageMeta['ogUrl'] ?? $canonical));
            $siteName    = trim((string)($pageMeta['siteName'] ?? 'Toufiq Motion'));
            $twitterCard = trim((string)($pageMeta['twitterCard'] ?? 'summary_large_image'));
            $jsonLd      = $pageMeta['jsonLd'] ?? null;

            if ($title !== '') {
                $safeTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
                $html = preg_replace_callback('/<title\b[^>]*>.*?<\/title>/is', static fn() => "<title>{$safeTitle}</title>", $html, 1) ?? $html;
            }

            if ($description !== '') {
                $safeDesc = htmlspecialchars($description, ENT_QUOTES, 'UTF-8');
                if (preg_match('/<meta\b[^>]*\bname=["\']description["\'][^>]*>/i', $html)) {
                    $html = preg_replace_callback('/<meta\b[^>]*\bname=["\']description["\'][^>]*>/i', static fn() => "<meta name=\"description\" content=\"{$safeDesc}\" />", $html, 1) ?? $html;
                } else {
                    $html = str_replace('</head>', "    <meta name=\"description\" content=\"{$safeDesc}\" />\n  </head>", $html);
                }
            }

            // Strip any pre-existing canonical/robots/OG/Twitter tags to prevent duplicates
            $html = preg_replace('/<link\b[^>]*\brel=["\']canonical["\'][^>]*>\s*/i', '', $html);
            $html = preg_replace('/<meta\b[^>]*\bname=["\']robots["\'][^>]*>\s*/i', '', $html);

            $seoBlock = "\n    <!-- Server-Rendered Per-Page SEO Meta -->\n";
            if ($robots !== '') {
                $seoBlock .= '    <meta name="robots" content="' . htmlspecialchars($robots, ENT_QUOTES, 'UTF-8') . "\" />\n";
            }
            if ($canonical !== '') {
                $seoBlock .= '    <link rel="canonical" href="' . htmlspecialchars($canonical, ENT_QUOTES, 'UTF-8') . "\" />\n";
            }
            $seoBlock .= '    <meta property="og:site_name" content="' . htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') . "\" />\n";
            $seoBlock .= '    <meta property="og:type" content="' . htmlspecialchars($ogType, ENT_QUOTES, 'UTF-8') . "\" />\n";
            if ($ogTitle !== '') {
                $seoBlock .= '    <meta property="og:title" content="' . htmlspecialchars($ogTitle, ENT_QUOTES, 'UTF-8') . "\" />\n";
            }
            if ($ogDesc !== '') {
                $seoBlock .= '    <meta property="og:description" content="' . htmlspecialchars($ogDesc, ENT_QUOTES, 'UTF-8') . "\" />\n";
            }
            if ($ogUrl !== '') {
                $seoBlock .= '    <meta property="og:url" content="' . htmlspecialchars($ogUrl, ENT_QUOTES, 'UTF-8') . "\" />\n";
            }
            if ($ogImage !== '') {
                $seoBlock .= '    <meta property="og:image" content="' . htmlspecialchars($ogImage, ENT_QUOTES, 'UTF-8') . "\" />\n";
            }
            $seoBlock .= '    <meta name="twitter:card" content="' . htmlspecialchars($twitterCard, ENT_QUOTES, 'UTF-8') . "\" />\n";
            if ($ogTitle !== '') {
                $seoBlock .= '    <meta name="twitter:title" content="' . htmlspecialchars($ogTitle, ENT_QUOTES, 'UTF-8') . "\" />\n";
            }
            if ($ogDesc !== '') {
                $seoBlock .= '    <meta name="twitter:description" content="' . htmlspecialchars($ogDesc, ENT_QUOTES, 'UTF-8') . "\" />\n";
            }
            if ($ogImage !== '') {
                $seoBlock .= '    <meta name="twitter:image" content="' . htmlspecialchars($ogImage, ENT_QUOTES, 'UTF-8') . "\" />\n";
            }
            if (is_array($jsonLd) && count($jsonLd) > 0) {
                $encoded = json_encode($jsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
                if ($encoded !== false) {
                    $seoBlock .= "    <script id=\"ssr-jsonld-schema\" type=\"application/ld+json\">{$encoded}</script>\n";
                }
            }
            $seoBlock .= "    <!-- End Server-Rendered Per-Page SEO Meta -->\n";

            if (str_contains($html, '</head>')) {
                $html = str_replace('</head>', $seoBlock . '  </head>', $html);
            }
        }

        try {
            $pdo = Database::getConnection();
            $favStmt = $pdo->query("SELECT `value` FROM `site_settings` WHERE `key` = 'favicon_url' LIMIT 1");
            $favRow = $favStmt ? $favStmt->fetch() : null;
            $faviconUrl = trim((string)($favRow['value'] ?? ''));
            if ($faviconUrl !== '') {
                $safeFav = htmlspecialchars($faviconUrl, ENT_QUOTES, 'UTF-8');
                $typeAttr = '';
                $lower = strtolower($faviconUrl);
                if (str_ends_with($lower, '.svg')) $typeAttr = ' type="image/svg+xml"';
                elseif (str_ends_with($lower, '.png')) $typeAttr = ' type="image/png"';
                elseif (str_ends_with($lower, '.ico')) $typeAttr = ' type="image/x-icon"';
                elseif (str_ends_with($lower, '.webp')) $typeAttr = ' type="image/webp"';

                $customFaviconTag = "<link rel=\"icon\"{$typeAttr} href=\"{$safeFav}\" />";
                // Match the full link tag safely including any legacy svg text suffix
                if (preg_match('/<link\b[^>]*\brel=["\'](?:shortcut\s+)?icon["\'][^>]*>(?:<text[^>]*>.*?<\/svg>["\']?\s*\/?>)?/is', $html)) {
                    $html = preg_replace('/<link\b[^>]*\brel=["\'](?:shortcut\s+)?icon["\'][^>]*>(?:<text[^>]*>.*?<\/svg>["\']?\s*\/?>)?/is', $customFaviconTag, $html, 1);
                } else {
                    $html = str_replace('</head>', "    {$customFaviconTag}\n  </head>", $html);
                }
            }
        } catch (Throwable $e) {}

        $headInjections = self::buildHeadTagsHtml();
        if (trim($headInjections) === '') {
            return $html;
        }
        if (str_contains($html, '</head>')) {
            return str_replace('</head>', $headInjections . '  </head>', $html);
        }
        return $html;
    }

    public static function verifyLiveHeadTags(): array
    {
        $s = self::getSettingsMap();

        $hasGoogle     = trim($s['google_site_verification'] ?? '') !== '';
        $hasBing       = trim($s['bing_site_verification'] ?? '') !== '';
        $hasGa         = trim($s['google_analytics_id'] ?? '') !== '';
        $hasGtm        = trim($s['google_tag_manager_id'] ?? '') !== '';
        $hasCustomHead = trim($s['custom_head_tags'] ?? '') !== '';

        $candidates = [
            APP_SHELL_HTML,
            ROOT_DIR . DIRECTORY_SEPARATOR . 'index.html',
        ];
        $targetHtmlPath = null;
        foreach ($candidates as $path) {
            if (is_file($path)) {
                $targetHtmlPath = $path;
                break;
            }
        }

        $injectedPreview = '';
        if ($targetHtmlPath !== null) {
            $rawHtml = file_get_contents($targetHtmlPath);
            if ($rawHtml !== false) {
                $finalHtml = self::injectHeadTagsIntoHtml($rawHtml);
                $headStart = strpos($finalHtml, '<head>');
                $headEnd   = strpos($finalHtml, '</head>');
                if ($headStart !== false && $headEnd !== false) {
                    $injectedPreview = substr($finalHtml, $headStart, ($headEnd + 7) - $headStart);
                }
            }
        }

        return [
            'success'   => true,
            'status'    => 'ready',
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'configured' => [
                'google_site_verification' => $hasGoogle,
                'bing_site_verification'   => $hasBing,
                'google_analytics_id'      => $hasGa,
                'google_tag_manager_id'    => $hasGtm,
                'custom_head_tags'         => $hasCustomHead,
            ],
            'values' => [
                'google_site_verification' => $s['google_site_verification'] ?? '',
                'bing_site_verification'   => $s['bing_site_verification'] ?? '',
                'google_analytics_id'      => $s['google_analytics_id'] ?? '',
                'google_tag_manager_id'    => $s['google_tag_manager_id'] ?? '',
                'custom_head_tags'         => $s['custom_head_tags'] ?? '',
            ],
            'injectedPreview' => $injectedPreview,
        ];
    }
}

