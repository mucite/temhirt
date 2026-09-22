<?php

namespace Tests\Feature;

use App\Models\School;
use App\Services\BillingGate;
use App\Support\PlanCopy;
use Tests\TestCase;

/**
 * Plan and top-up prices are .env-driven and quoted in marketing copy,
 * legal terms, and JSON-LD. Before this guard the top-up figure was
 * hardcoded in four translation strings, so changing BILLING_TOPUP_1K_PRICE_ETB
 * silently left the public pages advertising the old number.
 */
class PricingCopyTest extends TestCase
{
    public function test_marketing_pages_quote_config_prices(): void
    {
        foreach (['/', '/am', '/school-sms-ethiopia', '/am/school-sms-ethiopia',
            '/school-management-system-ethiopia', '/am/school-management-system-ethiopia',
            '/student-attendance-system-ethiopia', '/am/student-attendance-system-ethiopia',
            '/terms', '/privacy', '/dpa', '/signup', '/login'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString(':topup', $html, "unreplaced :topup placeholder on {$url}");
            $this->assertStringNotContainsString(':price', $html, "unreplaced :price placeholder on {$url}");
            $this->assertStringNotContainsString(':cap', $html, "unreplaced :cap placeholder on {$url}");
            $this->assertStringNotContainsString(':monthly', $html, "unreplaced :monthly placeholder on {$url}");
            $this->assertStringNotContainsString(':daily', $html, "unreplaced :daily placeholder on {$url}");

            // Figures that were hardcoded into translation strings before
            // the allowances moved to placeholders, and that no longer
            // match what the gate enforces. If one comes back, the public
            // page is advertising terms we won't honour.
            //
            // "1,000 / day" is deliberately NOT in this list: the daily
            // allowance is still 1,000 messages (2,000 segments at the
            // 2-segment average), so the string is current, not stale.
            foreach (['11,800', '5,000 SMS'] as $stale) {
                $this->assertStringNotContainsString($stale, $html, "stale figure '{$stale}' on {$url}");
            }

            // Placeholders introduced with App\Support\PlanCopy. A page
            // that quotes a plan number but forgets to pass the vars
            // renders these literally — which is exactly how the billing
            // page shipped a raw ":monthly" to paying schools.
            foreach ([':students', ':topupSms', ':perStudentTerm', ':perStudentMonth', ':months'] as $placeholder) {
                $this->assertStringNotContainsString($placeholder, $html, "unreplaced {$placeholder} on {$url}");
            }

            // Figures *derived* from the price used to be typed into the
            // translation strings: at 11,800 ETB the guide page read
            // "14.75 ETB per student per term" and "under 5 birr a month".
            // The price moved to 19,900 and they did not, so the page
            // understated the real cost by 40% in both languages while
            // :price beside them showed the new number. They are computed
            // from the price now; assert the stale pair never returns.
            foreach (['14.75', 'under 5 birr', 'ከ5 ብር ያነሰ'] as $staleDerived) {
                $this->assertStringNotContainsString($staleDerived, $html, "stale derived figure '{$staleDerived}' on {$url}");
            }
        }

        // The guide page carries the per-student arithmetic; assert it
        // shows what the configured price actually divides to, so the
        // next price change cannot silently leave it behind.
        $vars = PlanCopy::vars();
        $this->assertSame(
            number_format((int) config('services.billing.school_price_etb') / School::STUDENT_CAP, 2),
            number_format((float) $vars['perStudentTerm'], 2),
            'per-student-per-term figure does not divide out of the configured price',
        );
        foreach (['/school-sms-ethiopia', '/am/school-sms-ethiopia'] as $url) {
            $this->assertStringContainsString(
                $vars['perStudentTerm'],
                $this->get($url)->getContent(),
                "guide page does not quote the derived per-student price on {$url}",
            );
        }

        // The SMS supplier's name belongs in the legal documents, which
        // have to disclose sub-processors, and nowhere else — a school
        // has no relationship with them, and naming them on a marketing
        // page discloses the commercial arrangement for no reader benefit.
        foreach (['/', '/am', '/school-sms-ethiopia', '/signup', '/login'] as $url) {
            $this->assertStringNotContainsString(
                'AfroMessage',
                $this->get($url)->getContent(),
                "supplier named on {$url}; use the neutral \"SMS gateway\" wording",
            );
        }

        // ...and it must stay in the ones that are a compliance commitment.
        foreach (['/terms', '/dpa'] as $url) {
            $this->assertStringContainsString(
                'AfroMessage',
                $this->get($url)->getContent(),
                "sub-processor must remain named on {$url}",
            );
        }

        $html = $this->get('/')->getContent();
        $this->assertStringContainsString(
            number_format((int) config('services.billing.school_price_etb')),
            $html,
            'landing page does not quote the configured plan price',
        );
        $this->assertStringContainsString(
            number_format((int) config('services.billing.topup_1k_price_etb')),
            $html,
            'landing page does not quote the configured top-up price',
        );
        // The gates budget segments; public copy quotes the
        // message-equivalent, because "segment" is a telecoms term no
        // principal should have to learn. Assert the number a reader
        // actually sees, derived from the enforced allowance.
        $this->assertStringContainsString(
            (string) BillingGate::trialMessageAllowance(),
            $html,
            'landing page does not quote the enforced trial allowance',
        );
        $this->assertStringContainsString(
            number_format(BillingGate::monthlyMessageAllowance()),
            $html,
            'landing page does not quote the enforced monthly allowance',
        );
    }
}
