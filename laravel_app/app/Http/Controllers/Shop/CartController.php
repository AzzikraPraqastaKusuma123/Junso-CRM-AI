<?php

namespace App\Http\Controllers\Shop;

use App\Http\Controllers\Controller;
use App\Http\Requests\AddCartItemRequest;
use App\Http\Requests\UpdateCartItemRequest;
use App\Models\ProductVariant;
use App\Services\CartService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class CartController extends Controller
{
    public function __construct(private CartService $cart) {}

    public function index(): Response
    {
        // Data cart sudah tersedia via shared prop Inertia
        return Inertia::render('shop/cart');
    }

    public function store(AddCartItemRequest $request): RedirectResponse
    {
        $variant = ProductVariant::query()->findOrFail($request->integer('product_variant_id'));

        $this->cart->add($variant, $request->integer('qty', 1));

        return back();
    }

    public function update(UpdateCartItemRequest $request, ProductVariant $variant): RedirectResponse
    {
        $this->cart->updateQty($variant, $request->integer('qty'));

        return back();
    }

    public function destroy(ProductVariant $variant): RedirectResponse
    {
        $this->cart->remove($variant);

        return back();
    }
}
