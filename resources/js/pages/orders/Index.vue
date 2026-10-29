<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';

type OrderSummary = {
    id: string;
    progress_label: string;
    total_display: string;
    placed_at_display: string;
};

defineProps<{
    orders: OrderSummary[];
}>();
</script>

<template>
    <Head title="Orders" />

    <div class="flex h-full flex-1 flex-col gap-6 p-4">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <Heading
                title="Orders"
                description="Each order keeps its own payment, shipment, and notification state. Times are shown in UTC."
            />
            <Button as-child>
                <Link href="/orders/create">New order</Link>
            </Button>
        </div>

        <div
            v-if="orders.length === 0"
            class="rounded-xl border border-sidebar-border/70 p-6 text-sm"
        >
            <p class="font-medium">No orders yet</p>
            <p class="mt-2 text-muted-foreground">
                Request a shipping quote, then confirm an order. You can also
                save a draft without a quote. A draft cannot be charged.
            </p>
        </div>

        <div v-else class="overflow-x-auto rounded-xl border border-sidebar-border/70">
            <table class="w-full min-w-[40rem] text-left text-sm">
                <caption class="sr-only">Your orders</caption>
                <thead class="border-b text-muted-foreground">
                    <tr>
                        <th scope="col" class="px-4 py-3 font-medium">Order</th>
                        <th scope="col" class="px-4 py-3 font-medium">Progress</th>
                        <th scope="col" class="px-4 py-3 font-medium">Total</th>
                        <th scope="col" class="px-4 py-3 font-medium">Placed</th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="order in orders"
                        :key="order.id"
                        class="border-b last:border-b-0"
                    >
                        <td class="px-4 py-3">
                            <Link
                                :href="`/orders/${order.id}`"
                                class="font-medium underline-offset-4 hover:underline"
                            >
                                {{ order.id.slice(0, 8) }}
                            </Link>
                        </td>
                        <td class="px-4 py-3">{{ order.progress_label }}</td>
                        <td class="px-4 py-3">{{ order.total_display }}</td>
                        <td class="px-4 py-3">{{ order.placed_at_display }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
