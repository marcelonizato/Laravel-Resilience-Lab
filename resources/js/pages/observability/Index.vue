<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { onMounted, onUnmounted, ref } from 'vue';
import Heading from '@/components/Heading.vue';

type Latency = {
    p50: number | null;
    p95: number | null;
    sufficient_samples: boolean;
};

type Summary = {
    generated_at: string | null;
    window_seconds: number;
    minimum_samples: number;
    http: {
        sample_count: number;
        error_count: number;
        latency_ms: Latency;
    };
    provider_calls: {
        sample_count: number;
        error_count: number;
        retry_count: number;
        latency_ms: Latency;
    };
    circuits: {
        available: boolean;
        message: string | null;
        items: Array<{ provider: string; operation: string; state: string | null; failures: number | null }>;
    };
    queues: {
        available: boolean;
        message: string | null;
        items: Array<{
            name: string;
            depth: number | null;
            delayed: number | null;
            reserved: number | null;
            oldest_wait_seconds: number | null;
        }>;
    };
    inbox: {
        pending: number;
        processing: number;
        oldest_age_seconds: number | null;
        oldest_age_display: string | null;
    };
    outbox: {
        pending: number;
        publishing: number;
        oldest_age_seconds: number | null;
        oldest_age_display: string | null;
    };
    unknown_payments: number;
};

const props = defineProps<{
    summary: Summary;
}>();

const summary = ref<Summary>(props.summary);
const loadError = ref('');
let timer: ReturnType<typeof setInterval> | undefined;

function latencyText(latency: Latency, samples: number, minimum: number): string {
    if (!latency.sufficient_samples || latency.p50 === null || latency.p95 === null) {
        return `Not enough samples for percentiles (${samples} of ${minimum}).`;
    }

    return `p50 ${latency.p50} ms, p95 ${latency.p95} ms, from ${samples} samples.`;
}

async function refresh(): Promise<void> {
    const response = await fetch('/api/observability/summary', {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
    });

    if (!response.ok) {
        loadError.value = 'The latest measurements could not be loaded.';

        return;
    }

    loadError.value = '';
    summary.value = await response.json();
}

onMounted(() => {
    timer = setInterval(() => {
        void refresh();
    }, 5000);
});

onUnmounted(() => {
    if (timer !== undefined) {
        clearInterval(timer);
    }
});
</script>

<template>
    <Head title="Observability" />

    <div class="flex h-full flex-1 flex-col gap-6 p-4">
        <Heading
            title="Observability"
            description="These figures come from stored requests, provider attempts, Redis, the inbox, and the outbox. Empty percentiles mean the window does not have enough samples yet."
        />

        <p class="text-sm">
            Generated {{ summary.generated_at }} UTC window of {{ summary.window_seconds }} seconds.
            Percentiles require {{ summary.minimum_samples }} samples.
        </p>
        <p v-if="loadError" class="text-sm" role="status">{{ loadError }}</p>

        <section class="grid gap-4 md:grid-cols-2">
            <article class="rounded-xl border border-sidebar-border/70 p-4 text-sm">
                <h2 class="font-semibold">HTTP requests</h2>
                <p class="mt-2">Samples: {{ summary.http.sample_count }}</p>
                <p>Errors (HTTP 400 and above): {{ summary.http.error_count }}</p>
                <p>{{ latencyText(summary.http.latency_ms, summary.http.sample_count, summary.minimum_samples) }}</p>
            </article>
            <article class="rounded-xl border border-sidebar-border/70 p-4 text-sm">
                <h2 class="font-semibold">Provider calls</h2>
                <p class="mt-2">Samples: {{ summary.provider_calls.sample_count }}</p>
                <p>Errors: {{ summary.provider_calls.error_count }}</p>
                <p>Retries after the first attempt: {{ summary.provider_calls.retry_count }}</p>
                <p>
                    {{
                        latencyText(
                            summary.provider_calls.latency_ms,
                            summary.provider_calls.sample_count,
                            summary.minimum_samples,
                        )
                    }}
                </p>
            </article>
        </section>

        <section class="rounded-xl border border-sidebar-border/70 p-4 text-sm">
            <h2 class="font-semibold">Unknown payments</h2>
            <p class="mt-2">{{ summary.unknown_payments }} payments are waiting for reconciliation or a webhook.</p>
        </section>

        <section class="rounded-xl border border-sidebar-border/70 p-4">
            <h2 class="font-semibold">Circuits</h2>
            <p v-if="!summary.circuits.available" class="mt-2 text-sm">{{ summary.circuits.message }}</p>
            <table v-else class="mt-3 w-full text-left text-sm">
                <caption class="sr-only">Circuit state by provider operation</caption>
                <thead class="text-muted-foreground">
                    <tr>
                        <th scope="col" class="py-2 font-medium">Provider</th>
                        <th scope="col" class="py-2 font-medium">Operation</th>
                        <th scope="col" class="py-2 font-medium">State</th>
                        <th scope="col" class="py-2 font-medium">Consecutive outages</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="circuit in summary.circuits.items" :key="`${circuit.provider}-${circuit.operation}`">
                        <td class="py-2">{{ circuit.provider }}</td>
                        <td class="py-2">{{ circuit.operation }}</td>
                        <td class="py-2">{{ circuit.state }}</td>
                        <td class="py-2">{{ circuit.failures }}</td>
                    </tr>
                </tbody>
            </table>
        </section>

        <section class="rounded-xl border border-sidebar-border/70 p-4">
            <h2 class="font-semibold">Queues</h2>
            <p v-if="!summary.queues.available" class="mt-2 text-sm">{{ summary.queues.message }}</p>
            <table v-else class="mt-3 w-full text-left text-sm">
                <caption class="sr-only">Queue depth and wait time</caption>
                <thead class="text-muted-foreground">
                    <tr>
                        <th scope="col" class="py-2 font-medium">Queue</th>
                        <th scope="col" class="py-2 font-medium">Ready</th>
                        <th scope="col" class="py-2 font-medium">Delayed</th>
                        <th scope="col" class="py-2 font-medium">Reserved</th>
                        <th scope="col" class="py-2 font-medium">Oldest wait</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="queue in summary.queues.items" :key="queue.name">
                        <td class="py-2">{{ queue.name }}</td>
                        <td class="py-2">{{ queue.depth }}</td>
                        <td class="py-2">{{ queue.delayed }}</td>
                        <td class="py-2">{{ queue.reserved }}</td>
                        <td class="py-2">
                            {{ queue.oldest_wait_seconds === null ? 'No waiting job' : `${queue.oldest_wait_seconds} seconds` }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </section>

        <section class="grid gap-4 md:grid-cols-2">
            <article class="rounded-xl border border-sidebar-border/70 p-4 text-sm">
                <h2 class="font-semibold">Inbox</h2>
                <p class="mt-2">Pending: {{ summary.inbox.pending }}</p>
                <p>Processing: {{ summary.inbox.processing }}</p>
                <p>
                    Oldest:
                    {{ summary.inbox.oldest_age_display ?? 'No waiting event' }}
                </p>
            </article>
            <article class="rounded-xl border border-sidebar-border/70 p-4 text-sm">
                <h2 class="font-semibold">Outbox</h2>
                <p class="mt-2">Pending: {{ summary.outbox.pending }}</p>
                <p>Publishing: {{ summary.outbox.publishing }}</p>
                <p>
                    Oldest:
                    {{ summary.outbox.oldest_age_display ?? 'No waiting event' }}
                </p>
            </article>
        </section>
    </div>
</template>
