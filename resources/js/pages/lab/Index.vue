<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { onMounted, onUnmounted, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';

type Scenario = {
    id: string;
    label: string;
    summary: string;
    expected: string;
    kind: string;
};

type ProviderState = {
    name: string;
    mode: string;
    delay_ms: number;
    retry_after_seconds: number;
    fail_remaining: number;
    malformed_kind: string;
};

type Ledger = {
    charges: number;
    shipments: number;
    notifications: number;
    quotes: number;
    webhook_deliveries: {
        pending: number;
        delivered: number;
    };
};

const props = defineProps<{
    scenarios: Scenario[];
}>();

const providers = ref<ProviderState[]>([]);
const reachable = ref(false);
const message = ref('Loading the simulator.');
const ledger = ref<Ledger | null>(null);
const notice = ref('');
const busy = ref(false);
const selected = ref<Record<string, string>>({
    payments: 'normal',
    shipping: 'normal',
    notifications: 'normal',
});
const failCount = ref(2);
const delayMs = ref(5000);
const retryAfter = ref(30);
const malformedKind = ref<'invalid_json' | 'missing_fields'>('invalid_json');
const idempotencyKey = ref('');
const providerReference = ref('');
const amountCents = ref(1000);
const eventId = ref('');

let timer: ReturnType<typeof setInterval> | undefined;

function csrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

function scenarioFor(id: string): Scenario | undefined {
    return props.scenarios.find((scenario) => scenario.id === id);
}

async function load(): Promise<void> {
    const response = await fetch('/api/lab/providers', {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
    });

    if (!response.ok) {
        message.value = 'The failure lab could not be loaded.';
        reachable.value = false;

        return;
    }

    const body = await response.json();
    reachable.value = body.reachable === true;
    message.value = typeof body.message === 'string' ? body.message : 'The simulator state was refreshed.';
    providers.value = Array.isArray(body.providers) ? body.providers : [];
    ledger.value = body.ledger;
}

async function send(url: string, method: string, payload?: Record<string, unknown>): Promise<void> {
    busy.value = true;
    notice.value = '';

    try {
        const response = await fetch(url, {
            method,
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': csrfToken(),
            },
            credentials: 'same-origin',
            body: payload === undefined ? undefined : JSON.stringify(payload),
        });
        const body = await response.json().catch(() => ({}));
        notice.value = typeof body.message === 'string' ? body.message : 'The simulator did not return a message.';
        await load();
    } finally {
        busy.value = false;
    }
}

function apply(provider: string): void {
    const scenario = selected.value[provider] ?? 'normal';
    const definition = scenarioFor(scenario);

    send(`/api/lab/providers/${provider}/scenario`, 'PUT', {
        scenario,
        delay_ms: delayMs.value,
        retry_after_seconds: retryAfter.value,
        fail_count: failCount.value,
        malformed_kind: malformedKind.value,
        event_id: eventId.value === '' ? null : eventId.value,
        idempotency_key: idempotencyKey.value,
        provider_reference: providerReference.value,
        amount_cents: amountCents.value,
        event_type: definition?.id === 'out_of_order_webhook' ? 'payment.succeeded' : 'payment.succeeded',
    });
}

function restore(provider: string): void {
    selected.value[provider] = 'normal';
    send(`/api/lab/providers/${provider}/scenario`, 'PUT', {
        scenario: 'normal',
    });
}

function resetLedger(): void {
    const confirmed = window.confirm(
        'Reset the simulator ledger and return every provider to normal mode? This removes simulated charges, shipments, notifications, quotes, and queued webhooks.',
    );

    if (!confirmed) {
        return;
    }

    send('/api/lab/reset', 'POST');
}

onMounted(() => {
    void load();
    timer = setInterval(() => {
        void load();
    }, 5000);
});

onUnmounted(() => {
    if (timer !== undefined) {
        clearInterval(timer);
    }
});
</script>

<template>
    <Head title="Failure lab" />

    <div class="flex h-full flex-1 flex-col gap-6 p-4">
        <Heading
            title="Failure lab"
            description="Change a simulated provider, then place an order and compare the timeline with the expected outcome. The internal token stays on the server."
        />

        <p class="text-sm" role="status">{{ message }}</p>
        <p v-if="notice" class="text-sm font-medium" role="status">{{ notice }}</p>

        <section
            v-if="ledger"
            class="grid gap-3 rounded-xl border border-sidebar-border/70 p-4 text-sm sm:grid-cols-3"
        >
            <p>Charges: {{ ledger.charges }}</p>
            <p>Shipments: {{ ledger.shipments }}</p>
            <p>Notifications: {{ ledger.notifications }}</p>
            <p>Quotes: {{ ledger.quotes }}</p>
            <p>Webhooks waiting: {{ ledger.webhook_deliveries.pending }}</p>
            <p>Webhooks delivered: {{ ledger.webhook_deliveries.delivered }}</p>
        </section>

        <section class="grid gap-4 rounded-xl border border-sidebar-border/70 p-4 text-sm md:grid-cols-2">
            <label class="flex flex-col gap-1">
                Delay in milliseconds
                <input v-model.number="delayMs" class="rounded-md border px-3 py-2" type="number" min="0" max="120000" />
            </label>
            <label class="flex flex-col gap-1">
                Retry-After in seconds
                <input v-model.number="retryAfter" class="rounded-md border px-3 py-2" type="number" min="1" max="120" />
            </label>
            <label class="flex flex-col gap-1">
                Failures before recovery
                <input v-model.number="failCount" class="rounded-md border px-3 py-2" type="number" min="1" max="20" />
            </label>
            <label class="flex flex-col gap-1">
                Malformed response
                <select v-model="malformedKind" class="rounded-md border px-3 py-2">
                    <option value="invalid_json">Invalid JSON</option>
                    <option value="missing_fields">Missing required fields</option>
                </select>
            </label>
            <label class="flex flex-col gap-1">
                Payment idempotency key
                <input v-model="idempotencyKey" class="rounded-md border px-3 py-2" type="text" maxlength="255" />
            </label>
            <label class="flex flex-col gap-1">
                Provider reference
                <input v-model="providerReference" class="rounded-md border px-3 py-2" type="text" maxlength="255" />
            </label>
            <label class="flex flex-col gap-1">
                Amount in USD cents
                <input v-model.number="amountCents" class="rounded-md border px-3 py-2" type="number" min="0" />
            </label>
            <label class="flex flex-col gap-1">
                Event id
                <input v-model="eventId" class="rounded-md border px-3 py-2" type="text" maxlength="100" />
            </label>
        </section>

        <section v-for="provider in providers" :key="provider.name" class="rounded-xl border border-sidebar-border/70 p-4">
            <h2 class="text-lg font-semibold capitalize">{{ provider.name }}</h2>
            <p class="mt-1 text-sm">
                Active mode: {{ provider.mode }}.
                <span v-if="provider.mode === 'fail_first'"> Remaining failures: {{ provider.fail_remaining }}.</span>
                <span v-if="provider.mode === 'malformed'"> Response shape: {{ provider.malformed_kind }}.</span>
            </p>

            <label class="mt-4 flex flex-col gap-1 text-sm">
                Scenario
                <select v-model="selected[provider.name]" class="max-w-md rounded-md border px-3 py-2">
                    <option v-for="scenario in scenarios" :key="scenario.id" :value="scenario.id">
                        {{ scenario.label }}
                    </option>
                </select>
            </label>

            <div v-if="scenarioFor(selected[provider.name] ?? 'normal')" class="mt-3 max-w-2xl text-sm text-muted-foreground">
                <p>{{ scenarioFor(selected[provider.name] ?? 'normal')?.summary }}</p>
                <p class="mt-2">Expected: {{ scenarioFor(selected[provider.name] ?? 'normal')?.expected }}</p>
            </div>

            <div class="mt-4 flex flex-wrap gap-2">
                <Button type="button" :disabled="busy || !reachable" @click="apply(provider.name)">
                    Apply scenario
                </Button>
                <Button type="button" variant="outline" :disabled="busy || !reachable" @click="restore(provider.name)">
                    Return to normal
                </Button>
            </div>
        </section>

        <div>
            <Button type="button" variant="outline" :disabled="busy || !reachable" @click="resetLedger">
                Reset ledger and return to normal
            </Button>
        </div>
    </div>
</template>
