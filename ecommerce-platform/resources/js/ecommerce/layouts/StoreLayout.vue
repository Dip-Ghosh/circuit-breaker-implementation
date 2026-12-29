<script setup>
import { onMounted, watch } from 'vue';
import { useRoute } from 'vue-router';
import SiteHeader from '../components/SiteHeader.vue';
import CategorySidebar from '../components/CategorySidebar.vue';
import CartDrawer from '../components/CartDrawer.vue';
import ToastStack from '../components/ToastStack.vue';
import AppIcon from '../components/AppIcon.vue';
import { useCatalogStore } from '../stores/catalog';
import { useUiStore } from '../stores/ui';

const catalog = useCatalogStore();
const ui = useUiStore();
const route = useRoute();

onMounted(() => catalog.loadDepartments().catch(() => {}));
watch(() => route.fullPath, () => ui.closeAll());
</script>

<template>
    <div class="min-h-screen bg-[#f5f7f4] text-ink">
        <a href="#main" class="sr-only focus:not-sr-only focus:absolute focus:z-50 focus:m-2 focus:rounded focus:bg-white focus:p-2">Skip to content</a>
        <SiteHeader />

        <div class="mx-auto flex max-w-[1440px]">
            <aside class="sticky top-[96px] hidden h-[calc(100vh-96px)] w-64 shrink-0 overflow-y-auto border-r border-slate-200 bg-white px-3 py-4 lg:block">
                <CategorySidebar />
            </aside>

            <main id="main" class="min-w-0 flex-1 px-4 pt-5 pb-16 lg:px-6">
                <router-view />
            </main>
        </div>

        <footer class="border-t border-slate-200 bg-white">
            <div class="mx-auto grid max-w-[1440px] gap-6 px-4 py-8 text-sm text-slate-600 sm:grid-cols-3 lg:pl-72">
                <div class="flex items-start gap-3"><AppIcon name="truck" class="h-6 w-6 text-brand-600" /><p><strong class="block text-ink">Fast delivery</strong>Most orders arrive within two hours.</p></div>
                <div class="flex items-start gap-3"><AppIcon name="shield" class="h-6 w-6 text-brand-600" /><p><strong class="block text-ink">Safe payments</strong>Cash on delivery, bKash, card or SSLCommerz.</p></div>
                <div class="flex items-start gap-3"><AppIcon name="check" class="h-6 w-6 text-brand-600" /><p><strong class="block text-ink">Easy returns</strong>Not right? We will refund it, no questions asked.</p></div>
            </div>
            <p class="pb-6 text-center text-xs text-slate-400">haat. is a demo shop. Products, brands and prices are invented.</p>
        </footer>

        <!-- Mobile category drawer -->
        <Teleport to="body">
            <Transition enter-from-class="opacity-0" leave-to-class="opacity-0" enter-active-class="transition" leave-active-class="transition">
                <div v-if="ui.sidebarOpen" class="fixed inset-0 z-50 bg-ink/40 lg:hidden" @click="ui.closeAll()" />
            </Transition>
            <Transition enter-from-class="-translate-x-full" leave-to-class="-translate-x-full"
                        enter-active-class="transition duration-200" leave-active-class="transition duration-200">
                <aside v-if="ui.sidebarOpen" class="fixed inset-y-0 left-0 z-50 w-80 max-w-[85vw] overflow-y-auto bg-white p-3 shadow-2xl lg:hidden"
                       role="dialog" aria-modal="true" aria-label="Categories" data-testid="sidebar-drawer">
                    <div class="mb-2 flex items-center justify-between px-2">
                        <span class="text-lg font-bold">Shop by category</span>
                        <button type="button" class="rounded-lg p-2 hover:bg-slate-100" aria-label="Close categories" @click="ui.closeAll()">
                            <AppIcon name="close" class="h-5 w-5" />
                        </button>
                    </div>
                    <CategorySidebar @navigate="ui.closeAll()" />
                </aside>
            </Transition>
        </Teleport>

        <CartDrawer />
        <ToastStack />
    </div>
</template>
