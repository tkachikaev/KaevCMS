<?php

namespace App\Http\Controllers\Payments;

use App\Support\Payments\DonationsTrustedAutoload;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use JsonException;
use KaevCMS\Modules\Donations\Data\ProviderCallback;
use KaevCMS\Modules\Donations\Services\LavaPaymentVerification;
use LogicException;
use Throwable;

/** Core-owned URL remains available when the Donations UI is disabled. */
final class LavaNotificationController
{
    public function __invoke(Request $request): Response
    {
        if (config('donation-payments.callbacks_enabled') !== true) {
            return response('Unavailable', 503);
        }
        if (! $request->isSecure() && ! app()->environment('testing')) {
            return response('HTTPS required', 403);
        }
        if ((int) $request->server('CONTENT_LENGTH', 0) > 16384 || strlen($request->getContent()) > 16384) {
            return response('Payload too large', 413);
        }
        if (strtolower(trim(explode(';', (string) $request->header('Content-Type'), 2)[0])) !== 'application/json') {
            return response('JSON required', 415);
        }
        $signatures = $request->headers->all('signature');
        if (count($signatures) !== 1) {
            return response('Invalid notification', 400);
        }
        try {
            DonationsTrustedAutoload::register();
            app(LavaPaymentVerification::class)->receive(new ProviderCallback(
                $request->getContent(), ['signature' => $signatures[0]],
                (string) $request->server('QUERY_STRING', ''),
            ));

            return response('OK', 200);
        } catch (JsonException|LogicException) {
            return response('Invalid notification', 400);
        } catch (Throwable) {
            // Never acknowledge temporary API, SQL, schema or audit failures.
            return response('Unavailable', 503);
        }
    }
}
