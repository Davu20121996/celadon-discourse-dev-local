<?php

namespace App\Http\Controllers;

use App\Models\ServiceConnection;
use App\Services\DiscourseMiniAppSettings;
use App\Services\DiscoursePublicReader;
use App\Services\DiscourseReviewReader;
use App\Services\PublicForumContent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class PublicForumController extends Controller
{
    private const PAGE_SIZE = 8;

    private const MAX_PAGE = 1000;

    public function __construct(private readonly DiscoursePublicReader $reader, private readonly PublicForumContent $content) {}

    public function link(): JsonResponse
    {
        $baseUrl = DiscourseMiniAppSettings::current()['base_url'];
        $url = ServiceConnection::validHttpsOrigin($baseUrl) ? rtrim($baseUrl, '/').'/latest' : null;

        return response()->json(['url' => $url])->header('Cache-Control', 'no-store');
    }

    public function index(Request $request): JsonResponse
    {
        return $this->feed($request, '/latest.json');
    }

    public function category(Request $request, string $category): JsonResponse
    {
        if ($category === 'notifications') {
            return $this->feed($request, $this->notificationPath());
        }

        abort_unless(in_array($category, DiscourseMiniAppSettings::categoryKeys(), true), 404);
        $settings = DiscourseMiniAppSettings::current();
        $path = $settings['categories'][$category] ?? null;
        abort_if($category === 'review' && $path === null, 404);
        if ($category === 'review' && $path === DiscourseReviewReader::CATEGORY_PATH) {
            abort_if($request->has('subcategory'), 404);
            // Old visitor mode uses the existing interactions key only as the
            // verified user's actual forum identity, never as a shared staff account.
            if ($this->reader->isMember() && DiscourseReviewReader::legacyEnabled($settings['base_url'])
                && ! filled(config('services.discourse.review_api_key'))) {
                return $this->feed($request, $path.'/l/latest.json', categoryId: DiscourseReviewReader::CATEGORY_ID, fresh: true)
                    ->header('Cache-Control', 'private, no-store');
            }
            abort_unless($request->boolean('review_preview'), 404);
            return $this->feed($request, $path.'/l/latest.json', categoryId: DiscourseReviewReader::CATEGORY_ID, fresh: true, review: true)
                ->header('Cache-Control', 'private, no-store');
        }
        if ($category === 'review' && $path === '/c/dev/54' && rtrim($settings['base_url'], '/') === 'https://forum.alnataplus.com') {
            $this->reader->requireMember();
            abort_if($request->has('subcategory'), 404);
            return $this->feed($request, $path.'/l/latest.json', categoryId: '54', fresh: true)
                ->header('Cache-Control', 'private, no-store');
        }
        // Legacy public preview for other explicitly configured categories.
        // Only a category that Discourse itself exposes publicly can be read this way.
        if ($category === 'review' && ! $this->reader->isMember() && $request->boolean('review_preview')) {
            return $this->feed($request, $path.'/l/latest.json', categoryId: basename($path), fresh: true)
                ->header('Cache-Control', 'no-store');
        }
        $memberIds = DiscourseMiniAppSettings::memberCategoryIds($settings);
        $protected = in_array($category, DiscourseMiniAppSettings::MEMBER_CATEGORIES, true)
            || ($path && in_array(basename($path), $memberIds, true));
        if ($protected) {
            $this->reader->requireMember();
        }
        $data = $request->validate(['subcategory' => ['sometimes', 'string', 'regex:/\A[1-9][0-9]{0,18}\z/']]);
        if ($path === null) {
            return $this->feed($request, null);
        }
        $parent = basename($path);
        $slugPath = substr($path, 0, strrpos($path, '/'));
        $selected = $data['subcategory'] ?? $parent;
        if ($this->reader->isMember()) {
            abort_unless($selected === $parent, 404);

            return $this->feed($request, $path.'/l/latest.json', categoryId: $parent);
        }
        $children = [];
        try {
            $rows = $this->reader->fetch($settings['base_url'], '/site.json')['categories'] ?? [];
        } catch (HttpExceptionInterface) {
            $rows = [];
        }
        $tree = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (! is_array($row) || ($row['read_restricted'] ?? false) || ! is_string($row['slug'] ?? null)) {
                continue;
            }
            $id = DiscoursePublicReader::id($row['id'] ?? null);
            if ($id !== null && ! in_array($id, $memberIds, true)) {
                $tree[$id] = $row;
            }
        }
        if ($selected !== $parent) {
            $ancestors = [];
            $current = $selected;
            while ($current !== $parent && isset($tree[$current]) && ! isset($ancestors[$current])) {
                $row = $tree[$current];
                $ancestors[$current] = rawurlencode($row['slug']);
                $current = DiscoursePublicReader::id($row['parent_category_id'] ?? null);
            }
            abort_unless($current === $parent, 404);
            $path = DiscourseMiniAppSettings::categoryPath($slugPath.'/'.implode('/', array_reverse($ancestors)).'/'.$selected, $settings['base_url']);
            abort_if($path === null, 404);
        }
        foreach ($tree as $id => $row) {
            if (DiscoursePublicReader::id($row['parent_category_id'] ?? null) === $selected && is_string($row['name'] ?? null)) {
                $children[] = ['id' => (string) $id, 'name' => $this->content->text($row['name'], 100)];
            }
        }
        $hot = $children !== [];
        $metadata = ['subcategories' => $children, 'hot' => $hot,
            'category_name' => $selected === $parent ? null : $this->content->text($tree[$selected]['name'] ?? '', 100)];

        if ($hot && $request->query('sort') !== 'latest') {
            try {
                return $this->feed($request, $path.'/l/top.json', ['period' => 'weekly'], $metadata);
            } catch (HttpExceptionInterface $error) {
                if ($error->getStatusCode() !== 404) {
                    throw $error;
                }
            }
        }

        return $this->feed($request, $path.'/l/latest.json', metadata: array_replace($metadata, ['hot' => false]));
    }

    private function notificationPath(): string
    {
        $tags = $this->reader->fetch(DiscourseMiniAppSettings::current()['base_url'], '/tags.json');
        foreach ($tags['tags'] ?? [] as $tag) {
            $name = $tag['name'] ?? null;
            if (! is_string($name) || Str::slug($name) !== 'thong-bao') {
                continue;
            }
            $id = DiscoursePublicReader::id($tag['id'] ?? null);
            $slug = $tag['slug'] ?? null;

            return $id && is_string($slug) && $slug !== ''
                ? '/tag/'.rawurlencode($slug).'/'.$id.'.json'
                : '/tag/'.rawurlencode($name).'.json';
        }

        return '/tag/thong-bao.json';
    }

    private function feed(Request $request, ?string $path, array $filters = [], array $metadata = [], ?string $categoryId = null, bool $fresh = false, bool $review = false): JsonResponse
    {
        $validated = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PAGE]]);
        $page = (int) ($validated['page'] ?? 1);
        if ($path === null) {
            return response()->json(['topics' => [], 'page' => $page, 'has_next' => false, 'configured' => false]);
        }

        $query = http_build_query(['page' => $page - 1, 'per_page' => self::PAGE_SIZE] + $filters);
        $settings = DiscourseMiniAppSettings::current();
        $fullPath = $path.'?'.$query;
        $list = ($review ? app(DiscourseReviewReader::class)->fetch($fullPath)
            : $this->reader->fetch($settings['base_url'], $fullPath, fresh: $fresh))['topic_list'] ?? null;
        $memberIds = DiscourseMiniAppSettings::memberCategoryIds($settings);
        $topics = $list['topics'] ?? null;
        abort_unless(is_array($topics), 503);

        $rows = [];
        foreach ($topics as $topic) {
            if (! is_array($topic) || ! $this->reader->canPreview($topic)) {
                continue;
            }
            $id = DiscoursePublicReader::id($topic['category_id'] ?? null);
            if ($categoryId !== null ? $id !== $categoryId : in_array($id, $memberIds, true)) {
                continue;
            }
            $rows[] = [
                'id' => (string) $topic['id'],
                'title' => $this->content->text($topic['title'], 240),
                'replies' => max(0, (int) ($topic['posts_count'] ?? 1) - 1),
            ];
        }

        $more = $list['more_topics_url'] ?? null;

        return response()->json([
            'topics' => $rows,
            'page' => $page,
            'has_next' => $page < self::MAX_PAGE && is_string($more) && $more !== '',
            ...$metadata,
        ]);
    }

    public function show(Request $request, string $selector): JsonResponse
    {
        $settings = DiscourseMiniAppSettings::current();
        $id = preg_match('/\A[1-9][0-9]{0,18}\z/', $selector) ? $selector : null;
        if ($id === null) {
            abort_unless(in_array($selector, DiscourseMiniAppSettings::topicKeys(), true), 404);
            $id = $settings['topics'][$selector] ?? $request->query('topic_id');
        }
        abort_unless(is_string($id) && preg_match('/\A[1-9][0-9]{0,18}\z/', $id), 404);

        $path = '/t/'.$id;
        $dedicatedReview = $request->boolean('review_preview')
            && ($settings['categories']['review'] ?? null) === DiscourseReviewReader::CATEGORY_PATH;
        if ($dedicatedReview) {
            $topic = $this->reader->isMember() && DiscourseReviewReader::legacyEnabled($settings['base_url'])
                && ! filled(config('services.discourse.review_api_key'))
                ? $this->reader->topic($settings['base_url'], $id, fresh: true)
                : app(DiscourseReviewReader::class)->fetch($path.'.json');
            abort_unless($this->reader->canPreview($topic) && (string) $topic['id'] === $id
                && DiscoursePublicReader::id($topic['category_id'] ?? null) === DiscourseReviewReader::CATEGORY_ID, 404);
        } elseif ($request->boolean('review_preview')) {
            $review = $settings['categories']['review'] ?? null;
            abort_if($review === null, 404);
            if ($review === '/c/dev/54' && rtrim($settings['base_url'], '/') === 'https://forum.alnataplus.com') {
                $this->reader->requireMember();
            }
            $topic = $this->reader->isMember()
                ? $this->reader->topic($settings['base_url'], $id, fresh: true)
                : $this->reader->fetch($settings['base_url'], '/t/'.$id.'.json', fresh: true);
            abort_unless($this->reader->canPreview($topic) && (string) $topic['id'] === $id
                && DiscoursePublicReader::id($topic['category_id'] ?? null) === basename($review), 404);
        } else {
            $topic = $this->reader->topic($settings['base_url'], $id);
        }
        $first = $this->reader->firstPost($topic);
        abort_unless(is_array($first) && is_string($first['cooked'] ?? null) && empty($first['hidden']) && empty($first['deleted_at']), 404);

        $response = ['topic' => [
            'id' => $id,
            'url' => rtrim($settings['base_url'], '/').$path,
            'title' => $this->content->text($topic['title'], 240),
            'author' => $this->content->text(($first['name'] ?? '') ?: ($first['username'] ?? ''), 100),
            'author_username' => $this->content->text($first['username'] ?? '', 100),
            'body' => $this->content->text($first['cooked'], 12000),
            'html' => $this->content->sanitizeHtml($first['cooked'], $settings['base_url']),
            'replies' => max(0, (int) ($topic['posts_count'] ?? 1) - 1),
        ]];
        if ($dedicatedReview) {
            $response['topic']['review_read_only'] = true;
            unset($response['topic']['replies']);
        } elseif ($this->reader->isMember() && $this->reader->replyPermission($topic) !== true) {
            unset($response['topic']['replies']);
        } elseif ($request->boolean('include_comments')) {
            try {
                $response['discussion'] = $this->content->discussionPage($settings['base_url'], $topic, null);
                $response['topic']['replies'] = $response['discussion']['replies'];
            } catch (HttpExceptionInterface $error) {
                if ($error->getStatusCode() < 500) {
                    throw $error;
                }
            }
        }

        return response()->json($response)->header('Cache-Control', 'no-store');
    }

    public function comments(Request $request, string $topic): JsonResponse
    {
        $data = $request->validate([
            'before' => ['sometimes', 'string', 'regex:/\A[1-9][0-9]{0,18}\z/'],
            'expected' => ['sometimes', 'string', 'regex:/\A[1-9][0-9]{0,18}\z/'],
        ]);
        $forum = DiscourseMiniAppSettings::current()['base_url'];
        $source = $this->reader->topic($forum, $topic);
        if (isset($data['expected']) && ! in_array($data['expected'], $this->reader->postIds($source), true)) {
            $source = $this->reader->topic($forum, $topic, fresh: true);
        }
        if ($this->reader->isMember() && $this->reader->replyPermission($source) !== true) {
            return response()->json(['error' => 'forum_reply_forbidden'], 403)->header('Cache-Control', 'private, no-store');
        }
        $page = $this->content->discussionPage($forum, $source, $data['before'] ?? null);
        if (isset($page['version']) && $request->query('version') === $page['version']) {
            return response()->json(['unchanged' => true])->header('Cache-Control', 'no-store');
        }

        return response()->json($page, isset($page['error']) ? 409 : 200)->header('Cache-Control', 'no-store');
    }
}
