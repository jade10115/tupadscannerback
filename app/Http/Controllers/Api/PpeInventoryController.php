<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Carbon\Carbon;

class PpeInventoryController extends Controller
{
    private array $divisions = ['NLFO', 'WLFO', 'SLFO', 'SFO', 'ESFO', 'NSFO', 'Region'];

    /**
     * Fetch overall Shirt/Cap/ID balances, matrix, releases, deliveries, and signatories
     * Used by both Admin Inventory and Public Read-Only View
     */
    public function index(Request $request)
    {
        $this->ensureBucketsExist();

        $year = (int) ($request->query('year', date('Y')));

        $buckets = DB::table('ppe_stock_buckets')->get();

        $summary = [
            'overall_shirts' => (int) $buckets->sum('shirts'),
            'overall_caps'   => (int) $buckets->sum('caps'),
            'overall_ids'    => (int) $buckets->sum('ids'),
            'buckets'        => $buckets,
        ];

        $releases = DB::table('ppe_releases')
            ->whereYear('date_released', $year)
            ->orderByDesc('date_released')
            ->orderByDesc('id')
            ->get();

        $deliveries = DB::table('ppe_deliveries')
            ->whereYear('date_added', $year)
            ->orderByDesc('date_added')
            ->orderByDesc('id')
            ->get();

        $matrix = [];
        foreach ($this->divisions as $div) {
            $matrix[$div] = array_fill(1, 12, 0);
        }

        foreach ($releases as $rel) {
            $month = (int) Carbon::parse($rel->date_released)->format('n');
            $div = $rel->division;
            if (!isset($matrix[$div])) {
                $matrix[$div] = array_fill(1, 12, 0);
            }
            $matrix[$div][$month] += (int) $rel->quantity;
        }

        $signatories = $this->getSignatoriesData();

        return response()->json([
            'year'                 => $year,
            'summary'              => $summary,
            'matrix'               => $matrix,
            'releases'             => $releases,
            'deliveries'           => $deliveries,
            'signatories'          => $signatories,
            'total_released_year'  => (int) $releases->sum('quantity'),
            'total_delivered_year' => (int) $deliveries->sum('quantity'),
            'last_updated'         => now()->toIso8601String(),
        ]);
    }

    /**
     * Record a PPE Release with separate Shirts, Caps, and IDs deduction
     */
    public function storeRelease(Request $request)
    {
        $this->ensureBucketsExist();

        $validated = $request->validate([
            'date_released'   => 'required|date',
            'division'        => 'required|string|max:50',
            'adl_number'      => 'nullable|string|max:100',
            'lgu_division'    => 'required|string|max:150',
            'bucket_category' => 'required|in:LONG_SLEEVES_OLD_CAP,DRIFIT_TUPAD_CAP',
            'shirts_deducted' => 'required|integer|min:0',
            'caps_deducted'   => 'required|integer|min:0',
            'ids_deducted'    => 'required|integer|min:0',
            'remarks'         => 'nullable|string|max:255',
        ]);

        $deductShirts = (int) $validated['shirts_deducted'];
        $deductCaps   = (int) $validated['caps_deducted'];
        $deductIds    = (int) $validated['ids_deducted'];
        $qty          = max($deductShirts, $deductCaps, $deductIds);

        if ($qty <= 0) {
            return response()->json([
                'message' => 'Please enter at least 1 quantity for Shirts, Caps, or IDs.'
            ], 422);
        }

        $bucketCategory = $validated['bucket_category'];

        $parts = [];
        if ($deductShirts > 0) {
            $parts[] = $bucketCategory === 'LONG_SLEEVES_OLD_CAP' ? 'Long Sleeves' : 'Dri-Fit';
        }
        if ($deductCaps > 0) {
            $parts[] = $bucketCategory === 'LONG_SLEEVES_OLD_CAP' ? 'Old Cap' : 'TUPAD Cap';
        }
        if ($deductIds > 0) {
            $parts[] = 'New ID';
        }
        $ppeTypeLabel = implode(' + ', $parts);

        return DB::transaction(function () use ($validated, $qty, $bucketCategory, $deductShirts, $deductCaps, $deductIds, $ppeTypeLabel) {
            $bucket = DB::table('ppe_stock_buckets')
                ->where('category', $bucketCategory)
                ->lockForUpdate()
                ->first();

            $idBucket = DB::table('ppe_stock_buckets')
                ->where('category', 'DRIFIT_TUPAD_CAP')
                ->lockForUpdate()
                ->first();

            if (!$bucket) {
                return response()->json([
                    'message' => 'Selected stock category was not found.'
                ], 422);
            }

            if ($bucket->shirts < $deductShirts) {
                return response()->json([
                    'message' => "Insufficient {$bucket->label} Shirts. Available: {$bucket->shirts}."
                ], 422);
            }

            if ($bucket->caps < $deductCaps) {
                return response()->json([
                    'message' => "Insufficient {$bucket->label} Caps. Available: {$bucket->caps}."
                ], 422);
            }

            if ($deductIds > 0 && (!$idBucket || $idBucket->ids < $deductIds)) {
                $availIds = $idBucket->ids ?? 0;
                return response()->json([
                    'message' => "Insufficient TUPAD IDs. Available: {$availIds}."
                ], 422);
            }

            if ($deductShirts > 0 || $deductCaps > 0) {
                DB::table('ppe_stock_buckets')
                    ->where('category', $bucketCategory)
                    ->update([
                        'shirts'     => DB::raw("shirts - {$deductShirts}"),
                        'caps'       => DB::raw("caps - {$deductCaps}"),
                        'updated_at' => now(),
                    ]);
            }

            if ($deductIds > 0) {
                DB::table('ppe_stock_buckets')
                    ->where('category', 'DRIFIT_TUPAD_CAP')
                    ->update([
                        'ids'        => DB::raw("ids - {$deductIds}"),
                        'updated_at' => now(),
                    ]);
            }

            $id = DB::table('ppe_releases')->insertGetId([
                'quantity'        => $qty,
                'date_released'   => $validated['date_released'],
                'division'        => $validated['division'],
                'adl_number'      => $validated['adl_number'] ?? null,
                'lgu_division'    => $validated['lgu_division'],
                'ppe_type'        => $ppeTypeLabel,
                'bucket_category' => $bucketCategory,
                'shirts_deducted' => $deductShirts,
                'caps_deducted'   => $deductCaps,
                'ids_deducted'    => $deductIds,
                'remarks'         => $validated['remarks'] ?? null,
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);

            return response()->json([
                'success' => true,
                'id'      => $id,
                'message' => 'PPE release recorded and inventory deducted.',
            ]);
        });
    }

    /**
     * Add Delivered PPE Stock with separate Shirts, Caps, and IDs inputs
     */
    public function storeDelivery(Request $request)
    {
        $this->ensureBucketsExist();

        $validated = $request->validate([
            'date_added'      => 'required|date',
            'bucket_category' => 'required|in:LONG_SLEEVES_OLD_CAP,DRIFIT_TUPAD_CAP',
            'shirts_added'    => 'required|integer|min:0',
            'caps_added'      => 'required|integer|min:0',
            'ids_added'       => 'required|integer|min:0',
            'remarks'         => 'nullable|string|max:255',
        ]);

        $addShirts = (int) $validated['shirts_added'];
        $addCaps   = (int) $validated['caps_added'];
        $addIds    = (int) $validated['ids_added'];
        $qty       = max($addShirts, $addCaps, $addIds);

        if ($qty <= 0) {
            return response()->json([
                'message' => 'Please enter at least 1 quantity for Shirts, Caps, or IDs.'
            ], 422);
        }

        $bucketCategory = $validated['bucket_category'];

        $parts = [];
        if ($addShirts > 0) {
            $parts[] = $bucketCategory === 'LONG_SLEEVES_OLD_CAP' ? 'LONG SLEEVES' : 'DRI-FIT';
        }
        if ($addCaps > 0) {
            $parts[] = $bucketCategory === 'LONG_SLEEVES_OLD_CAP' ? 'OLD CAP' : 'TUPAD CAP';
        }
        if ($addIds > 0) {
            $parts[] = 'NEW ID';
        }
        $ppeTypeLabel = implode(' + ', $parts);

        return DB::transaction(function () use ($validated, $qty, $bucketCategory, $addShirts, $addCaps, $addIds, $ppeTypeLabel) {
            if ($addShirts > 0 || $addCaps > 0) {
                DB::table('ppe_stock_buckets')
                    ->where('category', $bucketCategory)
                    ->update([
                        'shirts'     => DB::raw("shirts + {$addShirts}"),
                        'caps'       => DB::raw("caps + {$addCaps}"),
                        'updated_at' => now(),
                    ]);
            }

            if ($addIds > 0) {
                DB::table('ppe_stock_buckets')
                    ->where('category', 'DRIFIT_TUPAD_CAP')
                    ->update([
                        'ids'        => DB::raw("ids + {$addIds}"),
                        'updated_at' => now(),
                    ]);
            }

            DB::table('ppe_deliveries')->insert([
                'date_added'      => $validated['date_added'],
                'quantity'        => $qty,
                'ppe_type'        => $ppeTypeLabel,
                'bucket_category' => $bucketCategory,
                'shirts_added'    => $addShirts,
                'caps_added'      => $addCaps,
                'ids_added'       => $addIds,
                'remarks'         => $validated['remarks'] ?? null,
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Delivered PPE stock added to inventory.',
            ]);
        });
    }

    /**
     * Save editable PDF Report Signatories & Designations
     */
    public function updateSignatories(Request $request)
    {
        $validated = $request->validate([
            'prepared_by_name'        => 'nullable|string|max:150',
            'prepared_by_designation' => 'required|string|max:150',
            'reviewed_by_name'        => 'required|string|max:150',
            'reviewed_by_designation' => 'required|string|max:150',
            'noted_by_name'           => 'required|string|max:150',
            'noted_by_designation'    => 'required|string|max:150',
        ]);

        if (Schema::hasTable('ppe_signatories')) {
            $existing = DB::table('ppe_signatories')->first();
            if ($existing) {
                DB::table('ppe_signatories')->where('id', $existing->id)->update(array_merge($validated, [
                    'updated_at' => now(),
                ]));
            } else {
                DB::table('ppe_signatories')->insert(array_merge($validated, [
                    'created_at' => now(),
                    'updated_at' => now(),
                ]));
            }
        }

        return response()->json([
            'success'     => true,
            'signatories' => $this->getSignatoriesData(),
            'message'     => 'Signatories updated successfully.',
        ]);
    }

    /**
     * Delete a release record and restore deducted stock
     */
    public function destroyRelease($id)
    {
        return DB::transaction(function () use ($id) {
            $release = DB::table('ppe_releases')->where('id', $id)->first();
            if (!$release) {
                return response()->json(['message' => 'Release record not found.'], 404);
            }

            DB::table('ppe_stock_buckets')
                ->where('category', $release->bucket_category)
                ->update([
                    'shirts'     => DB::raw("shirts + {$release->shirts_deducted}"),
                    'caps'       => DB::raw("caps + {$release->caps_deducted}"),
                    'updated_at' => now(),
                ]);

            if ($release->ids_deducted > 0) {
                DB::table('ppe_stock_buckets')
                    ->where('category', 'DRIFIT_TUPAD_CAP')
                    ->update([
                        'ids'        => DB::raw("ids + {$release->ids_deducted}"),
                        'updated_at' => now(),
                    ]);
            }

            DB::table('ppe_releases')->where('id', $id)->delete();

            return response()->json([
                'success' => true,
                'message' => 'Release removed and stock restored.',
            ]);
        });
    }

    /**
     * Automatically creates the two stock bucket rows if missing
     */
    private function ensureBucketsExist(): void
    {
        if (!Schema::hasTable('ppe_stock_buckets')) {
            return;
        }

        $defaults = [
            [
                'category' => 'LONG_SLEEVES_OLD_CAP',
                'label'    => 'Long Sleeves & Old Cap',
            ],
            [
                'category' => 'DRIFIT_TUPAD_CAP',
                'label'    => 'Dri-Fit & TUPAD Cap / New ID',
            ],
        ];

        foreach ($defaults as $item) {
            $exists = DB::table('ppe_stock_buckets')
                ->where('category', $item['category'])
                ->exists();

            if (!$exists) {
                DB::table('ppe_stock_buckets')->insert([
                    'category'   => $item['category'],
                    'label'      => $item['label'],
                    'shirts'     => 0,
                    'caps'       => 0,
                    'ids'        => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    private function getSignatoriesData(): array
    {
        if (Schema::hasTable('ppe_signatories')) {
            $row = DB::table('ppe_signatories')->first();
            if ($row) {
                return (array) $row;
            }
        }

        return [
            'prepared_by_name'        => '',
            'prepared_by_designation' => 'TUPAD COORDINATOR',
            'reviewed_by_name'        => 'GEMMA D. DE LA CRUZ',
            'reviewed_by_designation' => 'SENIOR LEO / DILEEP Regional Focal',
            'noted_by_name'           => 'VIRGILIO A. DOROJA JR.',
            'noted_by_designation'    => 'Chief LEO / Head, TSSD',
        ];
    }
}