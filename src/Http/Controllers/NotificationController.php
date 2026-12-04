<?php

declare(strict_types=1);

namespace Digitalku\Modules\Payment\Http\Controllers;

use Digitalku\Modules\Payment\MidtransClient;
use Digitalku\Modules\Payment\Payment;
use Digitalku\Modules\Payment\PaymentException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Midtrans HTTP notification (POST /payment/midtrans/notification): no session,
 * no CSRF, rate limited. 403 for a bad signature; otherwise the status is
 * confirmed through the status API. 200 for handled or unknown orders, 503 when
 * Midtrans could not be asked (Midtrans then retries).
 */
class NotificationController
{
    public function __invoke(Request $request, MidtransClient $midtrans, Payment $payment): JsonResponse
    {
        $payload = $request->isJson() ? $request->json()->all() : $request->all();
        if (! $midtrans->validSignature($payload)) {
            return response()->json(['message' => 'Invalid signature'], 403);
        }
        try {
            $trx = $payment->handleNotification($payload);
        } catch (PaymentException) {
            return response()->json(['message' => 'Status check failed'], 503);
        }

        return response()->json(['message' => $trx !== null ? 'OK' : 'Unknown order']);
    }
}
