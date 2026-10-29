<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { onMounted, onUnmounted } from 'vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';

type TimelineEntry = {
    type: string;
    message: string;
    created_at_display: string;
};

type Attempt = {
    operation: string;
    outcome: string;
    http_status: number | null;
    duration_ms: number;
    created_at_display: string;
};

type OrderDetail = {
    id: string;
    progress_label: string;
    total_display: string;
    subtotal_display: string;
    shipping_display: string;
    destination: string | null;
    correlation_id: string;
    placed_at_display: string;
    should_poll: boolean;
    payment_label: string | null;
    shipment_label: string | null;
    notification_label: string | null;
    payment: {
        provider_reference: string | null;
        attempt_count: number;
        reconciliation_deadline_display: string | null;
    } | null;
    shipment: {
        external_reference: string | null;
        attempt_count: number;
    } | null;
    items: Array<{
        product_name: string;
        quantity: number;
        unit_price_display: string;
        line_total_display: string;
    }>;
    attempts: Attempt[];
    timeline: TimelineEntry[];
};

const props = defineProps<{
    order: OrderDetail;
}>();

let timer: number | undefined;

onMounted(() => {
    timer = window.setInterval(() => {
        if (props.order.should_poll) {
            router.reload({ only: ['order'] });
        }
    }, 3000);
});

onUnmounted(() => {
    if (timer !== undefined) {
        window.clearInterval(timer);
    }
});
</script>

<template>
    <Head :title="`Order ${order.id.slice(0, 8)}`" />

    <div class="flex h-full flex-1 flex-col gap-6 p-4">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <Heading
                :title="`Order ${order.id.slice(0, 8)}`"
                :description="order.progress_label"
            />
            <Button as-child variant="outline">
                <Link href="/orders">All orders</Link>
            </Button>
        </div>

        <p class="text-sm" role="status" aria-live="polite">
            Current progress: {{ order.progress_label }}.
            <span v-if="order.should_poll">This page checks for updates every 3 seconds.</span>
        </p>

        <dl class="grid gap-4 rounded-xl border border-sidebar-border/70 p-4 text-sm sm:grid-cols-2">
            <div>
                <dt class="text-muted-foreground">Total</dt>
                <dd>{{ order.total_display }}</dd>
            </div>
            <div>
                <dt class="text-muted-foreground">Items</dt>
                <dd>{{ order.subtotal_display }}</dd>
            </div>
            <div>
                <dt class="text-muted-foreground">Shipping</dt>
                <dd>{{ order.shipping_display }}</dd>
            </div>
            <div>
                <dt class="text-muted-foreground">Destination</dt>
                <dd>{{ order.destination ?? 'Not set' }}</dd>
            </div>
            <div>
                <dt class="text-muted-foreground">Placed</dt>
                <dd>{{ order.placed_at_display }}</dd>
            </div>
            <div>
                <dt class="text-muted-foreground">Correlation ID</dt>
                <dd class="break-all">{{ order.correlation_id }}</dd>
            </div>
            <div>
                <dt class="text-muted-foreground">Payment</dt>
                <dd>
                    {{ order.payment_label ?? 'Not started' }}
                    <span v-if="order.payment"> ({{ order.payment.attempt_count }} provider attempts)</span>
                </dd>
            </div>
            <div>
                <dt class="text-muted-foreground">Shipment</dt>
                <dd>
                    {{ order.shipment_label ?? 'Not started' }}
                    <span v-if="order.shipment?.external_reference">, reference {{ order.shipment.external_reference }}</span>
                </dd>
            </div>
            <div>
                <dt class="text-muted-foreground">Notification</dt>
                <dd>{{ order.notification_label ?? 'Not started' }}</dd>
            </div>
            <div v-if="order.payment?.reconciliation_deadline_display">
                <dt class="text-muted-foreground">Reconciliation deadline</dt>
                <dd>{{ order.payment.reconciliation_deadline_display }}</dd>
            </div>
        </dl>

        <section class="grid gap-3">
            <h2 class="text-base font-medium">Items</h2>
            <ul class="grid gap-2 text-sm">
                <li v-for="item in order.items" :key="item.product_name">
                    {{ item.quantity }} × {{ item.product_name }} at {{ item.unit_price_display }} = {{ item.line_total_display }}
                </li>
            </ul>
        </section>

        <section class="grid gap-3">
            <h2 class="text-base font-medium">Timeline</h2>
            <ol class="grid gap-3">
                <li
                    v-for="(entry, index) in order.timeline"
                    :key="`${entry.type}-${index}`"
                    class="rounded-xl border border-sidebar-border/70 p-4 text-sm"
                >
                    <p>{{ entry.message }}</p>
                    <p class="mt-1 text-muted-foreground">{{ entry.created_at_display }}</p>
                </li>
            </ol>
        </section>

        <section class="grid gap-3">
            <h2 class="text-base font-medium">Provider attempts</h2>
            <p v-if="order.attempts.length === 0" class="text-sm text-muted-foreground">
                No provider attempts have been recorded.
            </p>
            <ul v-else class="grid gap-2 text-sm">
                <li v-for="(attempt, index) in order.attempts" :key="`${attempt.operation}-${index}`">
                    {{ attempt.created_at_display }}: {{ attempt.operation }} {{ attempt.outcome }}
                    <span v-if="attempt.http_status !== null">HTTP {{ attempt.http_status }}</span>
                    in {{ attempt.duration_ms }} ms
                </li>
            </ul>
        </section>
    </div>
</template>
