<?php

namespace App\Http\Controllers;

use App\Models\ForumAccountRequest;
use App\Models\ForumInteraction;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AdminForumInteractionController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'status' => ['nullable', 'in:queued,processing,sent,moderation,failed'],
            'topic' => ['nullable', 'regex:/\A[1-9][0-9]{0,18}\z/'],
            'receipt' => ['nullable', 'uuid'],
        ]);
        $entries = ForumInteraction::query()
            ->select(['id', 'created_at', 'finished_at', 'topic_id', 'discourse_user_id', 'kind',
                'reply_to_post_id', 'status', 'attempts', 'last_error'])
            ->selectSub(DB::table('forum_comment_images')->selectRaw('count(*)')
                ->whereColumn('interaction_id', 'forum_interactions.id'), 'image_count')
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['topic'] ?? null, fn ($query, $topic) => $query->where('topic_id', $topic))
            ->when($filters['receipt'] ?? null, fn ($query, $receipt) => $query->whereKey($receipt))
            ->where(fn ($query) => $query->whereNull('finished_at')->orWhere('finished_at', '>=', now()->subDays(3)))
            ->latest()->orderByDesc('id')->simplePaginate(25)->withQueryString();
        $accounts = ForumAccountRequest::query()
            ->when($filters['receipt'] ?? null, fn ($query, $receipt) => $query->whereKey($receipt))
            ->where(fn ($query) => $query->whereNull('finished_at')->orWhere('finished_at', '>=', now()->subDays(3)))
            ->latest()->orderByDesc('id')->simplePaginate(25, pageName: 'account_page')->withQueryString();

        return view('backend-admin-forum-interactions', compact('accounts', 'entries', 'filters'));
    }
}
