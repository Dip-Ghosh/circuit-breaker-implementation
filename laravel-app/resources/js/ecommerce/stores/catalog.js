import { defineStore } from 'pinia';
import api from '../api';

/** Department tree for the sidebar, loaded once per visit. */
export const useCatalogStore = defineStore('catalog', {
    state: () => ({
        departments: [],
        loaded: false,
        loading: null,
    }),

    getters: {
        /** Department or category by slug, with its parent department. */
        findBySlug: (state) => (slug) => {
            for (const dept of state.departments) {
                if (dept.slug === slug) return { category: dept, department: dept };
                const child = dept.children.find((c) => c.slug === slug);
                if (child) return { category: child, department: dept };
            }
            return null;
        },
    },

    actions: {
        async loadDepartments() {
            if (this.loaded) return this.departments;
            this.loading ??= api.get('/catalog/categories')
                .then(({ data }) => {
                    this.departments = data.data;
                    this.loaded = true;
                    return this.departments;
                })
                .finally(() => {
                    this.loading = null;
                });
            return this.loading;
        },
    },
});
