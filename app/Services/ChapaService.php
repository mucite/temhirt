<?php

namespace App\Services;

use App\Jobs\DeliverDueSms;
use App\Mail\PaymentReceived;
use App\Models\School;
use App\Models\Subscription;
use App\Models\User;
use App\Support\EthiopianPhone;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Chapa client + checkout flow. Real API only — drop your test or live
 * key into CHAPA_SECRET_KEY and the full flow runs against Chapa.
 *
 *   - initialize($schoolId, $userId, $plan, $appBaseUrl) → checkout URL
 *   - activate($txRef, $providerRef)                      → mark paid + extend period
 *   - fail($txRef, $reason)                                → mark failed
 *   - verifyWebhookSignature($rawBody, $header)            → bool
 *   - verifyTransaction($txRef)                            → re-check with Chapa
 */
final class ChapaService
{
    private const API_BASE = 'https://api.chapa.co/v1';

    /**
     * Plans Chapa can charge for. Prices come from .env (services.billing.*)
     * so the published amount can be updated everywhere — Chapa checkout,
     * landing page, settings/billing, legal terms, SEO meta — without a
     * code change. See `.env.example` for the keys.
     *
     * `cadenceMonths > 0` is a recurring subscription — paying extends
     * `schools.current_period_end` by BILLING_PERIOD_DAYS. `cadenceMonths === 0`
     * is a one-time SMS top-up — paying credits `schools.sms_topup_balance`
     * by `smsCredits` and does NOT touch the subscription period.
     *
     * @return array<string, array{name:string, price:int, cadenceMonths:int, smsCredits?:int}>
     */
    public static function plans(): array
    {
        return [
            'school' => [
                'name' => 'School Pass',
                'price' => (int) config('services.billing.school_price_etb', 19900),
                'cadenceMonths' => 3,
            ],
            // Sold as 1,000 messages because that is the unit a principal
            // thinks in; credited as segments because that is what the
            // gateway bills and what sms_topup_balance is denominated in.
            // 1,000 messages × 2 segments = 793.50 ETB of gateway cost
            // against a 1,750 price, i.e. ~55% margin. A school that
            // spends the bundle on very long announcements gets fewer
            // than 1,000 messages out of it — correct, since it costs us
            // the same either way, and why the copy says "up to".
            'topup_1k' => [
                'name' => 'SMS Top-up · 1,000',
                'price' => (int) config('services.billing.topup_1k_price_etb', 1750),
                'cadenceMonths' => 0,
                'smsCredits' => 2000,
            ],
        ];
    }

    public const BILLING_PERIOD_DAYS = 90;

    /**
     * How long we treat a Chapa checkout URL as resumable. Chapa's hosted
     * checkout link is valid for roughly an hour after initialize; we keep
     * a small safety margin so we never hand a teacher a link that 404s.
     */
    public const CHECKOUT_TTL_MINUTES = 50;

    /**
     * Public hosted receipt page. Chapa exposes no API or PDF — this is
     * the canonical URL principals (and the tax inspector) view, keyed
     * on Chapa's own reference ID captured into subscriptions.provider_ref
     * by verifyTransaction().
     * https://developer.chapa.co/integrations/chapa-receipt
     */
    public const RECEIPT_URL_BASE = 'https://chapa.link/payment-receipt/';

    /**
     * Sample receipt link Chapa publishes in their docs. Sandbox refs are
     * not served by chapa.link/payment-receipt — they 404. In sandbox mode
     * we hand back this sample so the demo flow ends on a real-looking
     * receipt that actually loads. The principal sees what their live
     * receipt will look like; the test transaction's data is irrelevant.
     */
    public const RECEIPT_SAMPLE_URL = 'https://chapa.link/payment-receipt/APQ1kcaiCZi2';

    /**
     * Build the public receipt URL for a successful transaction, or null
     * when the row has no Chapa reference. Callers decide whether to
     * render the link instead of displaying "null".
     */
    public static function receiptUrlFor(?string $providerRef, bool $isSandbox = false): ?string
    {
        if ($providerRef === null || $providerRef === '') {
            return null;
        }
        if ($isSandbox) {
            return self::RECEIPT_SAMPLE_URL;
        }

        return self::RECEIPT_URL_BASE.rawurlencode($providerRef);
    }

    /**
     * @param  string  $webhookBase  Used for Chapa's server-to-server
     *                               callback. Must be the canonical
     *                               publicly-reachable URL (APP_URL).
     * @param  string|null  $returnBase  Where the browser lands after
     *                                   payment. Defaults to $webhookBase
     *                                   if not supplied. Pass the live
     *                                   request host so the user returns
     *                                   to the same origin they came from
     *                                   (cookies stay attached) — otherwise
     *                                   they'll hit /login on a host where
     *                                   their session cookie was never set.
     * @return array{ok:bool, checkoutUrl?:string, txRef:string, error?:string}
     */
    public function initialize(string $schoolId, string $userId, string $plan, string $webhookBase, ?string $returnBase = null): array
    {
        $returnBase = $returnBase ?? $webhookBase;
        $def = self::plans()[$plan] ?? null;
        if (! $def) {
            return ['ok' => false, 'txRef' => '', 'error' => 'Unknown plan'];
        }

        $school = School::find($schoolId);
        $user = User::find($userId);
        if (! $school || ! $user) {
            return ['ok' => false, 'txRef' => '', 'error' => 'School or user not found'];
        }

        // Sandbox routing decided here, then frozen on the subscription —
        // see migration docblock. `apiKeyForSandbox` returns the live or
        // test secret based on the school flag, and surfaces a clear
        // error message keyed to which side is misconfigured.
        $isSandbox = (bool) $school->chapa_sandbox;
        [$apiKey, $keyErr] = self::apiKeyForSandbox($isSandbox);
        if ($apiKey === null) {
            Log::error('[CHAPA] secret key not configured', ['sandbox' => $isSandbox]);

            return ['ok' => false, 'txRef' => '', 'error' => $keyErr];
        }

        $txRef = 'tmh_'.Str::lower(Str::random(8)).'_'.substr(md5(uniqid()), 0, 12);

        // Pre-create the pending row so the webhook always finds it.
        Subscription::create([
            'id' => $txRef,
            'school_id' => $schoolId,
            'plan' => $plan,
            'amount' => $def['price'],
            'currency' => 'ETB',
            'status' => 'pending',
            'is_sandbox' => $isSandbox,
            'initiated_by' => $userId,
        ]);

        // Build the payload to Chapa's /transaction/initialize. The fields
        // Chapa requires are well documented; the key gotchas are:
        //   - amount must be a string
        //   - phone_number prefers E.164 (+251…)
        //   - customization.title is capped at 16 chars by Chapa
        //   - customization.description has a soft cap; we trim to 50
        //   - tx_ref must be unique per-transaction (we generate above)
        $names = self::splitName($user->name);
        $phone = EthiopianPhone::toE164($user->phone ?? $school->phone ?? '');

        // Chapa's `customization.description` is restricted to
        // [A-Za-z0-9 _.-] — fancy punctuation like em-dashes/hyphens or
        // Amharic script trips its validator. Strip everything else, then
        // collapse the spaces left behind.
        $rawDesc = "{$def['name']} {$school->name}";
        $cleanDesc = preg_replace('/[^A-Za-z0-9 _.\-]+/u', ' ', $rawDesc) ?? '';
        $cleanDesc = preg_replace('/\s+/', ' ', $cleanDesc) ?? '';
        $cleanDesc = trim($cleanDesc);
        if ($cleanDesc === '') {
            $cleanDesc = 'School Pass';
        }

        // Chapa accepts requests with only first_name/last_name/phone_number;
        // email is optional. We deliberately omit it because schools often
        // sign up with internal email domains that Chapa's email validator
        // rejects ("validation.email"). Phone is the durable identity here.
        $payload = [
            'amount' => (string) $def['price'],
            'currency' => 'ETB',
            'tx_ref' => $txRef,
            'callback_url' => $webhookBase.'/api/webhooks/chapa',
            'return_url' => $returnBase.'/settings/billing?tx_ref='.urlencode($txRef),
            'first_name' => $names['first'],
            'last_name' => $names['last'],
            'customization' => [
                'title' => mb_substr('Temhirt', 0, 16),
                'description' => mb_substr($cleanDesc, 0, 50),
            ],
            // Skip Chapa's in-flight receipt page so the principal lands
            // straight back on /settings/billing after payment instead of
            // sitting on a Chapa-hosted confirmation screen first. Our own
            // post-payment UI shows the success banner + a receipt link to
            // chapa.link/payment-receipt/{ref}, so the intermediate page
            // is duplicate UX.
            'meta' => [
                'hide_receipt' => true,
            ],
        ];
        if ($phone) {
            $payload['phone_number'] = $phone;
        }

        try {
            Log::info('[CHAPA] init', ['tx_ref' => $txRef, 'phone' => $payload['phone_number'] ?? null]);
            $res = Http::withToken($apiKey)
                ->acceptJson()
                ->timeout(15)
                ->retry(2, 200, throw: false)
                ->post(self::API_BASE.'/transaction/initialize', $payload);
            $data = $res->json() ?? [];

            if ($res->successful() && ($data['status'] ?? null) === 'success'
                && ! empty($data['data']['checkout_url'])) {
                $checkoutUrl = $data['data']['checkout_url'];
                // Persist the URL + its expiry so a distracted teacher can
                // resume the same Chapa session instead of starting a new
                // pending row from scratch.
                Subscription::where('id', $txRef)->update([
                    'checkout_url' => $checkoutUrl,
                    'checkout_expires_at' => now()->addMinutes(self::CHECKOUT_TTL_MINUTES),
                ]);

                return [
                    'ok' => true,
                    'checkoutUrl' => $checkoutUrl,
                    'txRef' => $txRef,
                ];
            }

            // Surface the validation error from Chapa when present so the
            // school admin can act on it. Chapa returns three shapes:
            //   1. message: "Some error string"
            //   2. message: {"email": ["validation.email"], ...}
            //   3. data: {"email": ["..."], ...}  (older shape)
            $err = self::extractError($data);
            Log::warning('[CHAPA] init failed', ['tx_ref' => $txRef, 'http' => $res->status(), 'body' => $data]);
            $this->fail($txRef, $err);

            return ['ok' => false, 'txRef' => $txRef, 'error' => $err];
        } catch (\Throwable $e) {
            Log::error('[CHAPA] init exception', ['tx_ref' => $txRef, 'msg' => $e->getMessage()]);
            $this->fail($txRef, $e->getMessage());

            return ['ok' => false, 'txRef' => $txRef, 'error' => $e->getMessage()];
        }
    }

    /**
     * Idempotent. Activate a paid Chapa transaction. Branches on the plan:
     *   - cadenceMonths > 0  → subscription, extends current_period_end
     *   - cadenceMonths === 0 → one-time top-up, credits sms_topup_balance
     *
     * The branch is keyed off the stored Subscription row's plan code so a
     * webhook replay always lands the same way regardless of what's in
     * PLANS today (price changes after the fact don't re-credit).
     *
     * Sandbox (is_sandbox=true) transactions are recorded as paid for the
     * audit trail but DO NOT touch the school's live entitlement. Demo
     * checkouts must never grant production access — without this guard,
     * any admin.staff user could flip chapa_sandbox=true, run a TEST card
     * checkout, and walk away with a real paid period. The principal-side
     * billing view surfaces a "sandbox transaction landed" banner so the
     * absence of period extension is obvious.
     */
    public function activate(string $txRef, ?string $providerRef = null): array
    {
        // The webhook, the GET callback, the return page and the hourly
        // sweep can all land on the same payment within a second. Lock the
        // subscription row and re-check "paid" inside the transaction so
        // exactly one of them grants — the others see paid and return
        // alreadyApplied. The school row is locked too, so the period
        // extension always builds on the committed current_period_end.
        $result = DB::transaction(function () use ($txRef, $providerRef) {
            $sub = Subscription::whereKey($txRef)->lockForUpdate()->first();
            if (! $sub) {
                return ['ok' => false, 'error' => 'Subscription not found'];
            }
            if ($sub->status === 'paid') {
                return ['ok' => true, 'alreadyApplied' => true, 'schoolId' => $sub->school_id];
            }

            $school = School::whereKey($sub->school_id)->lockForUpdate()->first();
            if (! $school) {
                return ['ok' => false, 'error' => 'School not found'];
            }

            // Sandbox short-circuit. Record paid + provider_ref so the audit
            // trail stays complete and Chapa webhook retries are still
            // idempotent — but skip every entitlement write.
            if ((bool) $sub->is_sandbox) {
                $sub->update([
                    'status' => 'paid',
                    'provider_ref' => $providerRef ?? $sub->provider_ref,
                    'paid_at' => now(),
                ]);
                Log::warning('[CHAPA] sandbox transaction NOT extending live entitlement', [
                    'tx_ref' => $txRef,
                    'school_id' => $sub->school_id,
                    'plan' => $sub->plan,
                ]);

                return [
                    'ok' => true,
                    'alreadyApplied' => false,
                    'sandbox' => true,
                    'schoolId' => $sub->school_id,
                ];
            }

            $def = self::plans()[$sub->plan] ?? null;
            if (($def['cadenceMonths'] ?? 0) === 0 && ! empty($def['smsCredits'])) {
                return $this->creditTopup($sub, $school, $def, $providerRef);
            }

            $now = now();
            $existing = $school->current_period_end?->getTimestamp() ?? 0;
            $base = $existing > $now->getTimestamp() ? $existing : $now->getTimestamp();
            $periodEnd = Carbon::createFromTimestamp($base)->addDays(self::BILLING_PERIOD_DAYS);

            // The Subscription's flip to paid AND the School's period
            // extension land together — a partial activation (money
            // captured, no period change) is the worst billing state.
            $sub->update([
                'status' => 'paid',
                'provider_ref' => $providerRef ?? $sub->provider_ref,
                'period_end' => $periodEnd,
                'paid_at' => $now,
            ]);
            $school->update([
                'plan' => $sub->plan,
                'current_period_end' => $periodEnd,
            ]);

            return ['ok' => true, 'alreadyApplied' => false, 'schoolId' => $sub->school_id, 'periodEnd' => $periodEnd];
        });

        // Only the delivery that actually granted the payment alerts —
        // the row lock above guarantees that's exactly one caller.
        // Sandbox checkouts are test money and stay quiet.
        if ($result['ok'] && ! $result['alreadyApplied'] && empty($result['sandbox'])) {
            $this->notifyPaymentReceived($txRef);
        }

        return $result;
    }

    /**
     * Email the support inbox about a freshly applied payment. Best
     * effort and queued — a mail failure must never fail the webhook,
     * or Chapa would retry a payment that already landed.
     */
    private function notifyPaymentReceived(string $txRef): void
    {
        $to = (string) config('services.support.email', '');
        if ($to === '') {
            return;
        }

        try {
            $sub = Subscription::with('school')->find($txRef);
            if ($sub && $sub->school) {
                Mail::to($to)->send((new PaymentReceived($sub, $sub->school))->afterCommit());
            }
        } catch (\Throwable $e) {
            Log::warning('[ADMIN ALERT] payment notify failed', ['tx_ref' => $txRef, 'err' => $e->getMessage()]);
        }
    }

    /**
     * Credit a one-time SMS top-up. Called only from activate(), inside
     * its transaction and row locks — that lock is what stops two
     * concurrent deliveries double-crediting. The raw increment still
     * avoids a read-modify-write on the balance.
     *
     * @param  array{name:string,price:int,cadenceMonths:int,smsCredits?:int}  $def
     */
    private function creditTopup(Subscription $sub, School $school, array $def, ?string $providerRef): array
    {
        $credits = (int) ($def['smsCredits'] ?? 0);
        $now = now();

        // Atomic — same reasoning as activate(): the sub's paid flip and
        // the school's balance increment must land together so a partial
        // failure can't leave money captured without credit, or credit
        // applied without the matching paid record.
        DB::transaction(function () use ($sub, $school, $providerRef, $credits, $now) {
            $sub->update([
                'status' => 'paid',
                'provider_ref' => $providerRef ?? $sub->provider_ref,
                'paid_at' => $now,
            ]);

            DB::table('schools')
                ->where('id', $school->id)
                ->update([
                    'sms_topup_balance' => DB::raw('sms_topup_balance + '.$credits),
                    'topup_purchased_at' => $now,
                ]);
        });

        // Cap-deferred SMS can go out now rather than at the next hourly
        // sweep. afterCommit: activate() still holds its transaction.
        DeliverDueSms::dispatch()->afterCommit();

        return [
            'ok' => true,
            'alreadyApplied' => false,
            'schoolId' => $school->id,
            'topupCredited' => $credits,
        ];
    }

    /**
     * Mark a pending checkout failed. Never touches a paid row — a late
     * or replayed webhook must not overwrite a granted payment or its
     * receipt reference.
     */
    public function fail(string $txRef, string $reason): void
    {
        Subscription::where('id', $txRef)->where('status', 'pending')->update([
            'status' => 'failed',
            'provider_ref' => substr($reason, 0, 200),
        ]);
    }

    /**
     * Find a still-resumable pending checkout for this school, if any.
     *
     * "Resumable" means all of:
     *   - status = pending
     *   - plan matches
     *   - checkout_url is present
     *   - checkout_expires_at is in the future
     *   - amount equals the plan's CURRENT price
     *
     * The amount check is the important one: if an admin bumps the plan
     * price after a principal already opened a Chapa session, that old
     * session would otherwise let them pay the old price. Treating a
     * price-mismatched row as non-resumable forces a fresh Chapa checkout
     * at the new price (and the cron / supersedePendings call will
     * cancel the stale one).
     */
    public function findResumablePending(string $schoolId, string $plan): ?Subscription
    {
        $def = self::plans()[$plan] ?? null;
        if (! $def) {
            return null;
        }

        return Subscription::where('school_id', $schoolId)
            ->where('plan', $plan)
            ->where('status', 'pending')
            ->where('amount', $def['price'])
            ->whereNotNull('checkout_url')
            ->where('checkout_expires_at', '>', now())
            ->orderByDesc('created_at')
            ->first();
    }

    /**
     * Clear this school's open checkouts (other than $keepTxRef) when the
     * principal starts a fresh one or abandons an attempt. Asks Chapa
     * first — a principal can pay, close the tab, and click Subscribe
     * again before any webhook lands. Paid rows are activated; rows Chapa
     * can't answer for stay pending for the hourly sweep. Returns the
     * count cancelled.
     */
    public function supersedePendings(string $schoolId, ?string $keepTxRef = null): int
    {
        $q = Subscription::where('school_id', $schoolId)->where('status', 'pending');
        if ($keepTxRef) {
            $q->where('id', '!=', $keepTxRef);
        }

        return $this->settlePendings($q->pluck('id')->all(), 'superseded by new checkout');
    }

    /**
     * Settle every pending row across all schools whose stored checkout
     * URL has expired (or that were created without one and are older
     * than the TTL — pre-migration rows). Returns the count cancelled.
     *
     * Asks Chapa before cancelling: a principal can pay and close the tab
     * before the return page loads, and if the webhook never lands too,
     * the row is paid at Chapa but still pending here. Those get activated
     * instead. Rows Chapa reports as still processing, or that it can't
     * answer for right now, stay pending for the next hourly run — only a
     * definite "not paid" cancels.
     */
    public function cancelStalePendings(): int
    {
        $cutoff = now()->subMinutes(self::CHECKOUT_TTL_MINUTES);

        $stale = Subscription::where('status', 'pending')
            ->where(function ($q) use ($cutoff) {
                $q->where('checkout_expires_at', '<=', now())
                    ->orWhere(function ($q2) use ($cutoff) {
                        $q2->whereNull('checkout_expires_at')
                            ->where('created_at', '<=', $cutoff);
                    });
            })
            ->pluck('id');

        return $this->settlePendings($stale->all(), 'checkout link expired');
    }

    /**
     * Ask Chapa about each pending checkout: activate the paid ones,
     * cancel only those Chapa definitely reports as not paid, and leave
     * the rest (still processing, Chapa unreachable) pending.
     *
     * @param  array<int,string>  $txRefs
     */
    private function settlePendings(array $txRefs, string $cancelReason): int
    {
        $cancelled = 0;
        foreach ($txRefs as $txRef) {
            $verify = $this->verifyTransaction($txRef);

            if ($verify['status'] === 'success') {
                $this->activate($txRef, $verify['reference'] ?? null);
                Log::warning('[CHAPA] pending checkout was already paid — activated', ['tx_ref' => $txRef]);

                continue;
            }
            if ($verify['status'] !== 'failed') {
                continue;
            }

            $cancelled += Subscription::where('id', $txRef)
                ->where('status', 'pending')
                ->update([
                    'status' => 'cancelled',
                    'provider_ref' => $cancelReason,
                ]);
        }

        return $cancelled;
    }

    /**
     * Verify a Chapa webhook. We don't know whether the inbound call is
     * for a live or sandbox subscription until we read its tx_ref, so
     * try both secrets — whichever HMAC matches wins. Both secrets are
     * server-side and equally protected; a forged request still has to
     * brute-force the right secret. Returns true if EITHER matches.
     *
     * Configurations where only one secret is set are fine: the unset
     * side is skipped, and the configured side is the only valid one.
     */
    public function verifyWebhookSignature(string $rawBody, ?string $header): bool
    {
        if (! $header) {
            return false;
        }

        $live = (string) config('services.chapa.webhook_secret', '');
        $sandbox = (string) config('services.chapa.sandbox_webhook_secret', '');

        if ($live === '' && $sandbox === '') {
            Log::error('[CHAPA] no webhook secrets configured — rejecting webhook.');

            return false;
        }

        foreach ([$live, $sandbox] as $secret) {
            if ($secret === '') {
                continue;
            }
            if (hash_equals(hash_hmac('sha256', $rawBody, $secret), $header)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Pick the right Chapa secret key for an operation, returning the
     * key and a contextual error string when it isn't configured. Used
     * at every point we hit Chapa's HTTP API:
     *   - initialize() reads the school's chapa_sandbox flag
     *   - verifyTransaction() reads the subscription's frozen is_sandbox
     *
     * @return array{0:?string, 1:?string} [api key, error message]
     */
    private static function apiKeyForSandbox(bool $sandbox): array
    {
        if ($sandbox) {
            $key = (string) config('services.chapa.sandbox_secret_key', '');

            return $key === ''
                ? [null, 'Sandbox mode is enabled but CHAPA_SANDBOX_SECRET_KEY is not configured. Ask the platform admin to set it.']
                : [$key, null];
        }

        $key = (string) config('services.chapa.secret_key', '');

        return $key === ''
            ? [null, 'Billing is not configured. Ask the platform admin to set CHAPA_SECRET_KEY.']
            : [$key, null];
    }

    /**
     * Pull a human-friendly error message out of a Chapa response body.
     * Chapa returns errors in a few shapes — flatten them all and translate
     * the common validation codes into plain English so the principal isn't
     * staring at "validation.email" on the billing screen.
     */
    private static function extractError(array $data): string
    {
        $candidates = [];
        $msg = $data['message'] ?? null;
        if (is_string($msg) && $msg !== '') {
            $candidates[] = ['', $msg];
        }
        if (is_array($msg)) {
            foreach ($msg as $field => $errs) {
                foreach ((array) $errs as $e) {
                    $candidates[] = [(string) $field, (string) $e];
                }
            }
        }
        if (! empty($data['data']) && is_array($data['data'])) {
            foreach ($data['data'] as $field => $errs) {
                foreach ((array) $errs as $e) {
                    $candidates[] = [(string) $field, (string) $e];
                }
            }
        }

        if (empty($candidates)) {
            return 'Chapa rejected the request.';
        }

        [$field, $code] = $candidates[0];

        return self::friendlyError($field, $code);
    }

    private static function friendlyError(string $field, string $code): string
    {
        $code = strtolower(trim($code));

        // Most-seen Chapa validation strings, mapped to actionable copy.
        $map = [
            'validation.email' => "Chapa wouldn't accept the principal's email address. Update Settings → Account with a real email (e.g. gmail.com) and try again.",
            'validation.required' => "Chapa is missing a required field ({$field}). Fill in the school's profile and try again.",
            'validation.numeric' => "Chapa expected a number for {$field}.",
            'validation.regex' => "{$field} is in the wrong format for Chapa.",
            'validation.phone' => 'Chapa rejected the phone number. Use international format like +251911000111.',
            'validation.unique' => 'Chapa says this transaction reference was already used. Refresh the page and try again.',
            'invalid api key' => 'Your Chapa secret key is invalid. Double-check CHAPA_SECRET_KEY in .env.',
            'unauthenticated.' => 'Chapa rejected the API key. Double-check CHAPA_SECRET_KEY in .env.',
        ];

        if (isset($map[$code])) {
            return $map[$code];
        }

        // Otherwise just return what Chapa said with the field name attached
        // so support has something to grep — better than swallowing it.
        return $field !== '' ? "{$field}: {$code}" : $code;
    }

    /**
     * Split a display name into Chapa's first/last shape. We don't need to
     * be locale-perfect — Chapa just wants two non-empty strings — so:
     *   - "Liya Tadesse"      → first="Liya",   last="Tadesse"
     *   - "Liya"              → first="Liya",   last="Liya"   (Chapa rejects empty)
     *   - "Liya Tadesse Bekele" → first="Liya", last="Tadesse Bekele"
     *
     * @return array{first:string, last:string}
     */
    private static function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $parts = array_values(array_filter($parts, fn ($p) => $p !== ''));
        if (count($parts) === 0) {
            return ['first' => 'School', 'last' => 'Admin'];
        }
        if (count($parts) === 1) {
            return ['first' => $parts[0], 'last' => $parts[0]];
        }

        return ['first' => $parts[0], 'last' => implode(' ', array_slice($parts, 1))];
    }

    /** @return array{ok:bool, status:string, amount?:float, reference?:string, error?:string} */
    public function verifyTransaction(string $txRef): array
    {
        // The subscription row remembers which key set it was initialized
        // with — verify against the same one. A subscription that hasn't
        // been pre-created yet (extremely rare; init() always pre-creates)
        // falls back to live keys, matching pre-sandbox behaviour.
        $sub = Subscription::find($txRef);
        $isSandbox = (bool) ($sub?->is_sandbox);
        [$apiKey, $keyErr] = self::apiKeyForSandbox($isSandbox);
        if ($apiKey === null) {
            return ['ok' => false, 'status' => 'unconfigured', 'error' => $keyErr];
        }
        try {
            $res = Http::withToken($apiKey)
                ->acceptJson()
                ->timeout(15)
                ->retry(2, 200, throw: false)
                ->get(self::API_BASE.'/transaction/verify/'.urlencode($txRef));
            $data = $res->json() ?? [];

            if (! $res->successful()) {
                // 400/404 is Chapa saying "no such paid transaction". 401,
                // 429 and 5xx say nothing about the payment — report
                // unknown so callers retry instead of cancelling it.
                $definite = in_array($res->status(), [400, 404], true);

                return ['ok' => false, 'status' => $definite ? 'failed' : 'unknown',
                    'error' => $data['message'] ?? "HTTP {$res->status()}"];
            }
            $inner = $data['data'] ?? [];
            $innerStatus = strtolower((string) ($inner['status'] ?? ''));

            if (($data['status'] ?? null) === 'success' && $innerStatus === 'success') {
                // Chapa's own reference (NOT our tx_ref) keys the hosted
                // receipt page at chapa.link/payment-receipt/{ref}. Log
                // loudly when the field is missing so we notice an API
                // drift instead of silently shipping rows whose receipt
                // link can't render.
                $reference = $inner['reference'] ?? null;
                if ($reference === null || $reference === '') {
                    Log::warning('[CHAPA] verify success but no `reference` in response — receipt URL will not render', [
                        'tx_ref' => $txRef,
                        'inner_keys' => array_keys($inner),
                    ]);
                }

                // Refuse a "success" that doesn't match what we charged — the
                // only guard against API drift or a key mix-up granting a
                // plan for the wrong payment.
                $amount = (float) ($inner['amount'] ?? 0);
                $currency = strtoupper((string) ($inner['currency'] ?? 'ETB'));
                if ($sub && (abs($amount - (float) $sub->amount) > 0.01 || $currency !== 'ETB')) {
                    Log::error('[CHAPA] verify success but amount/currency mismatch — not activating', [
                        'tx_ref' => $txRef,
                        'expected' => (float) $sub->amount,
                        'got' => $amount,
                        'currency' => $currency,
                    ]);

                    return ['ok' => false, 'status' => 'mismatch',
                        'error' => "amount {$amount} {$currency} != {$sub->amount} ETB"];
                }

                return [
                    'ok' => true,
                    'status' => 'success',
                    'amount' => $amount,
                    'reference' => $reference,
                ];
            }
            if (in_array($innerStatus, ['pending', 'processing'], true)) {
                return ['ok' => true, 'status' => 'pending'];
            }

            return ['ok' => false, 'status' => 'failed',
                'error' => $data['message'] ?? "status={$innerStatus}"];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 'unknown', 'error' => $e->getMessage()];
        }
    }
}
