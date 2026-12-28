<script setup>
import { useAuthStore } from '../stores/auth';
import { useRouter } from 'vue-router';

const auth = useAuthStore();
const router = useRouter();

const handleLogout = async () => {
    await auth.logout();
    router.push('/store/login');
};
</script>

<template>
    <div class="min-h-screen bg-slate-900 text-slate-100 flex">
        <aside class="w-64 bg-slate-950 border-r border-slate-800 p-5 flex flex-col justify-between shrink-0">
            <div>
                <div class="text-lg font-semibold tracking-tight text-white mb-1">Admin Platform</div>
                <div class="text-xs text-slate-400 mb-6">{{ auth.roles.join(', ') }}</div>

                <nav class="space-y-1 text-sm">
                    <router-link to="/admin" class="block px-3 py-2 rounded-lg hover:bg-slate-800" active-class="bg-indigo-600 text-white">
                        Executive Analytics
                    </router-link>
                    <router-link to="/store" class="block px-3 py-2 rounded-lg text-slate-300 hover:bg-slate-800">
                        Back to Storefront
                    </router-link>
                </nav>
            </div>

            <button @click="handleLogout" class="w-full px-3 py-2 rounded-lg bg-slate-800 hover:bg-slate-700 text-sm text-left">
                Sign Out ({{ auth.user?.name }})
            </button>
        </aside>

        <main class="flex-1 p-8 overflow-y-auto">
            <router-view />
        </main>
    </div>
</template>
