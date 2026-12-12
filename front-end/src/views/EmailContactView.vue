<script setup lang="ts">
import NavbarHome from '@/components/home/NavbarHome.vue'
import FooterHome from '@/components/home/FooterHome.vue'
import EmailContactPanel from '@/components/customer/EmailContactPanel.vue'
</script>

<template>
    <NavbarHome />
    <main class="email-contact-page"><EmailContactPanel /></main>
    <FooterHome />
</template>

<style scoped>
.email-contact-page { min-height: 60vh; padding: calc(var(--navbar-height, 72px) + 40px) 20px 56px; background: var(--color-cream); }
</style>
