<?php

namespace App\Http\Controllers;

use App\Domain\Orders\OrderPresenter;
use App\Domain\Orders\PlaceOrder;
use App\Domain\Orders\SaveDraftOrder;
use App\Http\Requests\StoreDraftOrderRequest;
use App\Http\Requests\StoreOrderRequest;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * JSON API for listing, drafting, and confirming orders.
 */
class OrderController extends Controller
{
    /**
     * Create the order API controller.
     */
    public function __construct(
        private readonly OrderPresenter $presenter,
        private readonly PlaceOrder $placeOrder,
        private readonly SaveDraftOrder $saveDraftOrder,
    ) {}

    /**
     * List the authenticated user's orders.
     */
    public function index(Request $request): JsonResponse
    {
        $orders = Order::query()
            ->where('user_id', $request->user()?->id)
            ->with(['payment', 'shipment', 'notification'])
            ->latest()
            ->get()
            ->map(fn (Order $order): array => $this->presenter->summary($order))
            ->all();

        return response()->json(['data' => $orders]);
    }

    /**
     * Confirm an order. The same key and payload replay the original response.
     */
    public function store(StoreOrderRequest $request): JsonResponse
    {
        $user = $request->user();

        if ($user === null) {
            abort(401);
        }

        /** @var array{quote_id: string, items: list<array{product_id: int|string, quantity: int|string}>} $payload */
        $payload = $request->safe()->only(['quote_id', 'items']);
        $result = $this->placeOrder->place($user, $request->idempotencyKey(), $payload);
        $response = response()->json($result->body, $result->status);

        if ($result->replayed) {
            $response->header('Idempotent-Replayed', 'true');
        }

        return $response;
    }

    /**
     * Save a draft without charging the customer.
     */
    public function storeDraft(StoreDraftOrderRequest $request): JsonResponse
    {
        $user = $request->user();

        if ($user === null) {
            abort(401);
        }

        /** @var list<array{product_id: int|string, quantity: int|string}> $items */
        $items = $request->validated('items');
        $order = $this->saveDraftOrder->save($user, $items);

        return response()->json([
            'order_id' => $order->id,
            'status' => $order->status->value,
            'tracking_url' => url('/orders/'.$order->id),
            'correlation_id' => $order->correlation_id,
        ], 201);
    }

    /**
     * Show one order owned by the authenticated user.
     */
    public function show(Order $order): JsonResponse
    {
        Gate::authorize('view', $order);
        $order->load(['items', 'payment', 'shipment', 'notification', 'timelineEvents', 'integrationAttempts']);

        return response()->json($this->presenter->detail($order));
    }

    /**
     * Show the timeline for one order.
     */
    public function timeline(Order $order): JsonResponse
    {
        Gate::authorize('view', $order);
        $order->load('timelineEvents');

        return response()->json([
            'data' => $this->presenter->timeline($order),
        ]);
    }
}
