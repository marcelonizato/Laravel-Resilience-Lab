<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { dashboard } from '@/routes';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Dashboard',
                href: dashboard(),
            },
        ],
    },
});
</script>

<template>
    <Head title="Dashboard" />

    <div class="flex h-full flex-1 flex-col gap-4 p-4">
        <section class="max-w-2xl rounded-xl border border-sidebar-border/70 p-6">
            <h2 class="text-xl font-semibold tracking-tight">Resilient Orders</h2>
            <p class="mt-2 text-sm text-muted-foreground">
                Place an order to follow payment, shipment, and notification progress.
                Prices are shown in USD. Times are shown in UTC.
            </p>
            <Button as-child class="mt-4">
                <Link href="/orders">View orders</Link>
            </Button>
        </section>
    </div>
</template>
