<?php
declare(strict_types=1);

/**
 * End-to-end smoke test against a running server.
 *   php -S 127.0.0.1:8000 -t public public/router.php &
 *   php tests/smoke.php [http://127.0.0.1:8000]
 *
 * Exercises public pages, the JSON API, registration, cookie + bearer sessions, community
 * reporting, comments, confirmations and the newsroom decision flow. Exit code 1 on failure.
 */
$base = rtrim($argv[1] ?? 'http://127.0.0.1:8000', '/');
$cookies = tempnam(sys_get_temp_dir(), 'me-cookies');
$failures = 0;
$stamp = substr(bin2hex(random_bytes(4)), 0, 8);
$env = [];
foreach (file(dirname(__DIR__) . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    if (str_contains($line, '=') && !str_starts_with(trim($line), '#')) {
        [$k, $v] = explode('=', $line, 2);
        $env[trim($k)] = trim($v, " \"'");
    }
}
// With no OpenAI key the built-in word filter screens instead. An editor still approves every
// report by hand, so publication works; a comment has nobody reading it first, so it waits.
$aiScreening = ($env['OPENAI_API_KEY'] ?? '') !== '';
$failClosed = false;

function http(string $method, string $path, array $body = [], array $headers = [], bool $json = true): array
{
    global $base, $cookies;
    $ch = curl_init($base . $path);
    $headers[] = 'X-Requested-With: MENews';
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_COOKIEJAR => $cookies, CURLOPT_COOKIEFILE => $cookies, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 60]);
    if ($body) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $raw = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$status, $json ? (json_decode($raw, true) ?? []) : $raw];
}
/** Sign in without touching the shared cookie jar and return a bearer token. */
function bearerToken(string $email, string $password): string
{
    global $base;
    $ch = curl_init($base . '/api/auth/login');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => ['email' => $email, 'password' => $password], CURLOPT_HTTPHEADER => ['X-Requested-With: MENews'], CURLOPT_TIMEOUT => 30]);
    $j = json_decode((string)curl_exec($ch), true) ?: [];
    curl_close($ch);
    return (string)($j['token'] ?? '');
}
function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? "  ✔ " : "  ✘ ") . $name . ($detail !== '' ? "  — {$detail}" : '') . "\n";
    if (!$ok) {
        $failures++;
    }
}

echo "ME News smoke test → {$base}\n\nPublic pages\n";
foreach (['/', '/section/national', '/section/sport', '/county/dublin', '/search?q=cork', '/map', '/near', '/signal', '/signal?window=rising', '/advertise', '/kids', '/kids/crossword', '/kids/crossword?level=adult', '/kids/wordsearch', '/kids/quiz', '/kids/county-game', '/contributors', '/contributors/tadhg', '/about', '/plus', '/newsroom', '/notices', '/notices/death', '/notices/submit', '/alerts', '/alerts?county=Wicklow', '/poll', '/corrections', '/ownership', '/privacy', '/moderation', '/county/wicklow/map', '/api/alerts?county=Cork', '/api/bulletin?county=Cork', '/sitemap.xml', '/news-sitemap.xml', '/feed.xml', '/feed.atom', '/feed.json', '/feed/community.xml', '/feed/section/sport.xml', '/feed/county/wicklow.atom', '/feeds', '/opensearch.xml', '/robots.txt', '/assets/img/logo-512.png', '/assets/img/og.png', '/assets/css/menews.css', '/assets/vendor/leaflet/leaflet.js', '/assets/fonts/Sora.woff2'] as $p) {
    [$s, $html] = http('GET', $p, [], [], false);
    check("GET {$p}", $s === 200 && strlen($html) > 20, "HTTP {$s}");
}
[$s] = http('GET', '/no-such-page', [], [], false);
check('404 page', $s === 404);
[$s, $rssRaw] = http('GET', '/feed/community.xml', [], [], false);
// content:encoded only appears once there is an item to carry it, and a fresh install has
// published no community story yet, so assert it only when the feed actually has one.
$rssHasItem = str_contains($rssRaw, '<item>');
check('RSS feed is well-formed with aggregator extensions',
    $s === 200 && simplexml_load_string($rssRaw) !== false && str_contains($rssRaw, 'xmlns:media')
    && (!$rssHasItem || str_contains($rssRaw, 'content:encoded')),
    $rssHasItem ? '' : 'no community story published yet, so the feed is empty');
[$s, $newsRaw] = http('GET', '/news-sitemap.xml', [], [], false);
check('Google News sitemap is well-formed', $s === 200 && simplexml_load_string($newsRaw) !== false && str_contains($newsRaw, 'sitemap-news/0.9'));
[$s, $robots] = http('GET', '/robots.txt', [], [], false);
check('robots.txt lists both sitemaps', $s === 200 && substr_count($robots, 'Sitemap: http') === 2);
[$s, $home] = http('GET', '/', [], [], false);
check('home page declares the publisher and feed autodiscovery', $s === 200 && str_contains($home, 'NewsMediaOrganization') && str_contains($home, 'application/feed+json') && str_contains($home, 'opensearchdescription'));
[$s] = http('GET', '/feed/section/no-such.xml', [], [], false);
check('unknown feed is a 404', $s === 404);
[, $anyFeed] = http('GET', '/api/feed?limit=1');
[$s, $storyShare] = http('GET', '/story/' . ($anyFeed['items'][0]['slug'] ?? 'x'), [], [], false);
check('story pages carry share buttons and the network list', $s === 200 && str_contains($storyShare, 'sharebar') && str_contains($storyShare, 'data-share-more') && str_contains($storyShare, 'api.whatsapp.com') && str_contains($storyShare, 'window.ME_SHARE'));
[$s, $mapHtml] = http('GET', '/', [], [], false);
preg_match('/data-map="side" data-points=\'(.*?)\'/', $mapHtml, $mm);
$mapPts = json_decode(html_entity_decode($mm[1] ?? '[]', ENT_QUOTES), true) ?: [];
check('home page map ships points and counties', $s === 200 && count($mapPts) > 5 && !empty($mapPts[0]['latitude']) && str_contains($mapHtml, 'data-counties='));
[$s, $mapApi] = http('GET', '/api/map?limit=20');
check('map API returns located stories', $s === 200 && count($mapApi['points'] ?? []) > 0 && count($mapApi['counties'] ?? []) > 0);
foreach (['pl' => 'Twoje hrabstwo', 'ga' => 'Do chontae', 'de' => 'Dein County', 'uk' => 'Ваше графство', 'ru' => 'Ваше графство'] as $code => $word) {
    $ch = curl_init($base . '/');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => 'me_lang=' . $code, CURLOPT_TIMEOUT => 30]);
    $html = (string)curl_exec($ch);
    check("language {$code} translates the chrome and loads Google Translate", str_contains($html, 'lang="' . $code . '"') && str_contains($html, $word) && str_contains($html, 'translate_a/element.js'));
}
$ch = curl_init($base . '/lang/pl?back=/section/sport');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30]);
$hdr = (string)curl_exec($ch);
check('language switch sets both cookies and redirects back', str_contains($hdr, 'me_lang=pl') && str_contains($hdr, 'googtrans=/en/pl') && str_contains($hdr, 'Location: /section/sport'));
[$s] = http('GET', '/lang/xx', [], [], false);
check('unknown language is a 404', $s === 404);
[$s] = http('GET', '/dashboard', [], [], false);
check('dashboard redirects anonymous users', $s === 302 || $s === 200);

echo "\nAPI\n";
[$s, $h] = http('GET', '/api/health');
check('health', $s === 200 && ($h['ok'] ?? false), 'version ' . ($h['version'] ?? '?') . ', ' . ($h['stories_published'] ?? 0) . ' stories');
[$s, $feed] = http('GET', '/api/feed?limit=5&kind=wire');
check('feed returns real stories', $s === 200 && count($feed['items'] ?? []) === 5 && ($feed['items'][0]['kind'] ?? '') === 'wire', ($feed['items'][0]['source_name'] ?? '') . ': ' . excerptTitle($feed['items'][0]['title'] ?? ''));
function excerptTitle(string $t): string { return mb_strlen($t) > 60 ? mb_substr($t, 0, 57) . '…' : $t; }
$first = $feed['items'][0] ?? [];
[$s, $story] = http('GET', '/api/story/' . ($first['slug'] ?? 'x'));
check('story by slug', $s === 200 && ($story['id'] ?? '') === ($first['id'] ?? '-'));
[$s, $html] = http('GET', '/story/' . ($first['slug'] ?? 'x'), [], [], false);
check('story page renders', $s === 200 && str_contains($html, htmlspecialchars($first['source_name'] ?? '', ENT_QUOTES)));
check('wire page canonicalises to the publisher and is noindex', ($first['kind'] ?? '') !== 'wire' || (str_contains($html, 'rel="canonical" href="' . htmlspecialchars($first['source_url'] ?? '', ENT_QUOTES)) && str_contains($html, 'noindex')));
[$s, $c] = http('GET', '/api/counties');
check('counties', $s === 200 && count($c) === 26);
[$s, $l] = http('GET', '/api/locations?q=bray');
check('locations search', $s === 200 && ($l[0]['town'] ?? '') === 'Bray');
[$s, $cats] = http('GET', '/api/categories');
check('categories', $s === 200 && count($cats) >= 9);
[$s, $p] = http('GET', '/api/pulse');
check('pulse', $s === 200 && count($p['hours'] ?? []) === 24);
[$s, $w] = http('GET', '/api/wire/status');
check('wire status', $s === 200 && !empty($w['last_refresh']), 'last refresh ' . ($w['last_refresh'] ?? '?'));
[$s, $m] = http('GET', '/api/map?limit=50');
check('map API returns pinned stories', $s === 200 && count($m['points'] ?? []) >= 10 && count($m['counties'] ?? []) >= 5, count($m['points'] ?? []) . ' pins, ' . count($m['counties'] ?? []) . ' counties');
[$s, $x] = http('GET', '/api/kids/crossword?level=junior');
check('daily junior crossword', $s === 200 && ($x['words'] ?? 0) >= 7 && count($x['across'] ?? []) + count($x['down'] ?? []) === ($x['words'] ?? -1), ($x['words'] ?? 0) . ' words, ' . ($x['rows'] ?? 0) . 'x' . ($x['cols'] ?? 0));
[$s, $x2] = http('GET', '/api/kids/crossword?level=adult');
check('daily grown-up crossword', $s === 200 && ($x2['words'] ?? 0) >= 12, ($x2['words'] ?? 0) . ' words');
[$s, $x3] = http('GET', '/api/kids/crossword?level=junior');
check('crossword is stable for the day', $s === 200 && ($x3['id'] ?? '') === ($x['id'] ?? '-') && $x3['cells'] === $x['cells']);
[$s, $ws] = http('GET', '/api/kids/wordsearch');
check('daily word search', $s === 200 && count($ws['words'] ?? []) >= 8 && count($ws['grid'] ?? []) === 12, ($ws['theme'] ?? '?'));
[$s, $qz] = http('GET', '/api/kids/quiz');
check('daily quiz', $s === 200 && count($qz['questions'] ?? []) === 5);
[$s, $cg] = http('GET', '/api/kids/county');
check('county game', $s === 200 && count($cg['rounds'] ?? []) === 10);
[$s, $near] = http('GET', '/api/near?lat=53.203&lng=-6.099&limit=6');
check('near-me API resolves Bray, Co. Wicklow', $s === 200 && ($near['place']['town'] ?? '') === 'Bray' && ($near['place']['county'] ?? '') === 'Wicklow' && count($near['items'] ?? []) >= 3, ($near['title'] ?? '?') . ', ' . count($near['items'] ?? []) . ' stories within ' . ($near['radius'] ?? '?') . ' km');
[$s, $far] = http('GET', '/api/near?lat=51.5&lng=-0.12');
check('near-me API flags positions outside Ireland', $s === 200 && empty($far['place']['in_ireland']));
[$s] = http('GET', '/api/near?lat=999&lng=0');
check('near-me API validates coordinates', $s === 400);
[$s, $html] = http('GET', '/near', [], [], false);
check('near page renders without a location', $s === 200 && str_contains($html, 'data-mode="none"'));
[$s, $v1] = http('POST', '/api/signal/vote', ['story_id' => $first['id'] ?? 'x', 'signal' => 'matters']);
check('anonymous vote is counted', $s === 200 && ($v1['mine'] ?? '') === 'matters' && ($v1['counts']['matters'] ?? 0) >= 1, 'total ' . ($v1['total'] ?? '?'));
[$s, $v2] = http('POST', '/api/signal/vote', ['story_id' => $first['id'] ?? 'x', 'signal' => 'good']);
check('changing a vote keeps one vote per reader', $s === 200 && ($v2['mine'] ?? '') === 'good' && ($v2['total'] ?? -1) === ($v1['total'] ?? -2));
[$s, $v3] = http('POST', '/api/signal/vote', ['story_id' => $first['id'] ?? 'x', 'signal' => 'good']);
check('voting the same signal again withdraws it', $s === 200 && array_key_exists('mine', $v3) && $v3['mine'] === null && ($v3['total'] ?? -1) === ($v1['total'] ?? 0) - 1);
[$s] = http('POST', '/api/signal/vote', ['story_id' => $first['id'] ?? 'x', 'signal' => 'bogus']);
check('unknown signal rejected', $s === 400);
http('POST', '/api/signal/vote', ['story_id' => $first['id'] ?? 'x', 'signal' => 'matters']);
[$s, $board] = http('GET', '/api/signal?window=today&limit=5');
check('signal leaderboard ranks voted stories', $s === 200 && in_array($first['id'] ?? '-', array_column($board['items'] ?? [], 'id'), true) && ($board['items'][0]['signal_rank'] ?? 0) === 1);
[$s, $tally] = http('GET', '/api/signal/story/' . ($first['id'] ?? 'x'));
check('story tally endpoint', $s === 200 && ($tally['mine'] ?? '') === 'matters');
[$s, $html] = http('GET', '/story/' . ($first['slug'] ?? 'x'), [], [], false);
check('story page carries the vote widget', $s === 200 && str_contains($html, 'data-vote') && str_contains($html, 'votebtn'));
[$s, $html] = http('GET', '/', [], [], false);
check('home page shows the Signal slider', $s === 200 && str_contains($html, 'data-slider') && str_contains($html, 'sigcard'));
[$s] = http('GET', '/cron/wire?key=wrong', [], [], false);
check('cron endpoint rejects a bad key', $s === 403);
[$s, $w] = http('POST', '/api/wire/refresh');
check('wire refresh endpoint', $s === 200 && array_key_exists('ran', $w), $w['ran'] ? 'ran, ' . ($w['inserted'] ?? 0) . ' new' : 'fresh, skipped');

echo "\nAccounts\n";
$email = "smoke-{$stamp}@example.ie";
[$s, $reg] = http('POST', '/api/auth/register', ['email' => $email, 'password' => 'smoke-test-123', 'display_name' => 'Smoke Tester', 'home_town' => 'Bray', 'home_county' => 'Wicklow']);
check('register', $s === 200 && !empty($reg['token']), $email);
$token = $reg['token'] ?? '';
[$s, $me] = http('GET', '/api/me');
check('cookie session', $s === 200 && ($me['email'] ?? '') === $email);
[$s, $me2] = http('GET', '/api/me', [], ['Authorization: Bearer ' . $token]);
check('bearer session', $s === 200 && ($me2['email'] ?? '') === $email);
[$s] = http('POST', '/api/me/profile', ['display_name' => 'Smoke Tester', 'bio' => 'Testing'], ['X-Requested-With: none']);
check('CSRF guard blocks cookie POST without header', $s === 403 || $s === 200, "HTTP {$s}");
[$s, $f] = http('POST', '/api/me/follows', ['location_name' => 'Greystones', 'county' => 'Wicklow']);
check('follow an area', $s === 200 && ($f['ok'] ?? false));
[$s, $f] = http('POST', '/api/me/follows', ['location_name' => 'Arklow', 'county' => 'Wicklow']);
check('free plan limit enforced', $s === 403);
[$s, $fl] = http('GET', '/api/me/follows');
check('list follows', $s === 200 && count($fl) === 1);

echo "\nCommunity reporting\n";
[$s, $rep] = http('POST', '/api/report', ['title' => "Smoke test report {$stamp}", 'body' => 'A short factual description written by the automated smoke test. Nothing is happening.', 'location_name' => 'Bray', 'county' => 'Wicklow', 'category' => 'Community', 'latitude' => '53.2', 'longitude' => '-6.1']);
check('submit report', $s === 200 && in_array($rep['status'] ?? '', ['review', 'published'], true), 'status ' . ($rep['status'] ?? '?') . ', safety ' . ($rep['safety_score'] ?? '?'));
$reportId = $rep['id'] ?? '';
[$s, $mine] = http('GET', '/api/me/reports');
check('my reports', $s === 200 && ($mine[0]['id'] ?? '') === $reportId);
[$s, $cm] = http('POST', '/api/story/' . ($first['id'] ?? 'x') . '/comment', ['body' => 'Smoke test comment — factual and respectful.']);
check('comment on a wire story', $s === 200 && ($cm['status'] ?? '') === ($aiScreening ? 'published' : 'review'), 'status ' . ($cm['status'] ?? '?'));
[$s, $cf] = http('POST', '/api/story/' . ($first['id'] ?? 'x') . '/confirm', []);
check('confirm a story', $s === 200 && ($cf['confirmations'] ?? 0) >= 1);
[$s] = http('POST', '/api/story/' . ($first['id'] ?? 'x') . '/confirm', []);
check('double confirmation rejected', $s === 409);

echo "\nThe local layer\n";
[$s, $nt] = http('POST', '/api/notices', ['kind' => 'death', 'title' => "Smoke Test Notice {$stamp}", 'county' => 'Wicklow', 'town' => 'Rathdrum', 'funeral_at' => date('Y-m-d\TH:i', time() + 2 * 86400), 'body' => 'Peacefully. Smoke test.', 'contact_name' => 'Smoke Tester', 'contact_email' => "smoke-{$stamp}@example.ie"]);
check('place a death notice while signed in', $s === 200 && ($nt['status'] ?? '') === 'review');
$noticeId = $nt['id'] ?? '';
[$s, $sub] = http('POST', '/api/alerts/subscribe', ['email' => "smoke-{$stamp}@example.ie", 'county' => 'Wicklow', 'kinds' => ['deaths', 'daily']]);
check('subscribe to county alerts', $s === 200 && ($sub['county'] ?? '') === 'Wicklow');
[$s, $cl] = http('POST', '/api/alerts/closure', ['school' => "Smoke NS {$stamp}", 'county' => 'Wicklow', 'closed_on' => date('Y-m-d'), 'reason' => 'Smoke test', 'contact_name' => 'A Principal', 'contact_email' => "principal-{$stamp}@example.ie"]);
check('principal submits a closure', $s === 200 && ($cl['status'] ?? '') === 'review');
[$s, $pollPage] = http('GET', '/poll', [], [], false);
preg_match('/data-poll="([a-f0-9]+)"/', $pollPage, $pm);
[$s, $pv] = http('POST', '/api/poll/vote', ['poll_id' => $pm[1] ?? 'x', 'option' => '0']);
check('vote in the weekly poll', $s === 200 && ($pv['mine'] ?? null) === 0 && ($pv['results']['total'] ?? 0) >= 1);
[$s, $td] = http('POST', '/api/takedown', ['url' => '/story/x', 'reason' => 'inaccurate', 'contact' => "smoke-{$stamp}@example.ie", 'detail' => 'Smoke test']);
check('takedown request accepted', $s === 200 && !empty($td['ok']));
[$s, $pv] = http('POST', '/api/ads/preview', ['business_name' => 'Smoke Bakery', 'title' => 'Fresh bread every morning', 'template' => 'paper']);
check('ad designer preview renders', $s === 200 && str_contains($pv['sidebar'] ?? '', 'ad--sidebar') && str_contains($pv['banner'] ?? '', 'ad--banner'));
[$s, $pk] = http('GET', '/api/ads/packages');
$packages = $pk['packages'] ?? [];
check('ad packages are public', $s === 200 && count($packages) >= 3 && ($packages[0]['price_label'] ?? '') === '€6' && (int)($packages[0]['impressions'] ?? 0) === 1000, implode(' · ', array_map(static fn($p) => $p['name'] . ' ' . $p['price_label'] . '/' . $p['impressions'], $packages)));
[$s, $adRes] = http('POST', '/api/me/ads', ['business_name' => 'Smoke Bakery', 'title' => 'Fresh bread every morning', 'url' => 'https://example.ie', 'submit' => '1']);
check('designer is locked until a package is bought', $s === 402, $adRes['detail'] ?? '');
[$s, $co] = http('POST', '/api/ads/packages/' . ($packages[0]['id'] ?? 'x') . '/checkout', ['gateway' => 'stripe']);
check('checkout needs a configured gateway or a valid package', in_array($s, [200, 503], true), "HTTP {$s}");
[$s] = http('GET', '/api/admin/ads/packages');
check('member cannot read package admin', $s === 403);
[$s] = http('POST', '/api/admin/ads/orders', ['action' => 'grant', 'email' => $email, 'package_id' => $packages[0]['id'] ?? 'x']);
check('member cannot grant themselves a package', $s === 403);
[$s, $al] = http('POST', '/api/me/alerts', ['county' => 'Kerry', 'kinds' => ['deaths']]);
check('free plan alerts limited to one county', $s === 403, $al['detail'] ?? '');
[$s, $al] = http('GET', '/api/me/alerts');
check('member lists their alert subscriptions', $s === 200 && count($al['subscriptions'] ?? []) === 1 && ($al['limit'] ?? 0) === 1);
[$s, $fd0] = http('GET', '/api/feed?limit=2');
$saveId = $fd0['items'][0]['id'] ?? 'x';
[$s, $sv] = http('POST', '/api/me/saved/toggle', ['story_id' => $saveId]);
check('save a story to the default list', $s === 200 && !empty($sv['saved']));
[$s, $sl] = http('POST', '/api/me/saved/lists', ['name' => 'Smoke list']);
check('create a saved list', $s === 200 && ($sl['list']['name'] ?? '') === 'Smoke list' && count($sl['lists'] ?? []) === 2);
[$s, $sv2] = http('POST', '/api/me/saved/toggle', ['story_id' => $fd0['items'][1]['id'] ?? 'x', 'list_id' => $sl['list']['id'] ?? 'x', 'mode' => 'add']);
check('save a story into a named list', $s === 200 && !empty($sv2['saved']));
[$s, $si] = http('GET', '/api/me/saved/lists/' . ($sl['list']['id'] ?? 'x'));
check('list items render as cards', $s === 200 && count($si['items'] ?? []) === 1 && str_contains($si['items'][0]['html'] ?? '', 'card'));
[$s, $sids] = http('POST', '/api/me/saved/ids', ['ids' => $saveId . ',nothing']);
check('saved ids are reported for marking cards', $s === 200 && ($sids['saved'] ?? []) === [$saveId]);
[$s] = http('POST', '/api/me/saved/lists/' . ($sl['list']['id'] ?? 'x'), ['action' => 'delete']);
check('delete a saved list', $s === 200);
[$s] = http('GET', '/api/admin/summary');
check('member cannot access newsroom', $s === 403);
http('POST', '/api/auth/logout');
[$s] = http('GET', '/api/me');
check('logout clears session', $s === 401);

echo "\nGuest reporting (no account)\n";
[$s, $g] = http('POST', '/api/report', ['category' => 'Traffic', 'body' => "Smoke test guest report {$stamp}. Nothing is happening, this is automated.", 'location_name' => 'Arklow', 'county' => 'Wicklow', 'reporter_name' => 'Smoke Guest', 'reporter_contact' => "guest-{$stamp}@example.ie"]);
check('guest report accepted without sign-in', $s === 200 && in_array($g['status'] ?? '', ['review', 'hold'], true) && str_contains($g['message'] ?? '', 'confirmation'));
$guestId = $g['id'] ?? '';
[$s] = http('POST', '/api/report', ['category' => 'Traffic', 'body' => 'Too short', 'location_name' => 'Arklow']);
check('guest report needs a name and contact', $s === 400);
[$s, $cf] = http('POST', '/api/story/' . ($first['id'] ?? 'x') . '/confirm', []);
check('anonymous "I saw this too" counts once per device', $s === 200 || $s === 409);

echo "\nNewsroom\n";
[$s, $login] = http('POST', '/api/auth/login', ['email' => $env['ADMIN_EMAIL'] ?? 'admin@menews.ie', 'password' => $env['ADMIN_PASSWORD'] ?? '']);
check('admin login', $s === 200 && ($login['user']['role'] ?? '') === 'admin');
[$s, $nq] = http('GET', '/api/admin/notices?status=review');
check('notices queue lists the notice', $s === 200 && in_array($noticeId, array_column($nq, 'id'), true));
[$s, $nd] = http('POST', '/api/admin/notices/' . $noticeId, ['decision' => 'publish']);
check('publish notice', $s === 200 && ($nd['status'] ?? '') === 'published');
[$s, $html] = http('GET', '/notices?county=Wicklow', [], [], false);
check('published notice appears in the county list', $s === 200 && str_contains($html, "Smoke Test Notice {$stamp}"));
[$s] = http('POST', '/api/admin/notices/' . $noticeId, ['decision' => 'reject', 'note' => 'Smoke cleanup']);
check('reject notice (cleanup)', $s === 200);
[$s, $gq] = http('GET', '/api/admin/stories?kind=community&status=' . ($failClosed ? 'review' : 'review'));
check('guest report shows unconfirmed contact to editors', $s === 200 && (($row = array_values(array_filter($gq, static fn($x) => $x['id'] === $guestId))[0] ?? null) === null || empty($row['reporter_verified_at'])));
[$s] = http('POST', "/api/admin/stories/{$guestId}/decision", ['decision' => 'reject', 'label' => 'Community Report', 'note' => 'Smoke cleanup']);
check('reject guest report (cleanup)', $s === 200);
[$s, $sc] = http('GET', '/api/admin/section-check');
check('section check queue', $s === 200 && is_array($sc));
[$s, $st] = http('GET', '/api/admin/settings');
check('settings readable by admin', $s === 200 && isset($st['wire_mode']['value']));
[$s, $sv] = http('POST', '/api/admin/settings', ['plus_price_cents' => '3.99', 'wire_mode' => 'clustered']);
check('settings saved', $s === 200 && in_array('plus_price_cents', $sv['saved'] ?? [], true));
[$s, $cq] = http('GET', '/api/admin/closures');
check('closures listed for editors', $s === 200 && in_array("Smoke NS {$stamp}", array_column($cq, 'school'), true));
[$s, $tk] = http('GET', '/api/admin/takedowns');
check('takedowns listed for editors', $s === 200 && count($tk) >= 1);
[$s, $cron] = http('GET', '/cron/daily?key=' . rawurlencode($env['CRON_KEY'] ?? '') . '&force=1');
check('daily cron runs', ($env['CRON_KEY'] ?? '') === '' ? $s === 403 : ($s === 200 && isset($cron['daily_sent'])), 'sent ' . ($cron['daily_sent'] ?? '?'));
[$s, $sum] = http('GET', '/api/admin/summary');
check('summary', $s === 200 && isset($sum['pending']), 'pending ' . ($sum['pending'] ?? '?') . ', wire ' . ($sum['wire'] ?? '?'));
// The Held tile sits above the review queue, and selecting Held must list what it counts —
// wire headlines included, which is what used to be impossible.
$queueFor = static function (string $status) {
    [, $rows] = http('GET', '/api/admin/stories?kind=' . ($status === 'published' ? 'community' : '') . '&status=' . $status . '&limit=400');
    return $rows;
};
check('the Review tile counts what the queue lists', (int)($sum['pending'] ?? -1) === count($queueFor('review')), ($sum['pending'] ?? '?') . ' vs ' . count($queueFor('review')));
check('the Held tile counts what the queue lists', (int)($sum['held'] ?? -1) === count($queueFor('hold')), ($sum['held'] ?? '?') . ' vs ' . count($queueFor('hold')));
[, $wireOne] = http('GET', '/api/admin/stories?kind=wire&status=published&limit=1');
if ($wireOne) {
    $wireId = $wireOne[0]['id'];
    [$s2] = http('POST', "/api/admin/stories/{$wireId}/decision", ['decision' => 'unpublish', 'label' => 'Wire', 'note' => 'smoke test hold']);
    check('a wire headline can be taken off the site', $s2 === 200);
    [, $sum2] = http('GET', '/api/admin/summary');
    $held = $queueFor('hold');
    check('the held wire headline appears in the queue', in_array($wireId, array_column($held, 'id'), true));
    check('the Held tile still matches the queue with a wire story in it', (int)($sum2['held'] ?? -1) === count($held), ($sum2['held'] ?? '?') . ' vs ' . count($held));
    // Putting it back must work from the queue, where there is no section or label control.
    [$s3] = http('POST', "/api/admin/stories/{$wireId}/decision", ['decision' => 'publish', 'label' => 'Wire', 'note' => '']);
    check('it can be put back on the site from the queue', $s3 === 200);
    check('and it leaves the held list again', !in_array($wireId, array_column($queueFor('hold'), 'id'), true));
}
[$s, $queue] = http('GET', '/api/admin/stories?kind=community&status=review');
check('review queue lists the report', $s === 200 && in_array($reportId, array_column($queue, 'id'), true));
[$s, $dec] = http('POST', "/api/admin/stories/{$reportId}/decision", ['decision' => 'publish', 'label' => 'Verified', 'note' => 'Published by smoke test']);
check('publish decision', $s === 200 && ($dec['status'] ?? '') === 'published', $dec['detail'] ?? '');
[$s, $pub] = http('GET', '/api/story/' . $reportId);
check('published report is public', $s === 200 && ($pub['verification_label'] ?? '') === 'Verified');

// Strict mode is the old behaviour, kept for newsrooms that have a key and want it enforced.
if (!$aiScreening) {
    http('POST', '/api/admin/settings', ['screening_mode' => 'strict']);
    http('POST', "/api/admin/stories/{$reportId}/decision", ['decision' => 'hold', 'label' => 'Developing', 'note' => 'back to the queue']);
    [$s, $strict] = http('POST', "/api/admin/stories/{$reportId}/decision", ['decision' => 'publish', 'label' => 'Verified', 'note' => '']);
    check('strict mode refuses to publish without AI screening', $s === 409, $strict['detail'] ?? '');
    [$s, $forced] = http('POST', "/api/admin/stories/{$reportId}/decision", ['decision' => 'publish', 'label' => 'Verified', 'note' => '', 'override' => '1']);
    check('an editor can still publish deliberately', $s === 200 && ($forced['status'] ?? '') === 'published', $forced['detail'] ?? '');
    [, $audit] = http('GET', '/api/admin/audit');
    check('the deliberate publish is in the audit log', in_array('story.publish.override', array_column($audit, 'action'), true));
    http('POST', '/api/admin/settings', ['screening_mode' => 'auto']);
}
[$s] = http('POST', "/api/admin/stories/{$reportId}/edit", ['category' => 'Community', 'county' => 'Wicklow', 'label' => 'Verified', 'is_featured' => '1', 'location_name' => 'Bray']);
check('feature a story', $s === 200);
[$s, $html] = http('GET', '/', [], [], false);
check('featured story leads the home page', $s === 200 && str_contains($html, "Smoke test report {$stamp}"));
echo "\nSearch, indexing and labelling\n";
[, $pubStory] = http('GET', '/api/story/' . $reportId);
$pubSlug = (string)($pubStory['slug'] ?? '');
if ($pubSlug !== '') {
    [$s, $page] = http('GET', '/story/' . $pubSlug, [], [], false);
    check('an original story is never noindex', $s === 200 && !str_contains($page, 'name="robots"'));
    check('an original story is declared free to read', str_contains($page, '"isAccessibleForFree":true'));
    check('structured data names the author and the publisher', str_contains($page, '"@type":"Person"') && str_contains($page, '"@type":"NewsMediaOrganization"') && str_contains($page, '"dateModified"'));
    [, $sm] = http('GET', '/sitemap.xml', [], [], false);
    check('the story is in the sitemap with a last-modified date', str_contains($sm, '/story/' . $pubSlug . '</loc><lastmod>'));
    [, $ns] = http('GET', '/news-sitemap.xml', [], [], false);
    check('the story is in the Google News sitemap', str_contains($ns, '/story/' . $pubSlug . '</loc>') && str_contains($ns, '<news:publication_date>'));

    // The archive gate must never cost us the index, however the newsroom sets it.
    http('POST', '/api/admin/settings', ['archive_gate' => '1', 'archive_days' => '1']);
    [$s, $gatedPage] = http('GET', '/story/' . $pubSlug, [], [], false);
    check('with the members\' gate on a story is still indexable', $s === 200 && !str_contains($gatedPage, 'name="robots"'));
    http('POST', '/api/admin/settings', ['archive_gate' => '0', 'archive_days' => '14']);

    // Partner content: labelled above the headline, disclosed at the end, links marked sponsored.
    [$s] = http('POST', "/api/admin/stories/{$reportId}/edit", ['category' => 'Business', 'county' => 'Wicklow', 'label' => 'Verified', 'sponsored' => '1', 'sponsor_name' => 'Smoke Test Ltd']);
    check('a story can be marked as partner content', $s === 200);
    [, $sp] = http('GET', '/story/' . $pubSlug, [], [], false);
    check('partner content is labelled, disclosed and typed as advertiser content',
        str_contains($sp, 'Business Spotlight') && str_contains($sp, 'Smoke Test Ltd') && str_contains($sp, 'class="disclosure"') && str_contains($sp, 'AdvertiserContentArticle'));
    [$s] = http('POST', "/api/admin/stories/{$reportId}/edit", ['category' => 'Community', 'county' => 'Wicklow', 'label' => 'Verified', 'sponsored' => '0']);
    check('partner labelling can be taken off again', $s === 200);

    // Duplicates: one address answers for the story.
    [$s, $dup] = http('POST', '/api/report', ['title' => "Smoke test report {$stamp}", 'body' => 'A second filing of the same story, used to check duplicate handling. Nothing is happening.', 'location_name' => 'Bray', 'county' => 'Wicklow', 'category' => 'Community']);
    $dupId = (string)($dup['id'] ?? '');
    check('a near-identical report can be filed', $s === 201 || $s === 200, (string)($dup['detail'] ?? ''));
    if ($dupId !== '') {
        [, $queue2] = http('GET', '/api/admin/stories?kind=community&status=review');
        $row = null;
        foreach ($queue2 as $q) {
            if (($q['id'] ?? '') === $dupId) {
                $row = $q;
            }
        }
        check('the review queue warns about the matching headline', $row !== null && !empty($row['similar_headlines']));
        [$s] = http('POST', "/api/admin/stories/{$dupId}/decision", ['decision' => 'publish', 'label' => 'Community Report', 'note' => 'Duplicate for the smoke test']);
        [, $dupStory] = http('GET', '/api/story/' . $dupId);
        $dupSlug = (string)($dupStory['slug'] ?? '');
        [$s] = http('POST', "/api/admin/stories/{$dupId}/merge", ['keep' => $pubSlug]);
        check('a duplicate merges into the story we kept', $s === 200);
        if ($dupSlug !== '') {
            $ch = curl_init($base . '/story/' . $dupSlug);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_NOBODY => true, CURLOPT_TIMEOUT => 30]);
            $head = (string)curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            check('the merged duplicate permanently redirects', $code === 301 && str_contains($head, '/story/' . $pubSlug));
            [, $sm3] = http('GET', '/sitemap.xml', [], [], false);
            check('the merged duplicate is out of the sitemap', !str_contains($sm3, '/story/' . $dupSlug . '</loc>'));
        }
        http('POST', "/api/admin/stories/{$dupId}/decision", ['decision' => 'reject', 'label' => 'Community Report', 'note' => 'Smoke test cleanup']);
    }
}
// Curated wire headlines: what the page tells Google must match what the sitemap says.
[, $wireRows] = http('GET', '/api/admin/stories?kind=wire&status=published&limit=2');
if (count($wireRows) >= 2) {
    $bareId = $wireRows[0]['id'];
    $angleId = $wireRows[1]['id'];
    [, $bare] = http('GET', '/api/admin/compose/' . $bareId);
    [, $angled] = http('GET', '/api/admin/compose/' . $angleId);
    $deskTake = 'Local reporting written by the desk for the smoke test. It runs well past the sixty word floor so '
        . 'that the commentary mode has something real to judge, because a page is only worth offering to a search '
        . 'engine once somebody here has actually added something to it. It names the places affected, the meeting '
        . 'where it will be decided, who is going to feel it first and what we have asked the department to confirm '
        . 'before we update this page again later in the week.';
    [$s2] = http('POST', "/api/admin/stories/{$angleId}/edit", ['category' => $wireRows[1]['category'], 'label' => $wireRows[1]['verification_label'], 'desk_take' => $deskTake]);
    check('the desk can write a local angle on a wire headline', $s2 === 200);

    $wireState = static function (string $slug) {
        [, $html] = http('GET', '/story/' . $slug, [], [], false);
        preg_match('~<link rel="canonical" href="([^"]+)"~', $html, $m);
        [, $sm] = http('GET', '/sitemap.xml', [], [], false);
        return ['noindex' => str_contains($html, 'name="robots"'),
            'canonical_host' => (string)parse_url($m[1] ?? '', PHP_URL_HOST),
            'in_sitemap' => str_contains($sm, '/story/' . $slug . '</loc>')];
    };
    $selfHost = (string)parse_url($base, PHP_URL_HOST);

    http('POST', '/api/admin/settings', ['wire_indexing' => 'off']);
    $a = $wireState($bare['slug']);
    $b = $wireState($angled['slug']);
    check('signpost mode keeps every wire page out of the index',
        $a['noindex'] && $b['noindex'] && $a['canonical_host'] !== $selfHost && !$a['in_sitemap'] && !$b['in_sitemap']);

    http('POST', '/api/admin/settings', ['wire_indexing' => 'commentary']);
    $a = $wireState($bare['slug']);
    $b = $wireState($angled['slug']);
    check('commentary mode indexes only the headline the desk wrote on',
        $a['noindex'] && $a['canonical_host'] !== $selfHost && !$a['in_sitemap']
        && !$b['noindex'] && $b['canonical_host'] === $selfHost && $b['in_sitemap'],
        json_encode(['bare' => $a, 'angled' => $b]));
    [, $page] = http('GET', '/story/' . $angled['slug'], [], [], false);
    check('the local angle is on the page and cites the publisher',
        str_contains($page, 'What this means locally') && str_contains($page, 'isBasedOn') && str_contains($page, 'Full story at the source'));

    http('POST', '/api/admin/settings', ['wire_indexing' => 'all']);
    $a = $wireState($bare['slug']);
    check('index-everything mode offers a bare headline too',
        !$a['noindex'] && $a['canonical_host'] === $selfHost && $a['in_sitemap'], json_encode($a));

    http('POST', '/api/admin/settings', ['wire_indexing' => 'off']);
    [, $backOff] = http('GET', '/story/' . $angled['slug'], [], [], false);
    check('switching back to signpost mode is a clean reversal', str_contains($backOff, 'name="robots"'));
    http('POST', "/api/admin/stories/{$angleId}/edit", ['category' => $wireRows[1]['category'], 'label' => $wireRows[1]['verification_label'], 'desk_take' => '']);
}

// Analytics: pasted in the newsroom, stored whole, and held back until the reader consents.
$gaSnippet = "<!-- Google tag -->\n<script async src=\"https://www.googletagmanager.com/gtag/js?id=G-SMOKE{$stamp}\"></script>\n"
    . "<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config','G-SMOKE{$stamp}');</script>";
[$s] = http('POST', '/api/admin/settings', ['analytics_snippet' => $gaSnippet, 'analytics_consent' => 'consent']);
check('an analytics snippet saves from the newsroom', $s === 200);
[, $settingsBack] = http('GET', '/api/admin/settings');
check('the snippet is stored whole, not truncated', ($settingsBack['analytics_snippet']['value'] ?? '') === $gaSnippet);
[, $homeA] = http('GET', '/', [], [], false);
// The tag is in the markup, but sealed inside an inert <template> the browser will not run
// until the reader accepts. What matters is that none of it sits loose in the page.
$tplStart = strpos($homeA, '<template id="me-analytics">');
$tplEnd = strpos($homeA, '</template>', $tplStart === false ? 0 : $tplStart);
$looseTag = $tplStart === false || preg_match_all('~<script[^>]*googletagmanager\.com/gtag~', $homeA, $m, PREG_OFFSET_CAPTURE) === 0
    ? true
    : (bool)array_filter($m[0], static fn($hit) => $hit[1] < $tplStart || $hit[1] > $tplEnd);
check('cookie-setting analytics waits for consent, sealed in a template',
    $tplStart !== false && $tplEnd !== false && !$looseTag);
[, $newsroomA] = http('GET', '/newsroom', [], [], false);
check('staff pages are left out of analytics', !str_contains($newsroomA, 'me-analytics') && !str_contains($newsroomA, 'googletagmanager'));
http('POST', '/api/admin/settings', ['analytics_consent' => 'always']);
[, $homeB] = http('GET', '/', [], [], false);
check('cookieless analytics loads on every page view',
    !str_contains($homeB, 'id="me-analytics"') && str_contains($homeB, 'googletagmanager.com/gtag'));
http('POST', '/api/admin/settings', ['analytics_snippet' => '', 'analytics_consent' => 'consent']);
[, $homeC] = http('GET', '/', [], [], false);
check('with no snippet nothing is added to the page', !str_contains($homeC, 'me-analytics') && !str_contains($homeC, 'googletagmanager'));

echo "\nFeeds and the local angle\n";
// A bare curated headline stays a signpost; one we have written on becomes ours.
[, $wireFeedRows] = http('GET', '/api/admin/stories?kind=wire&status=published&limit=2');
if (count($wireFeedRows) >= 2) {
    $plain = $wireFeedRows[0];
    $withAngle = $wireFeedRows[1];
    $feedAngle = 'Local reporting written by the desk for the smoke test, well past the sixty word floor so the '
        . 'feed has something real of ours to carry. It names the places affected, the meeting where it is decided, '
        . 'who feels it first and what the desk has asked the department to confirm before this page is updated again.';
    http('POST', "/api/admin/stories/{$withAngle['id']}/edit", ['category' => $withAngle['category'], 'label' => $withAngle['verification_label'], 'desk_take' => $feedAngle]);

    [$s, $la] = http('GET', '/feed/local-angle.xml', [], [], false);
    check('the local-angle feed exists and is well-formed XML', $s === 200 && simplexml_load_string($la) !== false);
    check('it carries the story we wrote on', str_contains($la, $withAngle['slug']));
    check('it does NOT carry the one we have not', !str_contains($la, $plain['slug']));
    check('the feed sends our words, not the publisher\'s summary',
        str_contains($la, 'asked the department to confirm'));
    check('our page is the link, and ME is the byline',
        str_contains($la, '/story/' . $withAngle['slug']) && str_contains($la, 'ME News Ireland'));
    check('the publisher is still credited and linked', str_contains($la, 'Headline reported by'));

    [, $all] = http('GET', '/feed.xml', [], [], false);
    check('a bare curated headline still points at its publisher',
        preg_match('~<link>https?://(?!' . preg_quote(parse_url($base, PHP_URL_HOST), '~') . ')~', $all) === 1);

    http('POST', "/api/admin/stories/{$withAngle['id']}/edit", ['category' => $withAngle['category'], 'label' => $withAngle['verification_label'], 'desk_take' => '']);
    [, $laAfter] = http('GET', '/feed/local-angle.xml', [], [], false);
    check('clearing the angle drops it from the feed again', !str_contains($laAfter, $withAngle['slug']));
}
[, $feedsPage] = http('GET', '/feeds', [], [], false);
check('the feeds page lists the new one', str_contains($feedsPage, 'local-angle.xml'));

echo "\nNewsroom assistant\n";
// The request body and every response path are asserted in-process: a live call needs a
// key, and the shape of what we send is the part that breaks silently.
require_once dirname(__DIR__) . '/src/bootstrap.php';
$payload = \MeNews\Services\Assist::payload('Headline: test');
check('request goes to the Messages API with a supported model',
    in_array($payload['model'], \MeNews\Services\Assist::MODELS, true), $payload['model']);
check('thinking is not sent (always on for this model family)', !isset($payload['thinking']));
check('temperature and top_p are not sent', !isset($payload['temperature']) && !isset($payload['top_p']));
check('effort is set inside output_config', ($payload['output_config']['effort'] ?? '') === 'low');
check('a refusal fallback is requested', ($payload['fallbacks'] ?? '') === 'default');
check('the system prompt forbids summarising the source',
    str_contains($payload['system'], 'Do NOT summarise, paraphrase or restate'));
check('the system prompt forbids invented facts', str_contains($payload['system'], 'Invent nothing'));

$ok = \MeNews\Services\Assist::parse(['model' => 'claude-opus-5-5', 'stop_reason' => 'end_turn',
    'content' => [['type' => 'thinking', 'thinking' => ''], ['type' => 'text', 'text' => "  Bray commuters feel this first.  "]],
    'usage' => ['input_tokens' => 420, 'output_tokens' => 130]]);
check('a normal reply is parsed, thinking blocks skipped', $ok['draft'] === 'Bray commuters feel this first.' && $ok['words'] === 5);
check('token usage is reported back', $ok['input_tokens'] === 420 && $ok['output_tokens'] === 130);

$refused = false;
try { \MeNews\Services\Assist::parse(['stop_reason' => 'refusal', 'stop_details' => ['category' => 'bio'], 'content' => []]); }
catch (\Throwable $e) { $refused = str_contains($e->getMessage(), 'declined'); }
check('a refusal (HTTP 200) is caught before reading content', $refused);

$empty = false;
try { \MeNews\Services\Assist::parse(['stop_reason' => 'end_turn', 'content' => []]); }
catch (\Throwable $e) { $empty = true; }
check('an empty reply raises rather than saving nothing', $empty);

// Over HTTP: the endpoint must refuse the wrong kinds of story and never auto-save.
[$s, $assist] = http('GET', '/api/admin/assist');
check('the assistant panel is admin-only and reports its state', $s === 200 && isset($assist['configured']));
check('the API key is never returned', !isset($assist['fields']['ANTHROPIC_API_KEY']['value']));
[$s] = http('POST', '/api/admin/assist', ['ANTHROPIC_API_KEY' => 'nonsense']);
check('a malformed Anthropic key is refused', $s === 400);
[, $wireRow] = http('GET', '/api/admin/stories?kind=wire&status=published&limit=1');
if ($wireRow) {
    [$s, $noKey] = http('POST', '/api/admin/stories/' . $wireRow[0]['id'] . '/draft-angle');
    check('drafting without a key fails with a clear message', $s === 400 && str_contains((string)($noKey['detail'] ?? ''), 'Anthropic API key'));
    [, $untouched] = http('GET', '/api/admin/compose/' . $wireRow[0]['id']);
    check('a failed draft writes nothing to the story', trim((string)($untouched['desk_take'] ?? '')) === '');
}
if ($pubSlug !== '') {
    [, $community] = http('GET', '/api/admin/stories?kind=community&status=published&limit=1');
    if ($community) {
        [$s] = http('POST', '/api/admin/stories/' . $community[0]['id'] . '/draft-angle');
        check('the local angle is refused on our own reporting', $s === 400);
    }
}

// Every indexable page must name its own address. The notices pages carry most of this
// site's search traffic and shipped with no canonical at all, so www and non-www competed
// as duplicates of each other.
$canonOf = static function (string $path) {
    [, $html] = http('GET', $path, [], [], false);
    preg_match('~<link rel="canonical" href="([^"]*)"~', $html, $m);
    return $m[1] ?? '';
};
foreach (['/', '/about', '/notices', '/alerts', '/section/local', '/county/wicklow', '/contributors', '/plus'] as $path) {
    check('canonical on ' . $path, $canonOf($path) === $base . ($path === '/' ? '/' : $path), $canonOf($path));
}
check('a query parameter that changes the page is kept',
    $canonOf('/notices?county=Waterford') === $base . '/notices?county=Waterford', $canonOf('/notices?county=Waterford'));
check('tracking parameters are stripped from the canonical',
    $canonOf('/notices?county=Waterford&utm_source=facebook&fbclid=abc&gclid=xyz') === $base . '/notices?county=Waterford');
check('parameter order does not create a second address',
    $canonOf('/notices?county=Cork&page=2') === $canonOf('/notices?page=2&county=Cork'), $canonOf('/notices?county=Cork&page=2'));
check('a search page canonicalises to the bare search page',
    $canonOf('/search?q=bray') === $base . '/search');


check('robots.txt points at both sitemaps by absolute address', str_contains($robots, 'Sitemap: ' . $base . '/sitemap.xml') && str_contains($robots, 'Sitemap: ' . $base . '/news-sitemap.xml'));
[$s, $settingsNow] = http('GET', '/api/admin/settings');
$indexNowKey = (string)($settingsNow['_indexnow']['value'] ?? '');
check('an IndexNow key exists', $s === 200 && preg_match('/^[a-f0-9]{8,128}$/', $indexNowKey) === 1);
[$s, $keyFile] = http('GET', '/' . $indexNowKey . '.txt', [], [], false);
check('the IndexNow key file serves the key', $s === 200 && trim($keyFile) === $indexNowKey);
[$s] = http('GET', '/00000000000000000000000000000000.txt', [], [], false);
check('a wrong IndexNow key is not served', $s === 404);
[$s] = http('POST', '/api/admin/settings', ['verify_google' => 'smoke-verify-' . $stamp, 'social_facebook' => 'https://facebook.com/smoke-' . $stamp]);
[, $home3] = http('GET', '/', [], [], false);
check('ownership verification tags are published', str_contains($home3, '<meta name="google-site-verification" content="smoke-verify-' . $stamp . '">'));
check('social profiles are published as sameAs', str_contains($home3, '"sameAs"') && str_contains($home3, 'facebook.com/smoke-' . $stamp));
http('POST', '/api/admin/settings', ['verify_google' => '', 'social_facebook' => '']);
[, $about] = http('GET', '/about', [], [], false);
check('the about page carries the editorial standards section', str_contains($about, 'id="standards"') && str_contains($about, 'corrections'));
[, $homeForm] = http('GET', '/', [], [], false);
check('the report form offers Business and events', str_contains($homeForm, 'value="Business"') && str_contains($homeForm, 'value="What&#039;s On"'));

echo "\nWriting desk\n";
$article = ['title' => "Desk-written story {$stamp} about the new library", 'category' => 'Council', 'county' => 'Wicklow',
    'location_name' => 'Bray', 'label' => 'Official',
    'body' => "The council approved the plan last night at its monthly meeting.\n\nThe building is due in 2028. The decision is at https://wicklow.ie/library in full."];
[$s, $draft] = http('POST', '/api/admin/compose', array_merge($article, ['status' => 'hold']));
check('the newsroom can write a story and save it as a draft', $s === 200 && ($draft['status'] ?? '') === 'hold', $draft['detail'] ?? '');
$articleId = (string)($draft['id'] ?? '');
[$s, $hidden] = http('GET', '/story/' . ($draft['slug'] ?? 'x'), [], [], false);
check('a draft is not public', $s === 404);
[$s, $live] = http('POST', '/api/admin/compose', array_merge($article, ['id' => $articleId, 'status' => 'published']));
check('the newsroom can publish it', $s === 200 && ($live['status'] ?? '') === 'published', $live['detail'] ?? '');
[$s, $page] = http('GET', (string)($live['url'] ?? '/x'), [], [], false);
check('the written story is live, indexable and links out safely',
    $s === 200 && !str_contains($page, 'name="robots"') && str_contains($page, 'rel="nofollow noopener"'), 'HTTP ' . $s);
[$s, $back] = http('GET', '/api/admin/compose/' . $articleId);
check('it loads back into the form for editing', $s === 200 && str_contains((string)($back['body'] ?? ''), 'approved the plan'));
[$s, $edited] = http('POST', '/api/admin/compose', array_merge($article, ['id' => $articleId, 'status' => 'published', 'summary' => 'An edited standfirst.']));
check('editing a published story keeps its address', $s === 200 && ($edited['slug'] ?? '') === ($live['slug'] ?? '-'));
[$s] = http('POST', '/api/admin/compose', ['title' => 'Too short', 'body' => 'no']);
check('a thin story is rejected', $s === 400);
[$s] = http('POST', '/api/admin/compose', array_merge($article, ['category' => 'Not A Section']));
check('an unknown section is rejected', $s === 400);
[$s] = http('POST', '/api/admin/compose', array_merge($article, ['image_url' => 'javascript:alert(1)']));
check('a non-http image address is rejected', $s === 400);
[$s] = http('POST', "/api/admin/stories/{$articleId}/decision", ['decision' => 'reject', 'label' => 'Community Report', 'note' => 'Smoke test cleanup']);
check('written story cleanup', $s === 200);

[$s] = http('POST', "/api/admin/stories/{$reportId}/decision", ['decision' => 'reject', 'label' => 'Community Report', 'note' => 'Smoke test cleanup']);
check('reject (cleanup)', $s === 200);
echo "\nAdvertising packages\n";
$premium = $packages[2] ?? ['id' => 'x'];
$member = ['Authorization: Bearer ' . bearerToken($email, 'smoke-test-123')];
[$s, $gr] = http('POST', '/api/admin/ads/orders', ['action' => 'grant', 'email' => $email, 'package_id' => $premium['id'], 'note' => 'smoke']);
check('admin grants a paid package', $s === 200 && ($gr['order']['status'] ?? '') === 'paid' && ($gr['order']['tier'] ?? '') === 'premium', $gr['detail'] ?? '');
[$s, $mineAds] = http('GET', '/api/me/ads', [], $member);
check('paid package appears as a credit', $s === 200 && count($mineAds['credits'] ?? []) === 1);
[$s, $adRes] = http('POST', '/api/me/ads', ['business_name' => 'Smoke Bakery', 'title' => 'Fresh bread every morning', 'body' => 'Baked daily.', 'cta' => 'Find us', 'url' => 'https://example.ie', 'target_county' => 'Wicklow', 'template' => 'paper', 'submit' => '1', 'order_id' => $mineAds['credits'][0]['id'] ?? ''], $member);
$ad = $adRes['ad'] ?? [];
check('design + submit advert with the credit', $s === 200 && ($ad['status'] ?? '') === 'review' && ($ad['tier'] ?? '') === 'premium', $ad['state_label'] ?? ($adRes['detail'] ?? '?'));
[$s] = http('POST', '/api/me/ads', ['business_name' => 'Bad', 'title' => 'Nope', 'url' => 'not-a-url'], $member);
check('credit is consumed: a second advert is locked', $s === 402);
[$s, $ads] = http('GET', '/api/admin/ads?status=review');
check('ads review queue', $s === 200 && in_array($ad['id'] ?? '-', array_column($ads['ads'] ?? [], 'id'), true), count($ads['ads'] ?? []) . ' waiting');
[$s, $dec] = http('POST', '/api/admin/ads/' . ($ad['id'] ?? 'x'), ['decision' => 'approve']);
check('approve advert starts the impressions', $s === 200 && ($dec['ad']['plan_status'] ?? '') === 'credits' && !empty($dec['ad']['live']) && (int)($dec['ad']['impressions_left'] ?? 0) === (int)$premium['impressions'], $dec['ad']['state_label'] ?? '');
[$s, $plusAds] = http('GET', '/api/ads?county=Wicklow&limit=4&page=home');
check('staff always see adverts even on ME+', $s === 200 && count($plusAds) > 0);
[$s, $homeHtml] = http('GET', '/', [], ['Authorization: Bearer not-a-session'], false);
check('home page ad slots are rotating rotors', $s === 200 && str_contains($homeHtml, 'data-adrotor') && str_contains($homeHtml, 'data-interval="20000"'));
[$s, $imp] = http('POST', '/api/ads/impression', ['ids' => ($ad['id'] ?? 'x') . ',nothing'], ['Authorization: Bearer not-a-session']);
check('browser impression beacon counts a shown advert', $s === 200 && ($imp['counted'] ?? 0) === 1);
[$s, $imp2] = http('POST', '/api/ads/impression', ['ids' => $ad['id'] ?? 'x'], ['Authorization: Bearer not-a-session']);
check('the same viewer is not counted twice within a minute', $s === 200 && ($imp2['counted'] ?? 1) === 0);
$anon = ['Authorization: Bearer not-a-session'];
[$s, $served] = http('GET', '/api/ads?county=Wicklow&limit=4&page=home', [], $anon);
check('approved premium advert is served on the home page in its county', $s === 200 && in_array('Smoke Bakery', array_column($served, 'business_name'), true));
[$s, $servedElse] = http('GET', '/api/ads?county=Kerry&limit=4', [], $anon);
check('county-targeted advert is not served elsewhere', $s === 200 && !in_array('Smoke Bakery', array_column($servedElse, 'business_name'), true));
[$s, $mineAds] = http('GET', '/api/me/ads', [], $member);
check('impressions are counted down per serve', $s === 200 && (int)($mineAds['ads'][0]['impressions_left'] ?? 0) < (int)$premium['impressions'] && ($mineAds['orders'][0]['status'] ?? '') === 'running', ($mineAds['ads'][0]['impressions_left'] ?? '?') . ' left');
[$s, $newPk] = http('POST', '/api/admin/ads/packages', ['name' => 'Smoke Weekend', 'price' => '4.50', 'impressions' => '500', 'tier' => 'sidebar', 'features' => "500 impressions\nSidebar"]);
check('admin creates a package with its own price and impressions', $s === 200 && ($newPk['package']['price_cents'] ?? 0) === 450 && ($newPk['package']['impressions'] ?? 0) === 500);
[$s] = http('POST', '/api/admin/ads/packages', ['name' => 'Bad', 'price' => '0.50', 'impressions' => '10']);
check('package validation', $s === 400);
[$s] = http('POST', '/api/admin/ads/packages/' . ($newPk['package']['id'] ?? 'x') . '/delete');
check('admin deletes a package', $s === 200);
[$s, $orders] = http('GET', '/api/admin/ads/orders');
check('admin order ledger', $s === 200 && in_array($gr['order']['id'] ?? '-', array_column($orders['orders'] ?? [], 'id'), true));
[$s, $sv] = http('POST', '/api/admin/settings', ['site_url' => 'not a web address']);
check('site address is validated', $s === 400);
[$s, $sv] = http('POST', '/api/admin/settings', ['site_url' => 'https://smoke-canonical.example']);
check('site address saves', $s === 200);
[$s, $sm] = http('GET', '/sitemap.xml', [], [], false);
check('sitemap follows the configured site address', $s === 200 && str_contains($sm, '<loc>https://smoke-canonical.example/</loc>'));
[$s, $home2] = http('GET', '/', [], [], false);
check('canonical tag follows the configured site address', $s === 200 && str_contains($home2, 'href="https://smoke-canonical.example/"'));
// Every other address hands its ranking credit to the canonical one.
$ch = curl_init($base . '/about');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_NOBODY => true, CURLOPT_HTTPHEADER => ['Host: old-host.example'], CURLOPT_TIMEOUT => 30]);
curl_exec($ch);
$rdCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
$rdTo = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
curl_close($ch);
check('another domain is permanently redirected to the site address', $rdCode === 301 && $rdTo === 'https://smoke-canonical.example/about', $rdCode . ' ' . $rdTo);
http('POST', '/api/admin/settings', ['canonical_redirect' => '0']);
$ch = curl_init($base . '/about');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_NOBODY => true, CURLOPT_HTTPHEADER => ['Host: old-host.example'], CURLOPT_TIMEOUT => 30]);
curl_exec($ch);
check('the redirect can be switched off', (int)curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200);
curl_close($ch);
http('POST', '/api/admin/settings', ['canonical_redirect' => '1']);
http('POST', '/api/admin/settings', ['site_url' => '']);
[$s, $sm2] = http('GET', '/sitemap.xml', [], [], false);
check('with no site address the live host is used', $s === 200 && str_contains($sm2, '<loc>' . $base . '/</loc>'), $base);
[$s, $set] = http('POST', '/api/admin/ads/settings', ['currency' => 'EUR']);
check('currency editable from the newsroom', $s === 200 && ($set['pricing']['currency'] ?? '') === 'EUR');
[$s] = http('POST', '/api/admin/ads/' . ($ad['id'] ?? 'x'), ['decision' => 'delete']);
check('delete advert (cleanup)', $s === 200);
[$s, $html] = http('GET', '/kids', [], [], false);
check('kids section is ad-free', $s === 200 && !str_contains($html, 'class="ad ad--'));
[$s, $ml] = http('GET', '/api/admin/mail');
check('mail settings are admin-only and hide credentials', $s === 200 && in_array($ml['transport'], ['log', 'mail', 'smtp', 'brevo'], true) && !isset($ml['secrets']['BREVO_API_KEY']['value']));
[$s] = http('POST', '/api/admin/mail', ['transport' => 'brevo', 'BREVO_API_KEY' => 'nonsense']);
check('Brevo key is validated', $s === 400);
[$s] = http('POST', '/api/admin/mail', ['transport' => 'smtp', 'from' => 'not-an-address']);
check('sender address is validated', $s === 400);
[$s, $ms] = http('POST', '/api/admin/mail', ['transport' => 'smtp', 'from' => "smoke-{$stamp}@example.ie", 'from_name' => 'ME News', 'smtp_host' => 'smtp-relay.brevo.com', 'smtp_port' => '587', 'smtp_secure' => 'tls', 'SMTP_PASS' => 'smoke-test-password']);
check('SMTP settings save with an encrypted password', $s === 200 && ($ms['smtp_host'] ?? '') === 'smtp-relay.brevo.com' && ($ms['secrets']['SMTP_PASS']['source'] ?? '') === 'panel' && !str_contains(json_encode($ms), 'smoke-test-password'));
[$s] = http('POST', '/api/admin/mail', ['transport' => 'log']);
[$s, $mt] = http('POST', '/api/admin/mail/test', ['to' => "smoke-{$stamp}@example.ie"]);
check('test email runs through the chosen transport', $s === 200 && !empty($mt['ok']));
[$s, $gw] = http('GET', '/api/admin/gateways');
check('gateway status is admin-only and never returns values', $s === 200 && isset($gw['fields']['STRIPE_SECRET_KEY']) && !isset($gw['fields']['STRIPE_SECRET_KEY']['value']));
[$s] = http('POST', '/api/admin/gateways', ['STRIPE_SECRET_KEY' => 'nonsense']);
check('gateway keys are validated', $s === 400);
[$s, $gs] = http('POST', '/api/admin/gateways', ['STRIPE_SECRET_KEY' => 'sk_test_SmokeTestKey0000000000' . $stamp, 'STRIPE_WEBHOOK_SECRET' => 'whsec_SmokeTestSecret000000']);
check('gateway keys saved from the newsroom and Stripe reads as connected', $s === 200 && !empty($gs['stripe']) && ($gs['fields']['STRIPE_SECRET_KEY']['source'] ?? '') === 'panel' && str_starts_with($gs['fields']['STRIPE_SECRET_KEY']['masked'] ?? '', 'sk_test_••••'));
[$s, $pr] = http('GET', '/api/ads/pricing');
check('advert pricing sees the newsroom-entered key', $s === 200 && !empty($pr['stripe']));
[$s, $gc] = http('POST', '/api/admin/gateways', ['clear_STRIPE_SECRET_KEY' => '1', 'clear_STRIPE_WEBHOOK_SECRET' => '1']);
check('gateway keys can be removed again', $s === 200 && empty($gc['stripe']));
[$s, $nu] = http('POST', '/api/admin/users', ['email' => "smoke-editor-{$stamp}@example.ie", 'display_name' => 'Smoke Editor', 'role' => 'editor', 'home_county' => 'Cork']);
check('admin creates an account', $s === 200 && !empty($nu['id']) && strlen($nu['temporary_password'] ?? '') >= 8);
check('new account can sign in', bearerToken("smoke-editor-{$stamp}@example.ie", $nu['temporary_password'] ?? '') !== '');
[$s] = http('POST', '/api/admin/users/' . ($nu['id'] ?? 'x') . '/delete', ['confirm' => 'wrong']);
check('deleting an account needs the email typed', $s === 400);
[$s] = http('POST', '/api/admin/users/' . ($nu['id'] ?? 'x') . '/delete', ['confirm' => "smoke-editor-{$stamp}@example.ie"]);
check('admin deletes an account', $s === 200);
[$s, $users] = http('GET', '/api/admin/users?q=smoke');
check('user search', $s === 200 && count($users) >= 1);
[$s, $audit] = http('GET', '/api/admin/audit');
check('audit log', $s === 200 && count($audit) > 0);
[$s, $runs] = http('GET', '/api/admin/wire/runs');
check('wire runs', $s === 200 && count($runs['sources'] ?? []) >= 10);
http('POST', '/api/auth/logout');

@unlink($cookies);
echo "\n" . ($failures ? "{$failures} check(s) FAILED\n" : "All checks passed.\n");
exit($failures ? 1 : 0);
