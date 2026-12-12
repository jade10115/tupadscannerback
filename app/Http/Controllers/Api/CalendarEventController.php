<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CalendarEvent;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CalendarEventController extends Controller
{
    private const CATEGORIES = ['training', 'orientation', 'payout', 'meeting', 'deadline', 'holiday', 'other'];
    private const DIVISIONS  = ['NLFO', 'WLFO', 'SLFO', 'SFO', 'ESFO', 'NSFO', 'Region'];

    /**
     * GET /calendar-events?from=YYYY-MM-DD&to=YYYY-MM-DD
     * Returns every event that overlaps the requested range.
     */
    public function index(Request $request)
    {
        $request->validate([
            'from'     => 'nullable|date',
            'to'       => 'nullable|date',
            'category' => 'nullable|string',
            'division' => 'nullable|string',
        ]);

        $q = CalendarEvent::query();

        if ($request->filled('from')) {
            $q->where('end_date', '>=', $request->from);
        }
        if ($request->filled('to')) {
            $q->where('start_date', '<=', $request->to);
        }
        if ($request->filled('category')) {
            $q->where('category', $request->category);
        }
        if ($request->filled('division')) {
            $q->where('division', $request->division);
        }

        return response()->json(
            $q->orderBy('start_date')->orderBy('start_time')->orderBy('id')->get()
        );
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $data['created_by'] = optional($request->user())->id;

        $event = CalendarEvent::create($data);

        return response()->json($event, 201);
    }

    public function update(Request $request, $id)
    {
        $event = CalendarEvent::findOrFail($id);
        $event->update($this->validated($request));

        return response()->json($event->fresh());
    }

    public function destroy($id)
    {
        CalendarEvent::findOrFail($id)->delete();

        return response()->json(['success' => true]);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'title'       => 'required|string|max:255',
            'description' => 'nullable|string|max:5000',
            'category'    => ['required', Rule::in(self::CATEGORIES)],
            'division'    => ['nullable', Rule::in(self::DIVISIONS)],
            'location'    => 'nullable|string|max:255',
            'start_date'  => 'required|date',
            'end_date'    => 'required|date|after_or_equal:start_date',
            'all_day'     => 'required|boolean',
            'start_time'  => 'nullable|date_format:H:i',
            'end_time'    => 'nullable|date_format:H:i',
        ]);

        if (!empty($data['all_day'])) {
            $data['start_time'] = null;
            $data['end_time']   = null;
        }

        return $data;
    }
}
