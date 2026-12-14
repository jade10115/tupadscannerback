<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LandingContent;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LandingContentController extends Controller
{
    private const TYPES = ['news', 'update', 'job', 'program', 'flagship', 'office', 'staff'];

    /** Types shown newest-first; the rest follow "sort_order". */
    private const DATED_TYPES = ['news', 'update', 'job'];

    /**
     * PUBLIC  GET /public/landing
     * Everything the landing page needs, published items only, grouped by type.
     */
    public function publicIndex()
    {
        $rows = LandingContent::where('is_published', true)->get()->groupBy('type');

        $out = [];
        foreach (self::TYPES as $type) {
            $list = $rows->get($type, collect());

            $list = in_array($type, self::DATED_TYPES, true)
                ? $list->sort(function ($a, $b) {
                    $da = optional($a->published_at)->format('Y-m-d') ?? '0000-00-00';
                    $db = optional($b->published_at)->format('Y-m-d') ?? '0000-00-00';
                    return [$db, $a->sort_order, $a->id] <=> [$da, $b->sort_order, $b->id];
                })
                : $list->sort(fn ($a, $b) => [$a->sort_order, $a->id] <=> [$b->sort_order, $b->id]);

            $out[$type] = $list->values();
        }

        return response()->json($out);
    }

    /** ADMIN  GET /landing-contents?type=news */
    public function index(Request $request)
    {
        $this->ensureAdmin($request);

        $q = LandingContent::query();
        if ($request->filled('type')) {
            $q->where('type', $request->type);
        }

        return response()->json(
            $q->orderBy('type')->orderBy('sort_order')->orderByDesc('id')->get()
        );
    }

    public function store(Request $request)
    {
        $this->ensureAdmin($request);

        $data = $this->validated($request);
        $data['created_by'] = optional($request->user())->id;

        return response()->json(LandingContent::create($data), 201);
    }

    public function update(Request $request, $id)
    {
        $this->ensureAdmin($request);

        $item = LandingContent::findOrFail($id);
        $item->update($this->validated($request));

        return response()->json($item->fresh());
    }

    /** ADMIN  PATCH /landing-contents/{id}/toggle  (publish / hide) */
    public function toggle(Request $request, $id)
    {
        $this->ensureAdmin($request);

        $item = LandingContent::findOrFail($id);
        $item->update(['is_published' => !$item->is_published]);

        return response()->json($item->fresh());
    }

    public function destroy(Request $request, $id)
    {
        $this->ensureAdmin($request);

        $item = LandingContent::findOrFail($id);

        // Org chart: re-attach the children of a deleted person to that person's boss.
        if ($item->type === 'staff') {
            $newParent = $item->meta['parent_id'] ?? null;
            foreach (LandingContent::where('type', 'staff')->get() as $child) {
                $meta = $child->meta ?? [];
                if (($meta['parent_id'] ?? null) == $item->id) {
                    $meta['parent_id'] = $newParent;
                    $child->update(['meta' => $meta]);
                }
            }
        }

        $item->delete();

        return response()->json(['success' => true]);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'type'         => ['required', Rule::in(self::TYPES)],
            'title'        => 'required|string|max:255',
            'subtitle'     => 'nullable|string|max:255',
            'body'         => 'nullable|string|max:30000',
            'image_url'    => 'nullable|string|max:4000000',
            'link_url'     => 'nullable|string|max:1000',
            'meta'         => 'nullable|array',
            'sort_order'   => 'nullable|integer|min:0|max:100000',
            'is_published' => 'nullable|boolean',
            'published_at' => 'nullable|date',
        ]);

        $data['sort_order']   = $data['sort_order'] ?? 0;
        $data['is_published'] = $data['is_published'] ?? true;

        return $data;
    }

    /** Only administrators may edit the public page. */
    private function ensureAdmin(Request $request): void
    {
        $user = $request->user();

        $isAdmin = $user && (
            (method_exists($user, 'isAdmin') && $user->isAdmin())
            || in_array(strtolower((string) ($user->role ?? '')), ['admin', 'administrator', 'superadmin', 'super admin'], true)
        );

        abort_unless($isAdmin, 403, 'Only administrators can edit the landing page.');
    }
}
