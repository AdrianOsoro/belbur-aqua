<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Queries\CustomerDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Customers for the command palette (Ctrl+K): matches for a search, or the customers this
 * administrator opened most recently when nothing is typed yet.
 */
final class CustomerLookupController extends Controller
{
    /** Session key holding the ids of recently opened customers, newest first. */
    public const RECENT = 'recent_customers';

    public function __invoke(Request $request, CustomerDirectory $directory): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));
        if (mb_strlen($term) >= 2) {
            $rows = $directory->quickSearch($term, 8);
        } else {
            $ids = array_slice(array_map('intval', (array) $request->session()->get(self::RECENT, [])), 0, 6);
            $customers = Customer::query()->whereIn('id', $ids)->get(['id', 'name', 'customer_number', 'phone'])->keyBy('id');
            $rows = collect($ids)->map(fn (int $id) => $customers->get($id))->filter()->values();
        }

        return response()->json([
            'recent' => mb_strlen($term) < 2,
            'customers' => $rows->map(fn ($customer) => [
                'name' => $customer->name,
                'detail' => trim($customer->customer_number.($customer->phone ? ' · '.$customer->phone : '')),
                'url' => route('admin.billing.accounts.show', $customer->id, absolute: false),
            ])->values(),
        ]);
    }

    /** Remember that a customer's page was opened, for the palette's "Recent" list. */
    public static function remember(int $customerId): void
    {
        $recent = array_map('intval', (array) session()->get(self::RECENT, []));
        session()->put(self::RECENT, array_slice(array_values(array_unique([$customerId, ...$recent])), 0, 6));
    }
}
