<?php

namespace App\Http\Controllers;

use App\Services\Servers\ServerMonitorCoordinator;
use App\Services\Servers\ServerStatusOverview;
use App\Services\Servers\ServerStatusPayload;
use Illuminate\Http\JsonResponse;

final class ServerMonitorStatusController extends Controller
{
    public function __invoke(
        ServerMonitorCoordinator $coordinator,
        ServerStatusOverview $statuses,
        ServerStatusPayload $payload,
    ): JsonResponse {
        $refresh = $coordinator->refreshIfDue();
        $monitor = $payload->forPublic($statuses->get());

        return $this->response([
            'refreshing' => $refresh['refreshing'],
            'fresh' => ! $coordinator->isDue(),
            'monitor' => $monitor,
        ]);
    }

    public function online(ServerStatusOverview $statuses, ServerStatusPayload $payload): JsonResponse
    {
        $overview = $statuses->get();
        $monitor = $payload->forPublic($overview);
        $online = $monitor['total_online'];

        if (! $monitor['public_online_visible']) {
            return $this->response([], 404);
        }

        if ($monitor['partial'] || $monitor['game_servers'] === []
            || ! is_int($online) || $online < 0 || $online > 2147483647) {
            return $this->response([], 503);
        }

        return $this->response(['online' => $online]);
    }

    /** @param  array<string, mixed>  $payload */
    private function response(array $payload, int $status = 200): JsonResponse
    {
        return response()
            ->json($payload, $status)
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, no-transform')
            ->header('Pragma', 'no-cache');
    }
}
