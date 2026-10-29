<?php

namespace App\Http\Controllers;

use App\Domain\Orders\OrderPresenter;
use App\Models\Order;
use App\Models\Product;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Renders the order screens.
 */
class OrderPageController extends Controller
{
    /**
     * Create the page controller.
     */
    public function __construct(private readonly OrderPresenter $presenter) {}

    /**
     * List the authenticated user's orders.
     */
    public function index(Request $request): Response
    {
        $orders = Order::query()
            ->where('user_id', $request->user()?->id)
            ->with(['payment', 'shipment', 'notification'])
            ->latest()
            ->get()
            ->map(fn (Order $order): array => $this->presenter->summary($order))
            ->all();

        return Inertia::render('orders/Index', [
            'orders' => $orders,
        ]);
    }

    /**
     * Show the form used to quote, save, and confirm an order.
     */
    public function create(): Response
    {
        $products = Product::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'price_cents', 'currency'])
            ->map(fn (Product $product): array => [
                'id' => $product->id,
                'name' => $product->name,
                'price_cents' => $product->price_cents,
                'currency' => $product->currency,
                'price_display' => Money::format($product->price_cents, $product->currency),
            ])
            ->all();

        return Inertia::render('orders/Create', [
            'products' => $products,
        ]);
    }

    /**
     * Show one order, including its timeline and unknown-result state.
     */
    public function show(Order $order): Response
    {
        Gate::authorize('view', $order);

        $order->load(['items', 'payment', 'shipment', 'notification', 'timelineEvents', 'integrationAttempts']);

        return Inertia::render('orders/Show', [
            'order' => $this->presenter->detail($order),
        ]);
    }
}
