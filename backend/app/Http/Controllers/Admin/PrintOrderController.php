<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * GET /admin/orders/{order_number}/print — the order as a plain page for the browser's print
 * dialog. Only panel users get here (the panel's Authenticate middleware); OrderPolicy::print
 * keeps it to staff and admin.
 */
class PrintOrderController extends Controller
{
    public function __invoke(Order $order): View
    {
        Gate::authorize('print', $order);

        return view('admin.orders.print', ['order' => $order->load(['items', 'user', 'successfulPayment'])]);
    }
}
