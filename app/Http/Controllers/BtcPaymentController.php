<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\Payment;
use App\Models\User;
use App\Services\AdminDashboardSnapshotService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Spatie\Permission\Models\Role;

class BtcPaymentController extends BasePageController
{
    public function btcPayCallback(Request $request): Response
    {
        $secret = config('nntmux.btcpay_webhook_secret');
        if (! is_string($secret) || trim($secret) === '') {
            Log::channel('btc_payment')->error('BTCPay webhook secret is not configured.');

            return response('Not Found', 404);
        }

        $body = $request->getContent();
        $signature = 'sha256='.hash_hmac('sha256', $body, $secret);
        if (! hash_equals($signature, (string) $request->header('btcpay-sig'))) {
            Log::channel('btc_payment')->warning('BTCPay webhook signature rejected.');

            return response('Not Found', 404);
        }

        // Only use the signed body. Webhook failures must never redirect with flashed input.
        $payload = json_decode($body, true);
        if (! is_array($payload) || ! is_string($payload['type'] ?? null) || trim($payload['type']) === '') {
            return response('Invalid event', 400);
        }

        if (! in_array($payload['type'], ['InvoicePaymentSettled', 'InvoiceSettled'], true)) {
            return response('OK', 200);
        }

        $identifier = 'required|string|max:255';
        $rules = ['invoiceId' => $identifier];
        if ($payload['type'] === 'InvoicePaymentSettled') {
            $rules += [
                'webhookId' => $identifier,
                'paymentMethodId' => $identifier,
                'metadata.buyerEmail' => 'required|string|email|max:255',
                'metadata.itemDesc' => $identifier,
                'metadata.orderId' => $identifier,
                'metadata.invoice_amount' => 'required|numeric|gt:0',
                'payment.id' => $identifier,
                'payment.status' => 'required|string|in:'.Payment::PAYMENT_STATUS_SETTLED,
                'payment.value' => 'required|numeric|gt:0',
            ];
        }

        if (Validator::make($payload, $rules)->fails()) {
            return response('Invalid event', 400);
        }

        if ($payload['type'] === 'InvoicePaymentSettled') {
            return $this->recordPayment($payload);
        }

        return DB::transaction(fn (): Response => $this->settleInvoice($payload['invoiceId']), 3);
    }

    /** @param array<string, mixed> $payload */
    private function recordPayment(array $payload): Response
    {
        if (Payment::query()->where('invoice_id', $payload['invoiceId'])->exists()) {
            return response('OK', 200);
        }

        $metadata = $payload['metadata'];
        $user = User::query()->where('email', $metadata['buyerEmail'])->first();
        if (! $user) {
            return response('Not Found', 404);
        }

        // The unique invoice index also protects simultaneous first deliveries.
        $payment = Payment::query()->createOrFirst(['invoice_id' => $payload['invoiceId']], [
            'email' => $metadata['buyerEmail'],
            'username' => $user->username,
            'item_description' => $metadata['itemDesc'],
            'order_id' => $metadata['orderId'],
            'payment_id' => $payload['payment']['id'],
            'payment_status' => $payload['payment']['status'],
            'invoice_amount' => $metadata['invoice_amount'],
            'payment_method' => $payload['paymentMethodId'],
            'payment_value' => $payload['payment']['value'],
            'webhook_id' => $payload['webhookId'],
        ]);

        if ($payment->wasRecentlyCreated) {
            Cache::forget(AdminDashboardSnapshotService::CACHE_KEY);
        }

        return response('OK', 200);
    }

    private function settleInvoice(string $invoiceId): Response
    {
        $payment = Payment::query()->where('invoice_id', $invoiceId)->lockForUpdate()->first();
        if (! $payment || $payment->payment_status !== Payment::PAYMENT_STATUS_SETTLED) {
            return response('Not Found', 404);
        }
        if ($payment->invoice_status === Payment::INVOICE_STATUS_SETTLED) {
            return response('OK', 200);
        }
        if (! in_array($payment->invoice_status, [null, Payment::INVOICE_STATUS_PENDING], true)) {
            return response('Not Found', 404);
        }

        // Serialize distinct purchases for the same user as well as retries of this invoice.
        $user = User::query()->where('email', $payment->email)->lockForUpdate()->first();
        if (! $user && str_ends_with($payment->email, '@pm.me')) {
            $local = substr($payment->email, 0, -6);
            foreach (['@proton.me', '@protonmail.com'] as $domain) {
                $user = User::query()->where('email', $local.$domain)->lockForUpdate()->first();
                if ($user) {
                    break;
                }
            }
        }
        if (! $user) {
            return response('Not Found', 404);
        }

        $roleName = $payment->item_description;
        $addYears = null;
        if (preg_match('/(?P<role>\w+(\s\+\+)?)[\s]+(?P<addYears>\d+)/i', $roleName, $matches)) {
            $roleName = $matches['role'];
            $addYears = (int) $matches['addYears'];
        }

        $role = $this->purchasableRole($roleName);
        if ($role === null) {
            Log::channel('btc_payment')->warning('Unpurchasable BTCPay role.', ['payment_id' => $payment->id]);

            return response('Not Found', 404);
        }

        if (! User::updateUserRole($user->id, $role->id, addYears: $addYears)
            || ! $payment->update(['invoice_status' => Payment::INVOICE_STATUS_SETTLED])) {
            throw new RuntimeException('BTCPay settlement could not be saved.');
        }

        DB::afterCommit(static function () use ($payment): void {
            Cache::forget(AdminDashboardSnapshotService::CACHE_KEY);
            Log::channel('btc_payment')->info('BTCPay invoice settled.', ['payment_id' => $payment->id]);
        });

        return response('OK', 200);
    }

    /**
     * Only an existing role without staff or disabled status can be bought.
     */
    private function purchasableRole(string $roleName): ?Role
    {
        $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->first();
        if ($role === null) {
            return null;
        }

        foreach ([UserRole::ADMIN, UserRole::MODERATOR, UserRole::DISABLED] as $blockedRole) {
            if (strcasecmp((string) $role->name, $blockedRole->label()) === 0) {
                return null;
            }
        }

        return $role;
    }
}
