<?php

namespace App\Support;

use App\Models\School;
use App\Services\BillingGate;
use App\Services\ChapaService;

/**
 * Every number the public copy quotes about the plan, in one place.
 *
 * The landing page and the guide page each used to build their own
 * `$planVars` array. Both arrays were correct, and they still drifted:
 * the guide page's prose also quoted figures *derived* from the price —
 * "14.75 ETB per student per term", "under 5 birr a month" — which were
 * typed straight into the translation strings. Those were right when the
 * plan cost 11,800 ETB (11,800 / 800 = 14.75). The price moved to 19,900
 * and the derived figures did not, so the public page understated the
 * real cost by 40% in both languages, while `:price` beside them showed
 * the new number. A principal doing the arithmetic caught us out.
 *
 * The rule this class enforces: if a number in public copy can be
 * computed from the price, the caps or the allowances, it is computed
 * here and injected as a placeholder. Nothing derived gets typed into
 * lang/*.json. PricingCopyTest asserts the stale forms never come back.
 */
class PlanCopy
{
    /**
     * Placeholders for `__()` on any page that quotes the plan.
     *
     * @return array<string, string|int>
     */
    public static function vars(): array
    {
        $plan = ChapaService::plans()['school'];
        $topup = ChapaService::plans()['topup_1k'];

        $price = (int) $plan['price'];
        $months = max(1, (int) $plan['cadenceMonths']);
        $students = School::STUDENT_CAP;

        return [
            'price' => number_format($price),
            'topup' => number_format((int) $topup['price']),
            // Bundle size is sold in messages but credited in segments —
            // quote the unit the principal buys, derived from the credit.
            'topupSms' => number_format(BillingGate::segmentsToMessages((int) $topup['smsCredits'])),
            'cap' => BillingGate::trialMessageAllowance(),
            'monthly' => number_format(BillingGate::monthlyMessageAllowance()),
            'daily' => number_format(BillingGate::dailyMessageAllowance()),
            'months' => $months,
            'students' => number_format($students),
            // The two figures that went stale. Rounded to the birr cent a
            // reader would check on a calculator, not to a marketing-
            // friendly number: 19,900 / 800 = 24.88 per student per term,
            // / 3 = 8.29 per month. The second matches the margin model
            // documented on BillingGate::MONTHLY_SEGMENT_CAP.
            'perStudentTerm' => self::money($price / $students),
            'perStudentMonth' => self::money($price / $students / $months),
        ];
    }

    /**
     * Two decimals, trailing zeros trimmed — "24.88", "8.29", "12" rather
     * than "12.00", so the copy reads like prose and not like an invoice.
     */
    private static function money(float $amount): string
    {
        return rtrim(rtrim(number_format($amount, 2, '.', ','), '0'), '.');
    }
}
