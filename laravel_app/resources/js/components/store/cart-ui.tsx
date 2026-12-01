import { createContext, useContext, useState } from 'react';
import type { ReactNode } from 'react';

/**
 * State buka/tutup cart drawer — bisa dipicu dari header maupun
 * tombol "Tambah ke Keranjang" di halaman mana pun.
 */
const CartUiContext = createContext<{
    open: boolean;
    setOpen: (open: boolean) => void;
    openCart: () => void;
} | null>(null);

export function CartUiProvider({ children }: { children: ReactNode }) {
    const [open, setOpen] = useState(false);

    return (
        <CartUiContext.Provider
            value={{ open, setOpen, openCart: () => setOpen(true) }}
        >
            {children}
        </CartUiContext.Provider>
    );
}

export function useCartUi() {
    const context = useContext(CartUiContext);

    if (!context) {
        throw new Error('useCartUi harus dipakai di dalam CartUiProvider');
    }

    return context;
}
