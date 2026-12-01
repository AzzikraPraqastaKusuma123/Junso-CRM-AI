<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreAddressRequest;
use App\Models\Address;
use App\Services\ShippingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class AddressController extends Controller
{
    /**
     * Autocomplete area untuk form alamat: dari satu kata kunci kembalikan
     * daftar wilayah (provinsi/kota/kecamatan/kode pos) yang dikenali kurir.
     * Endpoint JSON ringan dipanggil komponen pencari di Akun & Checkout.
     */
    public function searchAreas(Request $request, ShippingService $shipping): JsonResponse
    {
        return response()->json([
            'areas' => $shipping->searchAreas((string) $request->string('q')),
        ]);
    }

    public function index(Request $request): Response
    {
        $addresses = $request->user()->addresses()
            ->orderByDesc('is_default')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Address $address): array => [
                'id' => $address->id,
                'label' => $address->label,
                'recipient_name' => $address->recipient_name,
                'phone' => $address->phone,
                'province' => $address->province,
                'city' => $address->city,
                'district' => $address->district,
                'postal_code' => $address->postal_code,
                'courier_area_code' => $address->courier_area_code,
                'address_line' => $address->address_line,
                'is_default' => $address->is_default,
            ])->all();

        return Inertia::render('account/addresses', ['addresses' => $addresses]);
    }

    public function store(StoreAddressRequest $request): RedirectResponse
    {
        $user = $request->user();
        $isFirst = ! $user->addresses()->exists();

        $user->addresses()->create([
            ...$request->validated(),
            'is_default' => $isFirst,
        ]);

        return back()->with('success', 'Alamat ditambahkan.');
    }

    public function update(StoreAddressRequest $request, Address $address): RedirectResponse
    {
        $this->authorizeAddress($request, $address);

        $address->update($request->validated());

        return back()->with('success', 'Alamat diperbarui.');
    }

    public function destroy(Request $request, Address $address): RedirectResponse
    {
        $this->authorizeAddress($request, $address);

        $wasDefault = $address->is_default;
        $address->delete();

        // Bila alamat utama dihapus, jadikan alamat tersisa pertama sebagai utama.
        if ($wasDefault) {
            $next = $request->user()->addresses()->orderByDesc('id')->first();
            $next?->update(['is_default' => true]);
        }

        return back()->with('success', 'Alamat dihapus.');
    }

    public function setDefault(Request $request, Address $address): RedirectResponse
    {
        $this->authorizeAddress($request, $address);

        DB::transaction(function () use ($request, $address): void {
            $request->user()->addresses()->update(['is_default' => false]);
            $address->update(['is_default' => true]);
        });

        return back()->with('success', 'Alamat utama diperbarui.');
    }

    private function authorizeAddress(Request $request, Address $address): void
    {
        abort_unless($address->user_id === $request->user()->id, 403);
    }
}
