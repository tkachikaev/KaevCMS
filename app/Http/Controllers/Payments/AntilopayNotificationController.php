<?php

namespace App\Http\Controllers\Payments;

use App\Support\Payments\DonationsTrustedAutoload;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use KaevCMS\Modules\Donations\Data\ProviderCallback;
use KaevCMS\Modules\Donations\Services\AntilopayVerification;
use LogicException;
use Throwable;

/** Core-owned callback remains available independently of Donations UI visibility. */
final class AntilopayNotificationController
{
    public function __invoke(Request $request): Response
    {
        if (config('donation-payments.callbacks_enabled') !== true) {
            return response('Unavailable', 503);
        }
        if (! $request->isSecure() && ! app()->environment('testing')) {
            return response('HTTPS required', 403);
        }
        $body = $request->getContent();
        if ((int) $request->server('CONTENT_LENGTH', 0) > 32768 || strlen($body) > 32768) {
            return response('Payload too large', 413);
        }
        if (strtolower(trim(explode(';', (string) $request->header('Content-Type'), 2)[0])) !== 'application/json') {
            return response('JSON required', 415);
        }

        $signatures = $request->headers->all('x-apay-callback');
        if (count($signatures) !== 1 || strlen($signatures[0]) > 1024) {
            return response('Invalid notification signature', 400);
        }

        try {
            DonationsTrustedAutoload::register();
            app(AntilopayVerification::class)->receive(new ProviderCallback(
                $body, ['x-apay-callback' => $signatures[0]], (string) $request->server('QUERY_STRING', ''),
            ));

            return response('OK', 200)->header('Content-Type', 'text/plain; charset=UTF-8');
        } catch (LogicException) {
            return response('Invalid notification', 400);
        } catch (Throwable) {
            return response('Unavailable', 503);
        }
    }
}
