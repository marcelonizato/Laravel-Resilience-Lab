<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type ProductRow = {
    id: number;
    name: string;
    price_display: string;
};

type Quote = {
    quote_id: string;
    amount_display: string;
    expires_at_display: string;
    city: string;
    country_code: string;
    reused: boolean;
    age_display: string;
};

const props = defineProps<{
    products: ProductRow[];
}>();

const quantities = ref<Record<number, number>>(
    Object.fromEntries(props.products.map((product) => [product.id, 0])),
);
const city = ref('Lisbon');
const countryCode = ref('PT');
const quote = ref<Quote | null>(null);
const message = ref('');
const busy = ref(false);
const idempotencyKey = ref<string | null>(null);
const payloadSignature = ref('');

const selectedItems = computed(() =>
    props.products
        .filter((product) => (quantities.value[product.id] ?? 0) > 0)
        .map((product) => ({
            product_id: product.id,
            quantity: quantities.value[product.id],
        })),
);

function csrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

function signature(): string {
    return JSON.stringify({
        quote_id: quote.value?.quote_id ?? null,
        items: selectedItems.value,
    });
}

function currentIdempotencyKey(): string {
    const nextSignature = signature();

    if (idempotencyKey.value === null || payloadSignature.value !== nextSignature) {
        payloadSignature.value = nextSignature;
        idempotencyKey.value = crypto.randomUUID();
    }

    return idempotencyKey.value;
}

async function readError(response: Response): Promise<string> {
    const body = (await response.json().catch(() => ({}))) as {
        message?: string;
        errors?: Record<string, string[]>;
    };
    const firstFieldError = Object.values(body.errors ?? {}).flat()[0];

    return firstFieldError || body.message || 'The request could not be completed.';
}

async function requestQuote(): Promise<void> {
    message.value = '';
    busy.value = true;
    quote.value = null;

    try {
        const response = await fetch('/api/shipping/quotes', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': csrfToken(),
            },
            body: JSON.stringify({
                city: city.value,
                country_code: countryCode.value,
            }),
        });

        if (!response.ok) {
            message.value = await readError(response);

            return;
        }

        quote.value = (await response.json()) as Quote;
    } finally {
        busy.value = false;
    }
}

async function saveDraft(): Promise<void> {
    message.value = '';
    busy.value = true;

    try {
        const response = await fetch('/api/orders/drafts', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': csrfToken(),
            },
            body: JSON.stringify({ items: selectedItems.value }),
        });

        if (!response.ok) {
            message.value = await readError(response);

            return;
        }

        const body = (await response.json()) as { tracking_url: string };
        router.visit(body.tracking_url);
    } finally {
        busy.value = false;
    }
}

async function confirmOrder(): Promise<void> {
    if (quote.value === null) {
        message.value = 'Request a shipping quote before confirming the order.';

        return;
    }

    message.value = '';
    busy.value = true;

    try {
        const response = await fetch('/api/orders', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': csrfToken(),
                'Idempotency-Key': currentIdempotencyKey(),
            },
            body: JSON.stringify({
                quote_id: quote.value.quote_id,
                items: selectedItems.value,
            }),
        });

        if (!response.ok) {
            message.value = await readError(response);

            return;
        }

        const body = (await response.json()) as { tracking_url: string };
        router.visit(body.tracking_url);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Head title="New order" />

    <div class="flex h-full flex-1 flex-col gap-6 p-4">
        <Heading
            title="New order"
            description="Prices are USD cents. A quote is required before confirmation. Saving a draft does not charge a payment."
        />

        <form class="grid max-w-3xl gap-8" @submit.prevent="confirmOrder">
            <fieldset class="grid gap-4">
                <legend class="text-base font-medium">Products</legend>
                <div
                    v-for="product in products"
                    :key="product.id"
                    class="grid gap-2 sm:grid-cols-[1fr_8rem] sm:items-end"
                >
                    <Label :for="`quantity-${product.id}`">
                        {{ product.name }}
                        <span class="block text-sm font-normal text-muted-foreground">{{ product.price_display }} each</span>
                    </Label>
                    <Input
                        :id="`quantity-${product.id}`"
                        v-model.number="quantities[product.id]"
                        type="number"
                        min="0"
                        max="20"
                        inputmode="numeric"
                    />
                </div>
            </fieldset>

            <fieldset class="grid gap-4 sm:grid-cols-2">
                <legend class="text-base font-medium sm:col-span-2">Destination</legend>
                <div class="grid gap-2">
                    <Label for="city">City</Label>
                    <Input id="city" v-model="city" maxlength="80" autocomplete="address-level2" />
                </div>
                <div class="grid gap-2">
                    <Label for="country-code">Country code</Label>
                    <Input
                        id="country-code"
                        v-model="countryCode"
                        maxlength="2"
                        autocapitalize="characters"
                        autocomplete="country"
                        placeholder="PT"
                    />
                    <p class="text-sm text-muted-foreground">Two letters, such as US or PT.</p>
                </div>
            </fieldset>

            <div class="flex flex-wrap gap-3">
                <Button type="button" variant="secondary" :disabled="busy" @click="requestQuote">
                    Request shipping quote
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    :disabled="busy || selectedItems.length === 0"
                    @click="saveDraft"
                >
                    Save draft
                </Button>
                <Button type="submit" :disabled="busy || quote === null || selectedItems.length === 0">
                    Confirm order
                </Button>
            </div>

            <p v-if="quote" class="rounded-xl border border-sidebar-border/70 p-4 text-sm" role="status">
                Shipping quote {{ quote.amount_display }} to {{ quote.city }}, {{ quote.country_code }}.
                Valid until {{ quote.expires_at_display }}.
                <span v-if="quote.reused">
                    This quote was received {{ quote.age_display }} ago. A new quote could not be retrieved.
                </span>
            </p>

            <p v-if="message" class="text-sm text-destructive" role="alert">
                {{ message }}
            </p>
        </form>
    </div>
</template>
