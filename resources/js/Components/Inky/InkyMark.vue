<script setup lang="ts">
// Inky's mark: the InvoiceInk ink drop (see AppLogo.vue) with a sparkle where
// the logo has its nib, and a second, small one flying off. It takes its
// colour from the surrounding text, so it is brand violet wherever it sits in
// `text-primary`. The sparkle inside the drop is white; set --inky-spark to
// the background behind the mark when the drop itself is white.
</script>

<template>
    <svg
        xmlns="http://www.w3.org/2000/svg"
        viewBox="0 0 24 24"
        fill="none"
        aria-hidden="true"
        focusable="false"
    >
        <path
            d="M11 2.4C11 2.4 4 10.7 4 15.3a7 7 0 0014 0C18 10.7 11 2.4 11 2.4z"
            fill="currentColor"
        />
        <path
            d="M11 10.9l1.05 2.65 2.65 1.05-2.65 1.05L11 18.3l-1.05-2.65L7.3 14.6l2.65-1.05L11 10.9z"
            style="fill: var(--inky-spark, #ffffff)"
            opacity="0.92"
        />
        <path
            d="M19.4 3.2l.6 1.5 1.5.6-1.5.6-.6 1.5-.6-1.5-1.5-.6 1.5-.6.6-1.5z"
            fill="currentColor"
        />
    </svg>
</template>
