<?php

namespace App\Support;

use App\Models\Order;
use App\Models\Setting;
use App\Support\Contracts\WhatsappGateway;
use Illuminate\Support\Facades\Log;

/**
 * Nota COD: begitu order COD berstatus completed (barang diterima), generate
 * PDF nota (dompdf, pola sama dgn AdminOrderController::printLabelDiy) lalu
 * kirim otomatis ke customer via WA. Dipicu dari OrderObserver supaya satu
 * tempat saja - status completed bisa datang dari webhook Komerce, endpoint
 * customer, atau admin manual.
 */
class CodNotaService
{
    public function sendIfApplicable(Order $order): void
    {
        if ($order->payment_method !== 'COD' || $order->status !== 'completed') {
            return;
        }

        $phone = preg_replace('/[^0-9]/', '', (string) ($order->user?->phone ?? $order->recipient_phone ?? '')) ?? '';
        if ($phone === '') {
            Log::warning('order.cod_nota.no_phone', ['order_code' => $order->code]);

            return;
        }
        if (str_starts_with($phone, '0')) {
            $phone = '62'.substr($phone, 1);
        }

        $url = $this->generatePdf($order);
        if ($url === '') {
            return;
        }

        $caption = "🧾 Nota pesanan *{$order->code}* (COD) - terima kasih sudah belanja di ".
            Setting::get('store_brand', 'Akar Tani Kimia').'!';

        $sent = app(WhatsappGateway::class)->sendDocument($phone, $url, 'nota-'.$order->code.'.pdf', $caption);

        Log::info('order.cod_nota.send', ['order_code' => $order->code, 'phone' => $phone, 'ok' => $sent]);
    }

    /** File disimpan di public/notas/nota-{token}.pdf (token tak bisa ditebak, pola sama QrislyService). */
    protected function generatePdf(Order $order): string
    {
        $order->loadMissing('items');

        $token = substr(hash('sha256', $order->code.'|cod-nota|'.(string) config('app.key')), 0, 24);
        $filename = 'nota-'.$token.'.pdf';
        $dir = public_path('notas');
        if (! is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $path = $dir.DIRECTORY_SEPARATOR.$filename;

        try {
            $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('notas.cod', [
                'brand' => (string) Setting::get('store_brand', 'Akar Tani Kimia'),
                'order' => $order,
                'items' => $order->items,
            ])->setPaper('a5');

            file_put_contents($path, $pdf->output());
        } catch (\Throwable $e) {
            Log::error('order.cod_nota.pdf_exception', ['order_code' => $order->code, 'error' => $e->getMessage()]);

            return '';
        }

        return rtrim((string) config('app.url'), '/').'/notas/'.$filename;
    }
}
