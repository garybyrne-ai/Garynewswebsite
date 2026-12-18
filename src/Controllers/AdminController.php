<?php
declare(strict_types=1);

namespace MeNews\Controllers;

use MeNews\Auth;
use MeNews\Database;
use MeNews\Http\HttpException;
use MeNews\Http\Request;
use MeNews\Http\Response;
use MeNews\Services\Audit;
use MeNews\Services\Media;
use MeNews\Services\NewsWire;
use MeNews\Services\Notifier;
use MeNews\Services\TrustEngine;
use MeNews\Stories;
use MeNews\Support\Categories;
use MeNews\Support\Locations;

/** Newsroom (editor + admin) endpoints. */
final class AdminController
{
    private static function staff(): array
    {
        return Auth::require(['editor', 'admin']);
    }

    public static function summary(Request $r): Response
    {
        self::staff();
        $out = [];
        foreach ([
            // These sit above the editorial review queue and the queue shows every kind in the
            // status chosen, so they count every kind too. The tile and the list agree.
            'pending' => "stories WHERE status='review'", 'held' => "stories WHERE status='hold'", 'published' => "stories WHERE status='published'",
            'community' => "stories WHERE kind='community' AND status='published'", 'wire' => "stories WHERE kind='wire' AND status='published'",
            'users' => 'users', 'comments_review' => "comments WHERE status='review'", 'ads_review' => "ads WHERE status='review'", 'ads_live' => "ads WHERE status='approved' AND paused=0",
            'notices_review' => "notices WHERE status='review' AND verified_at IS NOT NULL", 'closures_review' => "closures WHERE status='review'",
            'section_check' => "stories WHERE kind='wire' AND status='published' AND category_locked=0 AND suggested_category IS NOT NULL AND suggested_category<>category",
            'takedowns_open' => "takedowns WHERE status='open'",
        ] as $k => $from) {
            $out[$k] = Database::count('SELECT COUNT(*) FROM ' . $from);
        }
        $out['wire_last_refresh'] = NewsWire::lastRefresh();
        $out['wire_stale'] = NewsWire::isStale();
        return Response::json($out);
    }

    public static function stories(Request $r): Response
    {
        self::staff();
        $sql = 'SELECT s.*, u.email AS reporter_email, u.is_verified AS reporter_verified, u.reputation AS reporter_reputation FROM stories s LEFT JOIN users u ON u.id=s.author_user_id';
        $args = [];
        $where = [];
        if ($v = $r->query('status', '', 20)) {
            $where[] = 's.status=?';
            $args[] = $v;
        }
        if ($v = $r->query('kind', '', 20)) {
            $where[] = 's.kind=?';
            $args[] = $v;
        }
        if ($v = $r->query('q', '', 120)) {
            $where[] = '(s.title LIKE ? OR s.author_name LIKE ? OR s.location_name LIKE ?)';
            array_push($args, "%$v%", "%$v%", "%$v%");
        }
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $rows = Database::all($sql . ' ORDER BY s.created_at DESC LIMIT ' . $r->int('limit', 120, 1, 400), $args);
        $wireIndexMode = \MeNews\Services\Wire::indexMode();
        foreach ($rows as &$s) {
            if ($s['kind'] === 'wire') {
                $s['commentary_words'] = \MeNews\Services\Wire::commentaryWords($s);
                $s['indexable'] = \MeNews\Services\Wire::indexable($s);
                $s['index_mode'] = $wireIndexMode;
            }
            $s['moderation'] = json_decode($s['moderation_json'] ?? '{}', true) ?: new \stdClass();
            $s['media_url'] = $s['media_original'] ? '/api/admin/stories/' . $s['id'] . '/preview' : null;
            $s['url'] = '/story/' . $s['slug'];
            $exif = json_decode($s['exif_json'] ?? '{}', true) ?: [];
            $s['exif'] = $exif ?: new \stdClass();
            if ($s['kind'] === 'community') {
                $s['public_media_url'] = $s['media_original'] && $s['media_type'] === 'image' ? Media::signedQuarantineUrl($s['id']) : null;
                $s['duplicates'] = $s['image_hash'] ? self::duplicates($s['id'], $s['image_hash']) : [];
                $s['similar_headlines'] = self::similarHeadlines($s['id'], (string)$s['title']);
                $s['screening'] = self::screeningNote($s);
                $s['incident_reports'] = $s['cluster_id'] ? Database::all('SELECT id,title,author_name,location_name,status,created_at FROM stories WHERE cluster_id=? AND id<>? ORDER BY created_at', [$s['cluster_id'], $s['id']]) : [];
                $s['gps_distance_km'] = (!empty($exif['gps']) && $s['latitude'] !== null && empty($exif['gps_used_for_pin'])) ? round(\MeNews\Support\Geo::distanceKm((float)$s['latitude'], (float)$s['longitude'], (float)$exif['gps']['lat'], (float)$exif['gps']['lng']), 1) : null;
            }
            unset($s['moderation_json'], $s['exif_json'], $s['verify_token']);
        }
        return Response::json($rows);
    }

    /** Other stories carrying the same or a near-identical image (average-hash distance ≤ 6). */
    private static function duplicates(string $id, string $hash): array
    {
        $out = [];
        foreach (Database::all("SELECT id,slug,title,status,created_at,image_hash FROM stories WHERE image_hash IS NOT NULL AND id<>? AND created_at>? LIMIT 400", [$id, gmdate('Y-m-d\TH:i:s', time() - 90 * 86400) . '+00:00']) as $o) {
            $d = Media::hashDistance($hash, (string)$o['image_hash']);
            if ($d <= 6) {
                $out[] = ['id' => $o['id'], 'title' => $o['title'], 'status' => $o['status'], 'url' => '/story/' . $o['slug'], 'distance' => $d, 'created_at' => $o['created_at']];
            }
        }
        return $out;
    }

    /**
     * Stories filed in the last week whose headline covers the same ground. Publishing both
     * splits the ranking signals between two addresses and reads as padding, so the editor
     * is warned before it happens and can merge one into the other.
     *
     * @return list<array{id:string,title:string,status:string,url:string,overlap:int,created_at:string,slug:string}>
     */
    private static function similarHeadlines(string $id, string $title, int $days = 7): array
    {
        $words = static function (string $t): array {
            $stop = ['the', 'and', 'for', 'with', 'from', 'that', 'this', 'after', 'over', 'into', 'out', 'has', 'have', 'was', 'were', 'are', 'its', 'new', 'says', 'said', 'you', 'your', 'our'];
            $w = preg_split('/[^a-z0-9]+/', mb_strtolower($t)) ?: [];
            return array_values(array_unique(array_filter($w, static fn($x) => mb_strlen($x) > 2 && !in_array($x, $stop, true))));
        };
        $mine = $words($title);
        if (count($mine) < 2) {
            return [];
        }
        $since = gmdate('Y-m-d\TH:i:s', time() - $days * 86400) . '+00:00';
        $out = [];
        foreach (Database::all("SELECT id,slug,title,status,created_at,redirect_to FROM stories WHERE id<>? AND kind='community' AND status IN ('published','review','hold') AND created_at>? ORDER BY created_at DESC LIMIT 300", [$id, $since]) as $o) {
            if (!empty($o['redirect_to'])) {
                continue;
            }
            $theirs = $words((string)$o['title']);
            $shared = count(array_intersect($mine, $theirs));
            $smaller = max(1, min(count($mine), count($theirs)));
            if ($shared >= 3 || ($shared >= 2 && $shared / $smaller >= 0.6)) {
                $out[] = ['id' => $o['id'], 'slug' => (string)$o['slug'], 'title' => $o['title'], 'status' => $o['status'],
                    'url' => '/story/' . $o['slug'], 'overlap' => $shared, 'created_at' => $o['created_at']];
            }
        }
        usort($out, static fn($a, $b) => $b['overlap'] <=> $a['overlap']);
        return array_slice($out, 0, 5);
    }

    /** Preview quarantined media for editors. */
    public static function preview(Request $r, array $p): Response
    {
        self::staff();
        $s = Database::one('SELECT media_original FROM stories WHERE id=?', [$p['id']]);
        if (!$s || !$s['media_original']) {
            throw new HttpException(404, 'No media');
        }
        Media::stream(Media::path($s['media_original'], 'quarantine'));
    }

    public static function decision(Request $r, array $p): Response
    {
        $u = self::staff();
        $s = Database::one('SELECT * FROM stories WHERE id=?', [$p['id']]);
        if (!$s) {
            throw new HttpException(404, 'Story not found');
        }
        $d = $r->post('decision');
        $label = $r->post('label', $s['verification_label'] ?: ($s['kind'] === 'wire' ? 'Wire' : 'Community Report'));
        $status = ['publish' => 'published', 'hold' => 'hold', 'reject' => 'rejected', 'unpublish' => 'hold'][$d] ?? null;
        if (!$status || !Categories::validLabel($label)) {
            throw new HttpException(400, 'Invalid decision or label');
        }
        // An editor may publish without a clean automated screening. It is a deliberate act:
        // it is written into the audit log and onto the story, against their name.
        $override = $r->post('override', '0') === '1';
        $public = $s['media_public'];
        $publishedAt = $s['published_at'];
        if ($status === 'published') {
            if ($s['kind'] === 'community') {
                TrustEngine::gate($s, $override);
                $public = Media::publish($s);
            }
            $publishedAt = $publishedAt ?: now();
        }
        if ($override && $status === 'published') {
            Audit::log($u['id'], 'story.publish.override', 'story', $s['id'], 'published without a clean automated screening');
        }
        $note = $r->post('note', '', 2000);
        Database::query('UPDATE stories SET status=?,editorial_note=?,verification_label=?,media_public=?,published_at=?,updated_at=? WHERE id=?', [$status, $note, $label, $public, $publishedAt, now(), $s['id']]);
        Audit::log($u['id'], 'story.' . $d, 'story', $s['id'], $label);
        if ($s['kind'] === 'community') {
            Notifier::reportStatus($s, $status, $note);
            if ($status === 'published' && $s['status'] !== 'published' && $s['author_user_id']) {
                Database::query('UPDATE users SET reports_published=reports_published+1 WHERE id=?', [$s['author_user_id']]);
            }
        }
        if ($status === 'published' && $s['status'] !== 'published') {
            Notifier::localAlerts($s);
        }
        \MeNews\Services\Seo::pingStory(['kind' => $s['kind'], 'status' => $status, 'slug' => $s['slug']]);
        return Response::json(['ok' => true, 'status' => $status]);
    }

    /** What screened this story, in words an editor can act on. */
    private static function screeningNote(array $story): array
    {
        $m = json_decode($story['moderation_json'] ?? '{}', true) ?: [];
        $provider = (string)($m['provider'] ?? '');
        return [
            'provider' => $provider,
            'flagged' => (bool)($m['flagged'] ?? false),
            'screened' => $provider !== '' && array_key_exists('flagged', $m),
            'label' => match ($provider) {
                'openai' => 'AI safety screening',
                'keyword' => 'Built-in word filter (no AI key configured)',
                'newsroom' => 'Written in the newsroom',
                '' => 'Not screened',
                default => $provider,
            },
            'blocks_publication' => !(($provider !== '' && array_key_exists('flagged', $m) && !($m['flagged'] ?? false))
                && (!TrustEngine::strictScreening() || $provider === 'openai' || $provider === 'newsroom')),
        ];
    }

    public static function rerun(Request $r, array $p): Response
    {
        $u = self::staff();
        if (!Database::one("SELECT id FROM stories WHERE id=? AND kind='community'", [$p['id']])) {
            throw new HttpException(404, 'Report not found');
        }
        $out = TrustEngine::process($p['id']);
        Audit::log($u['id'], 'story.rerun-safety', 'story', $p['id']);
        return Response::json($out);
    }

    /** Edit editorial metadata for any story (section, place, label, featured flag). */
    public static function edit(Request $r, array $p): Response
    {
        $u = self::staff();
        $s = Database::one('SELECT * FROM stories WHERE id=?', [$p['id']]);
        if (!$s) {
            throw new HttpException(404, 'Story not found');
        }
        $category = $r->post('category', $s['category'], 40);
        if (!Categories::valid($category)) {
            throw new HttpException(400, 'Invalid section');
        }
        $label = $r->post('label', $s['verification_label'], 40);
        if (!Categories::validLabel($label)) {
            throw new HttpException(400, 'Invalid label');
        }
        $county = $r->post('county', (string)$s['county'], 60);
        $featured = (int)($r->post('is_featured', $s['is_featured'] ? '1' : '0') === '1');
        if ($featured) {
            Database::query('UPDATE stories SET is_featured=0 WHERE is_featured=1');
        }
        // The desk's own reporting on a curated headline. Written here, it is what lets the
        // page be indexed in commentary mode.
        if ($r->rawPost('desk_take') !== null) {
            Database::query('UPDATE stories SET desk_take=? WHERE id=?', [trim($r->post('desk_take', '', 20000)) ?: null, $s['id']]);
        }
        $sponsored = (int)($r->post('sponsored', ($s['sponsored'] ?? 0) ? '1' : '0') === '1');
        $sponsorName = $r->post('sponsor_name', (string)($s['sponsor_name'] ?? ''), 120);
        Database::query('UPDATE stories SET sponsored=?,sponsor_name=? WHERE id=?', [$sponsored, $sponsored ? $sponsorName : null, $s['id']]);
        Database::query('UPDATE stories SET category=?,county=?,province=?,location_name=?,verification_label=?,is_featured=?,category_locked=?,suggested_category=?,updated_at=? WHERE id=?', [
            $category, $county, $county !== '' ? Locations::provinceFor($county) : null,
            $r->post('location_name', (string)$s['location_name'], 100), $label, $featured, $category !== $s['category'] ? 1 : (int)$s['category_locked'], $category, now(), $s['id'],
        ]);
        Audit::log($u['id'], 'story.edit', 'story', $s['id'], "$category/$county/$label/featured=$featured/sponsored=$sponsored");
        \MeNews\Services\Seo::pingStory(['kind' => $s['kind'], 'status' => $s['status'], 'slug' => $s['slug']]);
        return Response::json(['ok' => true]);
    }

    /**
     * Merge a duplicate into the story we are keeping: the copy stops being published and
     * permanently redirects, so one URL answers for the story instead of splitting its signals.
     */
    public static function merge(Request $r, array $p): Response
    {
        $u = self::staff();
        $s = Database::one('SELECT * FROM stories WHERE id=?', [$p['id']]);
        if (!$s) {
            throw new HttpException(404, 'Story not found');
        }
        $keep = trim($r->post('keep', '', 200));
        if ($keep === '') {
            // Undo: the story stands on its own URL again.
            Database::query("UPDATE stories SET redirect_to=NULL, updated_at=? WHERE id=?", [now(), $s['id']]);
            Audit::log($u['id'], 'story.unmerge', 'story', $s['id'], '');
            return Response::json(['ok' => true, 'redirect_to' => null]);
        }
        $keep = basename(parse_url($keep, PHP_URL_PATH) ?: $keep);
        $target = Database::one('SELECT id,slug FROM stories WHERE slug=? OR id=?', [$keep, $keep]);
        if (!$target) {
            throw new HttpException(404, 'No story with that address to merge into');
        }
        if ($target['id'] === $s['id']) {
            throw new HttpException(400, 'A story cannot be merged into itself');
        }
        if ((string)$target['slug'] === '') {
            throw new HttpException(400, 'The story being kept has no public address yet');
        }
        Database::query('UPDATE stories SET redirect_to=?, updated_at=? WHERE id=?', [$target['slug'], now(), $s['id']]);
        // Anything that already pointed here follows the chain to the story we kept.
        Database::query('UPDATE stories SET redirect_to=? WHERE redirect_to=?', [$target['slug'], $s['slug']]);
        Audit::log($u['id'], 'story.merge', 'story', $s['id'], 'into ' . $target['slug']);
        \MeNews\Services\Seo::pingStory(['kind' => $s['kind'], 'status' => 'published', 'slug' => $target['slug']]);
        return Response::json(['ok' => true, 'redirect_to' => $target['slug']]);
    }

    /**
     * Write or update an original newsroom story — the desk's own reporting, a business
     * spotlight, a blog post. This is newsroom copy, not a public submission, so it does not
     * go through the community Trust Engine: the person writing it is the editor, and their
     * account is on the byline and in the audit log.
     */
    public static function compose(Request $r): Response
    {
        $u = self::staff();
        $id = $r->post('id', '', 40);
        $existing = $id !== '' ? Database::one('SELECT * FROM stories WHERE id=?', [$id]) : null;
        if ($id !== '' && !$existing) {
            throw new HttpException(404, 'Story not found');
        }
        if ($existing && ($existing['kind'] ?? '') === 'wire') {
            throw new HttpException(400, 'Wire headlines belong to their publisher and cannot be rewritten here.');
        }

        $title = trim($r->post('title', '', 180));
        $body = trim($r->post('body', '', 60000));
        if (mb_strlen($title) < 8) {
            throw new HttpException(400, 'Give the story a headline of at least 8 characters.');
        }
        if (mb_strlen($body) < 40) {
            throw new HttpException(400, 'Write at least a couple of sentences before saving.');
        }
        $category = $r->post('category', 'Local', 40);
        if (!Categories::valid($category)) {
            throw new HttpException(400, 'Choose a section that exists.');
        }
        $label = $r->post('label', 'Official', 40);
        if (!Categories::validLabel($label) || $label === 'Wire') {
            throw new HttpException(400, 'Choose an editorial label.');
        }
        $county = $r->post('county', '', 80);
        if ($county !== '' && !in_array($county, Locations::countyNames(), true)) {
            throw new HttpException(400, 'That is not an Irish county.');
        }
        $imageUrl = trim($r->post('image_url', '', 500));
        if ($imageUrl !== '' && !preg_match('~^https?://~i', $imageUrl)) {
            throw new HttpException(400, 'The image address must start with http:// or https://');
        }
        $summary = trim($r->post('summary', '', 400));
        $summary = $summary !== '' ? $summary : excerpt($body, 220);
        $sponsored = (int)($r->post('sponsored', '0') === '1');
        $publish = $r->post('status', 'hold') === 'published';

        // Newsroom copy is screened by the person writing it. Recorded as such so the
        // publication gate and the review queue both show where the check came from.
        $moderation = json_encode(['provider' => 'newsroom', 'flagged' => false,
            'note' => 'Written in the newsroom by ' . $u['display_name'] . '. Editorial copy is not machine screened.']);

        $fields = [
            'title' => $title, 'summary' => $summary, 'body' => $body, 'category' => $category,
            'county' => $county, 'province' => $county !== '' ? Locations::provinceFor($county) : null,
            'location_name' => $r->post('location_name', '', 100), 'verification_label' => $label,
            'image_url' => $imageUrl !== '' ? $imageUrl : null,
            'sponsored' => $sponsored, 'sponsor_name' => $sponsored ? $r->post('sponsor_name', '', 120) : null,
            'status' => $publish ? 'published' : 'hold', 'updated_at' => now(),
            'moderation_json' => $moderation, 'safety_score' => 95, 'category_locked' => 1,
        ];

        if ($existing) {
            $fields['published_at'] = $publish ? ($existing['published_at'] ?: now()) : $existing['published_at'];
            $set = implode(',', array_map(static fn($k) => $k . '=?', array_keys($fields)));
            Database::query('UPDATE stories SET ' . $set . ' WHERE id=?', array_merge(array_values($fields), [$existing['id']]));
            $storyId = $existing['id'];
            $slug = (string)$existing['slug'];
            Audit::log($u['id'], 'story.compose.update', 'story', $storyId, $title);
        } else {
            $storyId = uuid();
            $slug = Stories::makeSlug($title, $storyId);
            Database::insert('stories', array_merge($fields, [
                'id' => $storyId, 'slug' => $slug, 'kind' => 'community', 'created_at' => now(),
                'author_user_id' => $u['id'], 'author_name' => $u['display_name'],
                'published_at' => $publish ? now() : null,
                'trust_score' => 80, 'reporter_verified_at' => now(),
            ]));
            Audit::log($u['id'], 'story.compose', 'story', $storyId, $title . ($publish ? ' (published)' : ' (draft)'));
            if ($publish) {
                Database::query('UPDATE users SET reports_published=reports_published+1 WHERE id=?', [$u['id']]);
            }
        }
        if ($publish) {
            \MeNews\Services\Seo::pingStory(['kind' => 'community', 'status' => 'published', 'slug' => $slug]);
        }
        return Response::json(['ok' => true, 'id' => $storyId, 'slug' => $slug,
            'url' => '/story/' . $slug, 'status' => $publish ? 'published' : 'hold']);
    }

    /** One story with its full body, for loading back into the writing form. */
    public static function composeLoad(Request $r, array $p): Response
    {
        self::staff();
        $s = Database::one('SELECT id,slug,kind,title,summary,body,desk_take,category,county,location_name,verification_label,image_url,sponsored,sponsor_name,status FROM stories WHERE id=?', [$p['id']]);
        if (!$s) {
            throw new HttpException(404, 'Story not found');
        }
        return Response::json($s);
    }

    /**
      * Draft ME's own local angle on a curated wire headline. This only ever returns text
      * to the editor's screen — it writes nothing to the story. Saving happens when the
      * editor presses Save on the box, through the ordinary edit endpoint, under their name.
      */
    public static function draftAngle(Request $r, array $p): Response
    {
        $u = self::staff();
        $s = Database::one('SELECT * FROM stories WHERE id=?', [$p['id']]);
        if (!$s) {
            throw new HttpException(404, 'Story not found');
        }
        if (($s['kind'] ?? '') !== 'wire') {
            throw new HttpException(400, 'The local angle is for curated wire headlines. Our own stories are written in full under Write a story.');
        }
        if (!\MeNews\Services\Assist::configured()) {
            throw new HttpException(400, 'No Anthropic API key is set. Add one under Settings → Newsroom assistant.');
        }
        try {
            $out = \MeNews\Services\Assist::localAngle($s, $r->post('steer', '', 300));
        } catch (\Throwable $e) {
            throw new HttpException(502, $e->getMessage());
        }
        Audit::log($u['id'], 'story.angle.draft', 'story', $s['id'], $out['model'] . ' · ' . $out['words'] . ' words');
        return Response::json($out + ['target_words' => \MeNews\Services\Assist::TARGET_WORDS]);
    }

    /** The newsroom assistant's settings: which model, whether a key is stored. */
    public static function assist(Request $r): Response
    {
        Auth::require(['admin']);
        return Response::json([
            'configured' => \MeNews\Services\Assist::configured(),
            'model' => \MeNews\Services\Assist::model(),
            'models' => \MeNews\Services\Assist::MODELS,
            'fields' => array_intersect_key(\MeNews\Services\Secrets::status(), ['ANTHROPIC_API_KEY' => true]),
            'last_used_at' => Database::setting('assist_last_at', ''),
            'target_words' => \MeNews\Services\Assist::TARGET_WORDS,
        ]);
    }

    public static function saveAssist(Request $r): Response
    {
        $u = Auth::require(['admin']);
        if ($r->post('clear_ANTHROPIC_API_KEY') === '1') {
            \MeNews\Services\Secrets::clear('ANTHROPIC_API_KEY');
        } elseif (($key = trim($r->post('ANTHROPIC_API_KEY', '', 500))) !== '') {
            \MeNews\Services\Secrets::set('ANTHROPIC_API_KEY', $key);
        }
        $model = $r->post('assist_model', '', 60);
        if ($model !== '' && in_array($model, \MeNews\Services\Assist::MODELS, true)) {
            Database::setSetting('assist_model', $model);
        }
        Audit::log($u['id'], 'assist.save', 'settings', '', \MeNews\Services\Assist::model());
        return self::assist($r);
    }

    public static function testAssist(Request $r): Response
    {
        Auth::require(['admin']);
        try {
            return Response::json(['ok' => true, 'message' => \MeNews\Services\Assist::test()]);
        } catch (\Throwable $e) {
            throw new HttpException(502, $e->getMessage());
        }
    }

    public static function users(Request $r): Response
    {
        $u = self::staff();
        $sql = 'SELECT id,email,display_name,handle,role,is_verified,plan,title,desk,home_town,home_county,reputation,created_at,last_seen_at FROM users';
        $args = [];
        if ($v = $r->query('q', '', 120)) {
            $sql .= ' WHERE email LIKE ? OR display_name LIKE ?';
            $args = ["%$v%", "%$v%"];
        }
        $rows = Database::all($sql . ' ORDER BY created_at DESC LIMIT 300', $args);
        if ($u['role'] !== 'admin') {
            // Editors moderate people, admins manage accounts: only admins see full email addresses.
            foreach ($rows as &$row) {
                $row['email'] = preg_replace_callback('/^(.).*?(.?)@/', static fn($m) => $m[1] . '•••' . $m[2] . '@', (string)$row['email']);
            }
        }
        return Response::json($rows);
    }

    public static function updateUser(Request $r, array $p): Response
    {
        $u = Auth::require(['admin']);
        $role = $r->post('role', 'member');
        if (!in_array($role, ['admin', 'editor', 'contributor', 'member'], true)) {
            throw new HttpException(400, 'Invalid role');
        }
        if ($u['id'] === $p['id'] && $role !== 'admin') {
            throw new HttpException(400, 'You cannot remove your own administrator access');
        }
        $target = Database::one('SELECT id,role,plan FROM users WHERE id=?', [$p['id']]);
        if (!$target) {
            throw new HttpException(404, 'User not found');
        }
        $verified = (int)($r->post('is_verified') === '1');
        $rep = max(0, min(100, (int)$r->post('reputation', '50')));
        $plan = $r->post('plan', $target['plan'], 10) === 'ME+' ? 'ME+' : 'free';
        Database::query('UPDATE users SET role=?,is_verified=?,reputation=?,title=?,desk=?,plan=? WHERE id=?', [$role, $verified, $rep, $r->post('title', '', 80) ?: null, $r->post('desk', '', 40) ?: null, $plan, $p['id']]);
        if ($plan !== $target['plan']) {
            Audit::log($u['id'], 'user.plan', 'user', $p['id'], $plan . ' (complimentary, set by admin)');
        }
        if ($role !== $target['role']) {
            // A role change takes effect everywhere at once: sign the account out of every device.
            Database::query('DELETE FROM sessions WHERE user_id=?', [$p['id']]);
        }
        Audit::log($u['id'], 'user.update', 'user', $p['id'], "$role/$verified/$rep/$plan");
        return Response::json(['ok' => true]);
    }

    /** Admin creates an account (a contributor, an editor, or a member who cannot self-register). */
    public static function createUser(Request $r): Response
    {
        $u = Auth::require(['admin']);
        $email = mb_strtolower($r->post('email', '', 254));
        $name = $r->post('display_name', '', 80);
        $password = $r->rawPost('password');
        $role = $r->post('role', 'member', 20);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new HttpException(400, 'Enter a valid email address');
        }
        if (mb_strlen($name) < 2) {
            throw new HttpException(400, 'Enter the person\'s name');
        }
        if (!in_array($role, ['admin', 'editor', 'contributor', 'member'], true)) {
            throw new HttpException(400, 'Invalid role');
        }
        if (Database::one('SELECT id FROM users WHERE email=?', [$email])) {
            throw new HttpException(409, 'An account with that email already exists');
        }
        $generated = !is_string($password) || $password === '';
        if ($generated) {
            $password = bin2hex(random_bytes(6));
        } elseif (strlen($password) < 8 || strlen($password) > 1024) {
            throw new HttpException(400, 'Temporary password must be at least 8 characters');
        }
        $county = $r->post('home_county', '', 80);
        $id = uuid();
        Database::insert('users', [
            'id' => $id, 'email' => $email, 'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'display_name' => $name,
            'handle' => AccountController::uniqueHandle($name), 'role' => $role, 'title' => $r->post('title', '', 80) ?: null, 'desk' => $r->post('desk', '', 40) ?: null,
            'home_county' => in_array($county, Locations::countyNames(), true) ? $county : null, 'plan' => $r->post('plan', 'free', 10) === 'ME+' ? 'ME+' : 'free',
            'accent' => (string)random_int(0, 359), 'created_at' => now(),
        ]);
        Database::insert('subscriptions', ['user_id' => $id, 'email' => $email, 'plan' => 'free', 'status' => 'active', 'created_at' => now()]);
        Audit::log($u['id'], 'user.create', 'user', $id, "$email as $role");
        \MeNews\Services\Mailer::send($email, 'Your ME News account', '<p>Hi ' . e($name) . ',</p><p>' . e($u['display_name']) . ' has created an ME News account for you' . ($role !== 'member' ? ' as <b>' . e($role) . '</b>' : '') . '.</p><p>Sign in at <a href="' . e(absolute_url('/?auth=signin')) . '">' . e(absolute_url('/')) . '</a> with this address and the temporary password your editor gives you, then change it under <b>Security</b> in your dashboard.</p>');
        return Response::json(['ok' => true, 'id' => $id, 'temporary_password' => $generated ? $password : null]);
    }

    /** Admin deletes an account. Reports stay published under their byline text; everything personal goes. */
    public static function deleteUser(Request $r, array $p): Response
    {
        $u = Auth::require(['admin']);
        if ($u['id'] === $p['id']) {
            throw new HttpException(400, 'You cannot delete your own account from here');
        }
        $target = Database::one('SELECT id,email,role FROM users WHERE id=?', [$p['id']]);
        if (!$target) {
            throw new HttpException(404, 'User not found');
        }
        if ($target['role'] === 'admin' && (int)Database::value("SELECT COUNT(*) FROM users WHERE role='admin'") <= 1) {
            throw new HttpException(400, 'That is the last administrator');
        }
        if (mb_strtolower($r->post('confirm', '', 254)) !== mb_strtolower($target['email'])) {
            throw new HttpException(400, 'Type the account\'s email address to confirm');
        }
        Database::pdo()->beginTransaction();
        try {
            // Tables without a foreign key back to users are detached by hand; the rest cascade or null out.
            Database::query("DELETE FROM ads WHERE user_id=? AND is_house=0", [$target['id']]);
            Database::query("UPDATE ads SET user_id=NULL WHERE user_id=?", [$target['id']]);
            Database::query('UPDATE alert_subscriptions SET user_id=NULL WHERE user_id=?', [$target['id']]);
            Database::query('UPDATE votes SET user_id=NULL WHERE user_id=?', [$target['id']]);
            Database::query('DELETE FROM users WHERE id=?', [$target['id']]);
            Database::pdo()->commit();
        } catch (\Throwable $e) {
            Database::pdo()->rollBack();
            throw $e;
        }
        Audit::log($u['id'], 'user.delete', 'user', $target['id'], $target['email']);
        return Response::json(['ok' => true]);
    }

    public static function comments(Request $r): Response
    {
        self::staff();
        return Response::json(Database::all("SELECT c.*, s.title, s.slug FROM comments c JOIN stories s ON s.id=c.story_id WHERE c.status='review' ORDER BY c.created_at DESC LIMIT 200"));
    }

    public static function itemDecision(Request $r, array $p): Response
    {
        $u = self::staff();
        $table = $p['table'];
        $d = $r->post('decision');
        $allowed = $table === 'ads' ? ['approve' => 'approved', 'reject' => 'rejected'] : ['publish' => 'published', 'reject' => 'rejected'];
        if (!isset($allowed[$d])) {
            throw new HttpException(400, 'Invalid decision');
        }
        if (!Database::one("SELECT id FROM {$table} WHERE id=?", [$p['id']])) {
            throw new HttpException(404, 'Item not found');
        }
        Database::query("UPDATE {$table} SET status=? WHERE id=?", [$allowed[$d], $p['id']]);
        Audit::log($u['id'], $table . '.' . $d, $table, $p['id']);
        return Response::json(['ok' => true]);
    }

    public static function refreshLocations(Request $r): Response
    {
        $u = Auth::require(['admin']);
        set_time_limit(300);
        $rows = Locations::refreshOfficial();
        Audit::log($u['id'], 'locations.refresh', 'locations', 'ireland', (string)count($rows));
        return Response::json(['ok' => true, 'count' => count($rows), 'source' => 'CSO/Tailte Éireann 2022']);
    }

    public static function refreshWire(Request $r): Response
    {
        $u = self::staff();
        set_time_limit(300);
        $summary = NewsWire::refresh(true);
        Audit::log($u['id'], 'wire.refresh', 'wire', '', 'inserted=' . $summary['inserted']);
        $summary['last_refresh'] = NewsWire::lastRefresh();
        return Response::json($summary);
    }

    public static function wireRuns(Request $r): Response
    {
        self::staff();
        $u = Auth::user();
        $key = \MeNews\Config::get('CRON_KEY');
        return Response::json([
            'sources' => NewsWire::sources(),
            'runs' => Database::all('SELECT * FROM wire_runs ORDER BY id DESC LIMIT 60'),
            'last_refresh' => NewsWire::lastRefresh(),
            'refresh_count' => (int)Database::setting('wire_refresh_count', '0'),
            'interval_minutes' => \MeNews\Config::int('WIRE_REFRESH_MINUTES', 20),
            'auto_refresh' => \MeNews\Config::bool('WIRE_AUTO_REFRESH', true),
            'background_capable' => function_exists('fastcgi_finish_request'),
            'cron_url' => $u && $u['role'] === 'admin' && $key !== '' ? absolute_url('/cron/wire?key=' . rawurlencode($key)) : null,
            'cron_cli' => 'php ' . ME_ROOT . '/scripts/fetch-news.php --if-stale',
        ]);
    }

    /** Wire stories whose suggested section differs from the stored one (editor override queue). */
    public static function sectionCheck(Request $r): Response
    {
        self::staff();
        \MeNews\Services\NewsWire::resuggest(300);
        $rows = Database::all("SELECT id,slug,title,category,suggested_category,source_name,county,COALESCE(published_at,created_at) AS t FROM stories WHERE kind='wire' AND status='published' AND category_locked=0 AND suggested_category IS NOT NULL AND suggested_category<>category ORDER BY t DESC LIMIT 150");
        foreach ($rows as &$x) {
            $x['url'] = '/story/' . $x['slug'];
        }
        return Response::json($rows);
    }

    /** One-click re-file: accept the suggestion (or set any section) and lock it against reclassification. */
    public static function refile(Request $r, array $p): Response
    {
        $u = self::staff();
        $s = Database::one('SELECT id,category,suggested_category FROM stories WHERE id=?', [$p['id']]);
        if (!$s) {
            throw new HttpException(404, 'Story not found');
        }
        $to = $r->post('category', '', 40) ?: (string)$s['suggested_category'];
        if (!Categories::valid($to)) {
            throw new HttpException(400, 'Invalid section');
        }
        $keep = $r->post('keep') === '1';
        Database::query('UPDATE stories SET category=?,suggested_category=?,category_locked=1,updated_at=? WHERE id=?', [$keep ? $s['category'] : $to, $keep ? $s['category'] : $to, now(), $s['id']]);
        Audit::log($u['id'], $keep ? 'story.keep-section' : 'story.refile', 'story', $s['id'], $s['category'] . '→' . ($keep ? $s['category'] : $to));
        return Response::json(['ok' => true, 'category' => $keep ? $s['category'] : $to]);
    }

    // ------------------------------------------------------------ local layer

    public static function notices(Request $r): Response
    {
        self::staff();
        $status = $r->query('status', 'review', 20);
        $sql = 'SELECT * FROM notices' . ($status !== 'all' ? ' WHERE status=?' : '') . ' ORDER BY created_at DESC LIMIT 200';
        $rows = Database::all($sql, $status !== 'all' ? [$status] : []);
        foreach ($rows as &$n) {
            $n['url'] = '/notices/' . $n['kind'] . '/' . $n['slug'];
            $n['extra'] = json_decode((string)($n['extra_json'] ?? '{}'), true) ?: new \stdClass();
            unset($n['verify_token'], $n['extra_json']);
        }
        return Response::json($rows);
    }

    public static function noticeDecision(Request $r, array $p): Response
    {
        $u = self::staff();
        return Response::json(\MeNews\Services\Notices::decide($p['id'], $r->post('decision', '', 20), $r->post('note', '', 1000) ?: null, $u['id']));
    }

    public static function closures(Request $r): Response
    {
        self::staff();
        return Response::json(Database::all('SELECT id,created_at,status,school,county,town,closed_on,reopens_on,reason,contact_name,contact_role,contact_email,verified_at,published_at FROM closures ORDER BY created_at DESC LIMIT 200'));
    }

    public static function closureDecision(Request $r, array $p): Response
    {
        $u = self::staff();
        $status = ['publish' => 'published', 'reject' => 'rejected', 'unpublish' => 'review'][$r->post('decision', '', 20)] ?? null;
        if (!$status) {
            throw new HttpException(400, 'Invalid decision');
        }
        Database::query('UPDATE closures SET status=?,published_at=COALESCE(published_at,?) WHERE id=?', [$status, $status === 'published' ? now() : null, $p['id']]);
        Audit::log($u['id'], 'closure.' . $status, 'closure', $p['id']);
        return Response::json(['ok' => true, 'status' => $status]);
    }

    /** Site settings editable by administrators (prices, WhatsApp numbers, wire mode, ownership text). */
    public static function settings(Request $r): Response
    {
        Auth::require(['admin']);
        $keys = self::settingKeys();
        $out = [];
        foreach ($keys as $k => $meta) {
            $out[$k] = ['value' => Database::setting($k, (string)$meta['default']), 'label' => $meta['label'], 'group' => $meta['group'], 'type' => $meta['type'], 'options' => $meta['options'] ?? null, 'labels' => $meta['labels'] ?? null, 'hint' => $meta['hint'] ?? null];
        }
        $out['site_url']['hint'] = 'Currently using ' . rtrim(absolute_url('/'), '/') . ' for the sitemap, canonical tags, feeds, emails and payment return URLs. Leave blank to follow whichever domain visitors use.';
        $key = \MeNews\Services\Seo::indexNowKey();
        $out['_indexnow'] = ['value' => $key, 'label' => 'IndexNow key', 'group' => 'Search engines', 'type' => 'readonly',
            'hint' => 'Served at ' . absolute_url('/' . $key . '.txt') . '. Bing, Yandex, Seznam and Naver are told the moment a story is published or edited.'
                . (Database::setting('indexnow_last_at') ? ' Last ping ' . Database::setting('indexnow_last_at') . ' → ' . Database::setting('indexnow_last_result') . '.' : ' No ping sent yet.')];
        return Response::json($out);
    }

    /** Payment gateway credentials: status only, never the values. */
    public static function gateways(Request $r): Response
    {
        Auth::require(['admin']);
        return Response::json([
            'fields' => \MeNews\Services\Secrets::status(),
            'stripe' => \MeNews\Services\Stripe::configured(), 'paypal' => \MeNews\Services\PayPal::configured(),
            'webhooks' => ['stripe' => absolute_url('/api/stripe/webhook'), 'paypal' => absolute_url('/api/paypal/webhook')],
            'key_source' => \MeNews\Config::get('APP_KEY') !== '' ? 'APP_KEY' : 'storage/data/.secret_key',
        ]);
    }

    /** Email delivery: transport, addresses and the encrypted credentials. */
    public static function mail(Request $r): Response
    {
        Auth::require(['admin']);
        $m = \MeNews\Services\Mailer::class;
        return Response::json([
            'transport' => $m::transport(),
            'transports' => $m::TRANSPORTS,
            'configured' => $m::configured(),
            'from' => $m::from(),
            'from_name' => $m::fromName(),
            'reply_to' => $m::replyTo(),
            'smtp_host' => $m::setting('smtp_host', 'SMTP_HOST'),
            'smtp_port' => $m::setting('smtp_port', 'SMTP_PORT', '587'),
            'smtp_user' => $m::setting('smtp_user', 'SMTP_USER'),
            'smtp_secure' => $m::setting('smtp_secure', 'SMTP_SECURE', 'tls'),
            'secrets' => array_intersect_key(\MeNews\Services\Secrets::status(), array_flip(['SMTP_PASS', 'BREVO_API_KEY'])),
            'last_error' => Database::setting('mail_last_error', ''),
            'last_sent_at' => Database::setting('mail_last_sent_at', ''),
            'log_path' => 'storage/logs/mail.log',
        ]);
    }

    public static function saveMail(Request $r): Response
    {
        $u = Auth::require(['admin']);
        $m = \MeNews\Services\Mailer::class;
        $transport = $r->post('transport', '', 10);
        if ($transport !== '' && !in_array($transport, $m::TRANSPORTS, true)) {
            throw new HttpException(400, 'Unknown transport');
        }
        foreach (['from', 'reply_to'] as $k) {
            $v = trim($r->post($k, '', 254));
            if ($v !== '' && !filter_var($v, FILTER_VALIDATE_EMAIL)) {
                throw new HttpException(400, 'Enter a valid ' . str_replace('_', ' ', $k) . ' address');
            }
        }
        $port = (int)$r->post('smtp_port', '587', 6);
        if ($port < 1 || $port > 65535) {
            throw new HttpException(400, 'SMTP port must be between 1 and 65535');
        }
        $secure = $r->post('smtp_secure', 'tls', 6);
        Database::setSetting('mail_transport', $transport ?: $m::transport());
        foreach (['from', 'from_name', 'reply_to', 'smtp_host', 'smtp_user'] as $k) {
            Database::setSetting('mail_' . $k, trim($r->post($k, '', 254)));
        }
        Database::setSetting('mail_smtp_port', (string)$port);
        Database::setSetting('mail_smtp_secure', in_array($secure, ['tls', 'ssl', 'none'], true) ? $secure : 'tls');
        $changed = [];
        foreach (['SMTP_PASS', 'BREVO_API_KEY'] as $name) {
            if ($r->post('clear_' . $name, '', 1) === '1') {
                \MeNews\Services\Secrets::clear($name);
                $changed[] = $name . ' cleared';
                continue;
            }
            $v = $r->rawPost($name);
            if (is_string($v) && trim($v) !== '') {
                \MeNews\Services\Secrets::set($name, $v);
                $changed[] = $name;
            }
        }
        Database::setSetting('mail_last_error', '');
        Audit::log($u['id'], 'mail.settings', 'settings', 'mail', $m::transport() . ($changed ? ' · ' . implode(', ', $changed) : ''));
        return self::mail($r);
    }

    /** Send a real message so delivery is proven before readers depend on it. */
    public static function testMail(Request $r): Response
    {
        $u = Auth::require(['admin']);
        $to = trim($r->post('to', '', 254)) ?: $u['email'];
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new HttpException(400, 'Enter a valid address to send the test to');
        }
        Database::setSetting('mail_last_error', '');
        $m = \MeNews\Services\Mailer::class;
        $sent = $m::send($to, 'ME News test email', '<p>This is a test from the ME News newsroom.</p><p>If you are reading it, <b>' . e($m::transport()) . '</b> delivery is working and alerts, digests and receipts will reach your readers.</p><p style="color:#59685f;font-size:13px">Sent ' . e(date_irish(now())) . ' by ' . e($u['display_name']) . '.</p>');
        $err = (string)Database::setting('mail_last_error', '');
        Audit::log($u['id'], 'mail.test', 'settings', 'mail', $to . ' · ' . ($err ?: 'ok'));
        if ($err !== '') {
            if (preg_match('/\b(401|403)\b/', $err)) {
                $err = $m::transport() === 'brevo'
                    ? 'Brevo rejected the API key. Check it was copied in full and is an SMTP/API key, not a marketing key.'
                    : 'The mail server rejected the username or password.';
            }
            throw new HttpException(502, 'Delivery failed: ' . $err . ' The message was written to storage/logs/mail.log instead.');
        }
        return Response::json(['ok' => (bool)$sent, 'message' => $m::transport() === 'log'
            ? 'Written to storage/logs/mail.log — choose SMTP or Brevo to send for real.'
            : 'Test sent to ' . $to . ' via ' . $m::transport() . '. Check the inbox, and the spam folder the first time.']);
    }

    public static function saveGateways(Request $r): Response
    {
        $u = Auth::require(['admin']);
        $changed = [];
        foreach (array_keys(\MeNews\Services\Secrets::FIELDS) as $name) {
            if (($r->post('clear_' . $name, '', 1)) === '1') {
                \MeNews\Services\Secrets::clear($name);
                $changed[] = $name . ' cleared';
                continue;
            }
            $v = $r->rawPost($name);
            if (is_string($v) && trim($v) !== '') {
                \MeNews\Services\Secrets::set($name, $v);
                $changed[] = $name;
            }
        }
        if ($changed) {
            Audit::log($u['id'], 'gateways.update', 'settings', 'gateways', implode(', ', $changed));
        }
        return Response::json(['ok' => true, 'changed' => $changed, 'fields' => \MeNews\Services\Secrets::status(), 'stripe' => \MeNews\Services\Stripe::configured(), 'paypal' => \MeNews\Services\PayPal::configured()]);
    }

    public static function testGateway(Request $r): Response
    {
        $u = Auth::require(['admin']);
        $gateway = $r->post('gateway', '', 10);
        try {
            $out = \MeNews\Services\Secrets::test($gateway);
        } catch (\JsonException | \RuntimeException $e) {
            if (str_contains($e->getMessage(), '401') || str_contains($e->getMessage(), '403')) {
                throw new HttpException(400, ucfirst($gateway) . ' rejected the credentials. Check they were copied in full and belong to the right mode (test/live, sandbox/live).');
            }
            throw new HttpException(502, ucfirst($gateway) . ' could not be reached: ' . $e->getMessage());
        }
        Audit::log($u['id'], 'gateways.test', 'settings', $gateway, $out['message']);
        return Response::json($out);
    }

    public static function saveSettings(Request $r): Response
    {
        $u = Auth::require(['admin']);
        $keys = self::settingKeys();
        $saved = [];
        foreach ($_POST as $k => $v) {
            if (!isset($keys[$k]) || !is_string($v)) {
                continue;
            }
            $v = trim($v);
            $meta = $keys[$k];
            if ($k === 'site_url' && $v !== '') {
                $v = \MeNews\Config::normaliseBase($v);
                if ($v === '') {
                    throw new HttpException(400, 'Site address must be a web address such as https://menews.ie');
                }
            }
            if ($meta['type'] === 'cents') {
                $v = (string)max(0, (int)round((float)str_replace(',', '.', $v) * 100));
            } elseif ($meta['type'] === 'int') {
                $v = (string)max(0, (int)$v);
            } elseif ($meta['type'] === 'select' && !in_array($v, $meta['options'], true)) {
                continue;
            }
            Database::setSetting($k, mb_substr($v, 0, (int)($meta['max'] ?? 500)));
            $saved[] = $k;
        }
        Audit::log($u['id'], 'settings.save', 'settings', '', implode(',', $saved));
        \MeNews\Config::forgetBaseUrl();
        return Response::json(['ok' => true, 'saved' => $saved]);
    }

    private static function settingKeys(): array
    {
        $keys = [
            'site_url' => ['label' => 'Site address (canonical domain)', 'group' => 'Ownership', 'type' => 'text', 'default' => ''],
            'canonical_redirect' => ['label' => 'Send every other address to the canonical domain (301)', 'group' => 'Ownership', 'type' => 'select', 'options' => ['1', '0'], 'labels' => ['1' => 'Yes — redirect to the site address', '0' => 'No — serve on any address'], 'default' => '1',
                'hint' => 'With the site address set, a visit to the hosting address or the bare domain is permanently redirected to it, so Google credits one address. Needs the site address above.'],
            'archive_gate' => ['label' => 'Members\' archive gate', 'group' => 'Membership', 'type' => 'select', 'options' => ['0', '1'], 'labels' => ['0' => 'Off — every report stays free', '1' => 'On — older reports are members-only'], 'default' => '0',
                'hint' => 'Off: every published report stays free and indexable. On: reports older than the window below are summarised for non-members — search and AI crawlers still get the full text, and the page declares the gate in its structured data.'],
            'archive_days' => ['label' => 'Free archive window (days)', 'group' => 'Membership', 'type' => 'int', 'default' => '14', 'hint' => 'Only used when the gate above is on.'],
            'assist_model' => ['label' => 'Newsroom assistant model', 'group' => 'Newsroom assistant', 'type' => 'select',
                'options' => \MeNews\Services\Assist::MODELS,
                'labels' => ['claude-opus-5-5' => 'Claude Opus 5.5 — best judgement (about half a cent a draft)',
                    'claude-sonnet-5-5' => 'Claude Sonnet 5.5 — quicker and cheaper',
                    'claude-haiku-5-5' => 'Claude Haiku 5.5 — cheapest'],
                'default' => 'claude-opus-5-5',
                'hint' => 'Used by the “Draft with Claude” button on a wire story. It drafts ME\'s own local angle — never a summary of the publisher\'s article — and an editor rewrites and signs it before anything is saved. The API key goes in the panel above.'],
            'analytics_snippet' => ['label' => 'Analytics / tracking code', 'group' => 'Analytics', 'type' => 'textarea', 'default' => '', 'max' => 8000,
                'hint' => 'Paste the whole snippet your provider gives you — Google Analytics, Google Tag Manager, Plausible, Fathom, Umami, Clarity, a Meta or TikTok pixel. '
                    . 'It goes into the <head> of every public page. It is left out of the newsroom and the dashboard so your own visits do not count as traffic.'],
            'analytics_consent' => ['label' => 'When to load it', 'group' => 'Analytics', 'type' => 'select', 'options' => ['consent', 'always'],
                'labels' => ['consent' => 'Only after the reader accepts cookies (required for Google Analytics in the EU)', 'always' => 'On every page view (cookieless analytics only)'],
                'default' => 'consent',
                'hint' => 'Google Analytics, Tag Manager and advertising pixels set cookies, so under GDPR and the Irish ePrivacy regulations they must wait for consent — keep the first option. '
                    . 'Plausible, Fathom and Umami set no cookies and can load on every view.'],
            'screening_mode' => ['label' => 'Safety screening before publication', 'group' => 'Moderation', 'type' => 'select', 'options' => ['auto', 'strict'],
                'labels' => ['auto' => 'Automatic — use AI when a key is set, the word filter otherwise', 'strict' => 'Strict — refuse to publish without a clean AI screening'],
                'default' => 'auto',
                'hint' => 'Automatic keeps the newsroom working whether or not an OpenAI key is configured; an editor still approves every report by hand. Strict is for newsrooms that have a key and want it enforced. Either way an editor can publish deliberately, and that is recorded in the audit log.'],
            'wire_indexing' => ['label' => 'Search indexing of curated wire headlines', 'group' => 'Wire', 'type' => 'select',
                'options' => \MeNews\Services\Wire::INDEX_MODES,
                'labels' => [
                    'off' => 'Signpost only — noindex, canonical to the publisher (recommended)',
                    'commentary' => 'Index once the desk has added ' . \MeNews\Services\Wire::COMMENTARY_WORDS . '+ words of its own',
                    'all' => 'Index every wire page (risky — read the note)',
                ],
                'default' => 'off',
                'hint' => 'A wire page holds the publisher\'s headline and one-line summary and nothing else, so on "index every wire page" you are asking Google to index '
                    . 'pages with no writing of your own. Google calls that scraped content and judges it across the whole site, which puts your original reporting at risk too. '
                    . '"Index once the desk has added its own words" is the safe way to get value from them: write the local angle on a story under All stories, and that page becomes yours.'],
            'wire_mode' => ['label' => 'Wire display', 'group' => 'Wire', 'type' => 'select', 'options' => ['clustered', 'full', 'links'], 'default' => 'clustered'],
            'wire_images' => ['label' => 'Show publisher images on wire cards', 'group' => 'Wire', 'type' => 'select', 'options' => ['1', '0'], 'labels' => ['1' => 'Yes', '0' => 'No'], 'default' => '1'],
            'plus_price_cents' => ['label' => 'ME+ monthly price (€)', 'group' => 'Membership', 'type' => 'cents', 'default' => '399'],
            'plus_annual_cents' => ['label' => 'ME+ annual price (€)', 'group' => 'Membership', 'type' => 'cents', 'default' => '3900'],
            'ads_price_cents' => ['label' => 'Advertising monthly price (€)', 'group' => 'Advertising', 'type' => 'cents', 'default' => '2500'],
            'ads_trial_days' => ['label' => 'Advertising free trial (days)', 'group' => 'Advertising', 'type' => 'int', 'default' => '7'],
            'ad_rotate_seconds' => ['label' => 'Advert rotation (seconds per advert)', 'group' => 'Advertising', 'type' => 'int', 'default' => '20'],
            'whatsapp_number' => ['label' => 'WhatsApp reporting number (national)', 'group' => 'Community', 'type' => 'text', 'default' => ''],
            'whatsapp_channel' => ['label' => 'WhatsApp channel link (national)', 'group' => 'Community', 'type' => 'text', 'default' => ''],
            'contact_email' => ['label' => 'Editorial contact email', 'group' => 'Ownership', 'type' => 'text', 'default' => ''],
            'owner_name' => ['label' => 'Owner / publisher name', 'group' => 'Ownership', 'type' => 'text', 'default' => 'Gary Byrne'],
            'owner_company' => ['label' => 'Publishing company', 'group' => 'Ownership', 'type' => 'text', 'default' => 'ME News Ireland'],
            'owner_address' => ['label' => 'Registered address', 'group' => 'Ownership', 'type' => 'text', 'default' => 'Ireland'],
        ];
        // Search engine ownership checks, pasted straight from each console.
        foreach (\MeNews\Services\Seo::VERIFY as $key => $meta) {
            $keys[$key] = ['label' => ucfirst(explode('_', $key)[1]) . ' verification code', 'group' => 'Search engines', 'type' => 'text', 'default' => '',
                'hint' => 'The content value only, not the whole tag. Published as <meta name="' . $meta . '">.'];
        }
        // Published as schema.org sameAs so Google and AI assistants can tie the accounts to the publication.
        foreach (\MeNews\Services\Seo::SOCIAL as $key => $label) {
            $keys[$key] = ['label' => $label, 'group' => 'Social profiles', 'type' => 'text', 'default' => ''];
        }
        foreach (Locations::countyNames() as $c) {
            $keys['whatsapp_' . slugify($c)] = ['label' => $c . ' WhatsApp reporting number', 'group' => 'WhatsApp by county', 'type' => 'text', 'default' => ''];
            $keys['whatsapp_channel_' . slugify($c)] = ['label' => $c . ' WhatsApp channel link', 'group' => 'WhatsApp channels by county', 'type' => 'text', 'default' => ''];
        }
        return $keys;
    }

    public static function audit(Request $r): Response
    {
        Auth::require(['admin']);
        return Response::json(Database::all('SELECT a.*, u.display_name FROM audit_log a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.created_at DESC LIMIT 300'));
    }
}
