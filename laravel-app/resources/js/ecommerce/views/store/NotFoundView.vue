<template>
    <div class="card mx-auto mt-10 max-w-md p-10 text-center">
        <p class="text-5xl font-extrabold text-brand-600">404</p>
        <h1 class="mt-2 text-xl font-bold">This aisle doesn't exist</h1>
        <router-link :to="{ name: 'store.home' }" class="btn btn-primary mt-5">Back to the shop</router-link>
    </div>
</template>
