<?php

declare(strict_types=1);

namespace Digitalku\Modules\Payment\Http\Controllers;

use Digitalku\Modules\Payment\Models\Transaction;
use Digitalku\Modules\Payment\Payment;
use Digitalku\Modules\Payment\PaymentException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PaymentController
{
    /** POST /payment/start {type, id}: start or continue paying, then off to the Midtrans payment page. */
    public function start(Request $request, Payment $payment): Response
    {
        $data = $request->validate([
            'type' => ['required', 'string', 'max:60'],
            'id' => ['required', 'string', 'max:64'],
        ]);
        try {
            $trx = $payment->start((string) $data['type'], (string) $data['id'], $request->user());
        } catch (PaymentException $e) {
            abort_if($e->refused, 403, $e->getMessage());

            return back()->with('dk.toast', ['message' => $e->getMessage(), 'type' => 'danger'])->with('payment.error', $e->getMessage());
        }

        return redirect()->away((string) $trx->redirect_url);
    }

    /**
     * GET /payment/return?order_id=…: Midtrans sends the payer back here. The status
     * is checked right away (the notification may be late), then on to the app's
     * return URL. Only stored URLs are used: no open redirect.
     */
    public function return(Request $request, Payment $payment): RedirectResponse
    {
        $orderId = $request->query('order_id');
        $trx = is_string($orderId) && $orderId !== '' ? Transaction::query()->where('order_id', $orderId)->first() : null;
        if ($trx === null) {
            return redirect()->to(url('/'));
        }
        if (! $trx->isPaid() && ! $trx->isRefunded()) {
            try {
                $trx = $payment->check($trx, 'return');
            } catch (PaymentException) {
                // already reported; the notification or payment:check-pending will catch up
            }
        }
        $message = __('payment::payment.return.'.($trx->isPaid() ? 'paid' : ($trx->isPending() ? 'pending' : 'failed')));

        return redirect()->to($trx->return_url ?: url('/'))
            ->with('dk.toast', ['message' => $message, 'type' => $trx->isPaid() ? 'success' : ($trx->isPending() ? 'info' : 'danger')])
            ->with('payment.status', $trx->status)->with('payment.order_id', $trx->order_id);
    }
}
