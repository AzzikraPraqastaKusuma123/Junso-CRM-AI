<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\CartService;
use Illuminate\Auth\Events\Login;

/**
 * Saat guest login/daftar, cart session di-merge ke cart DB miliknya —
 * qty dijumlah, dibatasi stok (docs/business-rules.md §2).
 */
class MergeGuestCart
{
    public function __construct(private CartService $cart) {}

    public function handle(Login $event): void
    {
        if ($event->user instanceof User) {
            $this->cart->mergeSessionIntoUser($event->user);
        }
    }
}
