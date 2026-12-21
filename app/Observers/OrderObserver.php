<?php

namespace App\Observers;

use App\Models\Order;
use App\Support\CodNotaService;

class OrderObserver
{
    /**
     * Satu titik pemicu nota COD terlepas dari jalur mana yang menandai order
     * completed (webhook Komerce / endpoint customer / admin manual).
     */
    public function updated(Order $order): void
    {
        if (! $order->wasChanged('status') || $order->status !== 'completed') {
            return;
        }

        app(CodNotaService::class)->sendIfApplicable($order);
    }
}
