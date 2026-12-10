<?php

namespace KaevCMS\Modules\Donations\Services;

use InvalidArgumentException;
use RuntimeException;

/** Preserve each unconfirmed reversal independently; never release another refund's hold. */
final class AntilopayReversalEvidence
{
    public function __construct(private readonly AntilopayInvoiceApi $api) {}

    /** @return list<string> */
    public static function holds(?string $encoded, string $state): array
    {
        if ($encoded === null) {
            // Previous attempts did not persist the identity of a reversal.
            return $state === 'reversal_pending' ? ['legacy'] : [];
        }
        $holds = json_decode($encoded, true, 8, JSON_THROW_ON_ERROR);
        if (! is_array($holds) || ! array_is_list($holds) || count($holds) > 102) {
            throw new RuntimeException('Invalid stored Antilopay reversal evidence.');
        }
        foreach ($holds as $hold) {
            if (! is_string($hold) || (! in_array($hold, ['legacy', 'payment'], true)
                && (! str_starts_with($hold, 'refund:') || ! AntilopayInvoiceApi::validId(substr($hold, 7))))) {
                throw new RuntimeException('Invalid stored Antilopay reversal identity.');
            }
        }

        return array_values(array_unique($holds));
    }

    /** @param list<string> $holds
     * @return list<string>
     */
    public static function add(array $holds, string $key): array
    {
        $holds = array_values(array_unique([...$holds, $key]));
        if (count($holds) > 102) {
            throw new RuntimeException('Too many unresolved Antilopay reversals.');
        }
        sort($holds, SORT_STRING);

        return $holds;
    }

    /** @param array<string,mixed> $event
     * @return array{id:string,paymentId:string,status:string,amountMinor:int}
     */
    public function notification(array $event): array
    {
        $id = $event['refund_id'] ?? null;
        $paymentId = $event['payment_id'] ?? null;
        $status = $event['status'] ?? null;
        if (! is_string($id) || ! AntilopayInvoiceApi::validId($id)
            || ! is_string($paymentId) || ! AntilopayInvoiceApi::validId($paymentId)
            || ! is_string($status) || ! in_array($status, ['COMPLETE', 'FAIL'], true)) {
            throw new InvalidArgumentException('Invalid Antilopay refund notification.');
        }
        try {
            $minor = $this->api->parseMinor($event['amount'] ?? null);
        } catch (RuntimeException) {
            throw new InvalidArgumentException('Invalid Antilopay refund amount.');
        }
        if ($minor < 1) {
            throw new InvalidArgumentException('Invalid Antilopay refund amount.');
        }

        return ['id' => $id, 'paymentId' => $paymentId, 'status' => $status, 'amountMinor' => $minor];
    }

    /**
     * @param  array{id:string,status:string,reversal:string,refundsChecked:bool,refunds:array<string,array{id:string,status:string,amountMinor:int}>}  $remote
     * @param  list<string>  $holds
     * @param  array<string,string>  $credentials
     * @param  array{id:string,paymentId:string,status:string,amountMinor:int}|null  $notice
     * @return array{reversal:string,holds:list<string>}
     */
    public function resolve(array $remote, array $holds, array $credentials, ?array $notice = null): array
    {
        foreach ($remote['refunds'] as $key => $refund) {
            if (in_array($refund['status'], ['PENDING', 'WAIT_ANSWER'], true)) {
                $holds = self::add($holds, $key);
            }
        }
        $inbox = app(AntilopayRefundInbox::class);
        $inbox->reconcile($remote, $credentials, $notice['id'] ?? null);
        $inboxState = $inbox->state($credentials['project_id'], $remote['id']);
        $holds = array_values(array_diff($holds, $inbox->failedHolds($credentials['project_id'], $remote['id'])));
        if ($remote['reversal'] === 'confirmed' || $inboxState === 'confirmed') {
            return ['reversal' => 'confirmed', 'holds' => $holds];
        }
        // A missing list is not proof of failure. Bound extra HTTP calls per
        // reconciliation and retain every unchecked hold.
        if ($remote['status'] === 'SUCCESS') {
            $remaining = [];
            $checks = 0;
            foreach ($holds as $key) {
                $refund = $remote['refunds'][$key] ?? null;
                // Old holds may have only a refund ID. The independently
                // authenticated lookup must bind it to this same payment.
                // Legacy and payment-level holds have no refund ID to check.
                if (str_starts_with($key, 'refund:') && ($refund === null || $refund['status'] === 'FAIL')
                    && ! $inbox->hasNotice($credentials['project_id'], $remote['id'], substr($key, 7)) && $checks++ < 3) {
                    try {
                        $status = $this->api->lookupRefund($credentials, $remote['id'], substr($key, 7), $refund['amountMinor'] ?? null);
                        if ($status === 'FAIL') {
                            continue;
                        }
                        if ($status === 'COMPLETE' && $refund === null) {
                            // The payment identity was independently checked.
                            // Missing list entries are not contrary evidence.
                            return ['reversal' => 'confirmed', 'holds' => $holds];
                        }
                    } catch (RuntimeException) {
                        // Retain the hold when the provider cannot verify it.
                    }
                }
                $remaining[] = $key;
            }
            $holds = $remaining;
        }

        return ['reversal' => $holds === [] && $inboxState === 'none' ? $remote['reversal'] : 'pending', 'holds' => $holds];
    }
}
