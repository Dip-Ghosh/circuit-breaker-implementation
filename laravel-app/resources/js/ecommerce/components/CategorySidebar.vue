<script setup>
import { ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useCatalogStore } from '../stores/catalog';
import AppIcon from './AppIcon.vue';
import { departmentIcon } from '../lib/icons';

const emit = defineEmits(['navigate']);

const catalog = useCatalogStore();
const route = useRoute();
const open = ref(null);

// Keep the department of the page we are on expanded.
watch(() => [route.params.slug, catalog.departments.length], () => {
    const found = route.name === 'store.category' ? catalog.findBySlug(route.params.slug) : null;
    if (found) open.value = found.department.slug;
}, { immediate: true });

const toggle = (slug) => {
    open.value = open.value === slug ? null : slug;
};
const isActive = (slug) => route.name === 'store.category' && route.params.slug === slug;
</script>

<template>
    <nav aria-label="Shop by category" data-testid="category-sidebar">
        <router-link :to="{ name: 'store.home' }" class="mb-1 flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-semibold text-ink hover:bg-brand-50"
                     exact-active-class="bg-brand-50 text-brand-700" @click="emit('navigate')">
            <AppIcon name="grid" class="h-5 w-5 text-brand-600" /> All departments
        </router-link>
        <router-link :to="{ name: 'store.deals' }" class="mb-2 flex items-center gap-3 rounded-lg px-3 py-2 text-sm font-semibold text-sale hover:bg-pink-50"
                     active-class="bg-pink-50" @click="emit('navigate')">
            <AppIcon name="bolt" class="h-5 w-5" /> Flash deals
        </router-link>

        <p class="px-3 pt-2 pb-1 text-[11px] font-semibold tracking-wider text-slate-400 uppercase">Categories</p>

        <ul v-if="catalog.departments.length" class="space-y-0.5">
            <li v-for="dept in catalog.departments" :key="dept.id">
                <div class="flex items-center rounded-lg" :class="isActive(dept.slug) ? 'bg-brand-50' : 'hover:bg-slate-50'">
                    <router-link :to="{ name: 'store.category', params: { slug: dept.slug } }"
                                 class="flex flex-1 items-center gap-3 px-3 py-2 text-sm"
                                 :class="isActive(dept.slug) ? 'font-semibold text-brand-700' : 'text-slate-700'"
                                 @click="open = dept.slug; emit('navigate')">
                        <AppIcon :name="departmentIcon(dept.slug)" class="h-5 w-5 shrink-0 text-brand-600" />
                        <span class="flex-1">{{ dept.name }}</span>
                    </router-link>
                    <button v-if="dept.children.length" type="button" class="mr-1 rounded-md p-1.5 text-slate-400 hover:text-ink"
                            :aria-expanded="open === dept.slug" :aria-label="`Show ${dept.name} categories`"
                            @click="toggle(dept.slug)">
                        <AppIcon name="chevron" class="h-4 w-4 transition" :class="{ 'rotate-90': open === dept.slug }" />
                    </button>
                </div>
                <ul v-show="open === dept.slug" class="mt-0.5 mb-1 ml-11 space-y-0.5 border-l border-slate-200 pl-2">
                    <li v-for="child in dept.children" :key="child.id">
                        <router-link :to="{ name: 'store.category', params: { slug: child.slug } }"
                                     class="flex justify-between rounded-md px-2 py-1.5 text-sm"
                                     :class="isActive(child.slug) ? 'bg-brand-50 font-semibold text-brand-700' : 'text-slate-600 hover:text-ink'"
                                     @click="emit('navigate')">
                            <span>{{ child.name }}</span>
                            <span class="text-xs text-slate-400">{{ child.product_count }}</span>
                        </router-link>
                    </li>
                </ul>
            </li>
        </ul>
        <ul v-else class="space-y-2 px-3" aria-hidden="true">
            <li v-for="n in 8" :key="n" class="h-6 animate-pulse rounded bg-slate-100" />
        </ul>
    </nav>
</template>
