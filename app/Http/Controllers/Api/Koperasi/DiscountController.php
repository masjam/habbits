<?php

namespace App\Http\Controllers\Api\Koperasi;

use App\Http\Controllers\Controller;
use App\Models\CoopDiscount;
use App\Models\CoopProduct;
use Illuminate\Http\Request;

class DiscountController extends Controller
{
    public function index(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $status = $request->query('status', 'all');

        $query = CoopDiscount::query()->orderByDesc('is_active')->orderByDesc('created_at');

        if ($search !== '') {
            $query->where(fn($q) => $q->where('name', 'like', "%{$search}%")->orWhere('product_category', 'like', "%{$search}%")->orWhere('notes', 'like', "%{$search}%"));
        }
        if ($status === 'active') {
            $query->activeOn();
        } elseif ($status === 'inactive') {
            $query->where('is_active', false);
        }

        return response()->json([
            'success' => true,
            'message' => 'Daftar promo diskon koperasi berhasil diambil.',
            'data' => [
                'discounts'  => $query->paginate(min(50, max(1, (int) $request->query('per_page', 20)))),
                'categories' => CoopProduct::distinct()->pluck('category')->filter()->sort()->values()->all(),
                'stats'      => [
                    'total'      => CoopDiscount::count(),
                    'active_now' => CoopDiscount::activeOn()->count(),
                    'event_only' => CoopDiscount::whereNotNull('start_date')->orWhereNotNull('end_date')->count(),
                ],
                'filters'    => ['search' => $search, 'status' => $status],
            ],
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateDiscount($request);
        $data['created_by'] = auth()->id();
        $discount = CoopDiscount::create($data);

        return response()->json([
            'success' => true,
            'message' => "Promo diskon \"{$data['name']}\" berhasil ditambahkan.",
            'data'    => $discount,
        ], 201);
    }

    public function update(Request $request, CoopDiscount $discount)
    {
        $data = $this->validateDiscount($request);
        $discount->update($data);

        return response()->json([
            'success' => true,
            'message' => "Promo diskon \"{$discount->name}\" berhasil diperbarui.",
            'data'    => $discount->fresh(),
        ]);
    }

    public function toggle(CoopDiscount $discount)
    {
        $discount->update(['is_active' => !$discount->is_active]);
        $label = $discount->is_active ? 'diaktifkan' : 'dinonaktifkan';

        return response()->json([
            'success' => true,
            'message' => "Promo \"{$discount->name}\" berhasil {$label}.",
            'data'    => $discount->fresh(),
        ]);
    }

    public function destroy(CoopDiscount $discount)
    {
        $name = $discount->name;
        $discount->delete();

        return response()->json([
            'success' => true,
            'message' => "Promo \"{$name}\" berhasil dihapus.",
        ]);
    }

    private function validateDiscount(Request $request): array
    {
        $validated = $request->validate([
            'name'             => 'required|string|max:120',
            'discount_type'    => 'required|in:percentage,fixed',
            'discount_value'   => ['required', 'numeric', 'min:0.01', $request->input('discount_type') === 'percentage' ? 'max:100' : 'max:100000000'],
            'max_discount'     => 'nullable|numeric|min:0',
            'min_purchase'     => 'nullable|numeric|min:0',
            'member_type'      => 'nullable|in:pegawai,wali_murid,siswa,umum,registered',
            'product_category' => 'nullable|string|max:100',
            'start_date'       => 'nullable|date',
            'end_date'         => 'nullable|date|after_or_equal:start_date',
            'is_active'        => 'boolean',
            'notes'            => 'nullable|string|max:255',
        ]);

        $validated['min_purchase'] = (float) ($validated['min_purchase'] ?? 0);
        $validated['is_active'] = $request->boolean('is_active', true);
        $validated['member_type'] = $validated['member_type'] ?: null;
        $validated['product_category'] = !empty($validated['product_category']) ? trim($validated['product_category']) : null;
        if ($validated['discount_type'] === 'fixed') {
            $validated['max_discount'] = null;
        }

        return $validated;
    }
}
