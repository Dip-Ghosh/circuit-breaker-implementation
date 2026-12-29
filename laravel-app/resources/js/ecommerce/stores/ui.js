import { defineStore } from 'pinia';

let nextToastId = 1;

/** Drawers and toasts shared across the storefront. */
export const useUiStore = defineStore('ui', {
    state: () => ({
        sidebarOpen: false,
        cartOpen: false,
        toasts: [],
    }),

    actions: {
        openSidebar() {
            this.cartOpen = false;
            this.sidebarOpen = true;
        },
        openCart() {
            this.sidebarOpen = false;
            this.cartOpen = true;
        },
        closeAll() {
            this.sidebarOpen = false;
            this.cartOpen = false;
        },
        toast(message, tone = 'info', timeout = 3200) {
            const id = nextToastId++;
            this.toasts.push({ id, message, tone });
            if (timeout) setTimeout(() => this.dismiss(id), timeout);
            return id;
        },
        dismiss(id) {
            this.toasts = this.toasts.filter((t) => t.id !== id);
        },
    },
});
