<?php

namespace App\Service\Payment;

use App\Entity\Tenant\PaymentIntent;
use App\Entity\Tenant\School;
use App\Service\Payments\PlatformPaymentSwitch;

/**
 * The single answer to "may this school take money online right now?".
 *
 * Every one of these must hold before a "Pay online" button is drawn:
 *
 *   1. the platform operator has not switched online collection off;
 *   2. the school has switched online payment on (`payment_method` = online or both);
 *   3. a real gateway key is configured — the simulator does not count;
 *   4. a real provider has somewhere for the money to land (the subaccount).
 *
 * `blockers()` names whichever of those is missing, so a school that switched
 * online payment on and still sees no button is told why instead of guessing.
 *
 * This lived as two private methods in two controllers, which is how a button and
 * an endpoint end up disagreeing about whether a payment is possible. One class,
 * one answer.
 */
final class OnlinePaymentAvailability
{
    public function __construct(
        private PaymentGatewayInterface $gateway,
        private PlatformPaymentSwitch $platformSwitch,
    ) {
    }

    public function isAvailable(?School $school): bool
    {
        return $this->blockers($school) === [];
    }

    /** True when the school itself has switched online collection on. */
    public function isSwitchedOn(?School $school): bool
    {
        return $school !== null && $school->acceptsOnlinePayment();
    }

    /**
     * Everything standing between this school and a working "Pay online"
     * button. Empty means parents can pay right now.
     *
     * The simulator counts as a blocker: the fake gateway runs the whole
     * journey without moving money, so a school switched on against it would
     * hand parents a receipt for money that never arrived. That is the one
     * thing worse than no button at all.
     *
     * @return list<array{code: string, message: string}>
     */
    public function blockers(?School $school): array
    {
        if ($school === null) {
            return [['code' => 'no_school', 'message' => 'The school record could not be loaded.']];
        }

        $blockers = [];

        if (!$this->platformSwitch->isEnabled()) {
            $blockers[] = [
                'code' => 'platform_off',
                'message' => 'Edus has switched online collection off for every school.',
            ];
        }

        if (!$school->acceptsOnlinePayment()) {
            $blockers[] = [
                'code' => 'school_off',
                'message' => 'Online payment is switched off for this school.',
            ];
        }

        if (!$this->gateway->isConfigured()) {
            $blockers[] = [
                'code' => 'gateway_missing',
                'message' => 'No payment gateway key is configured on the server, so nothing can be charged.',
            ];
        } elseif ($this->gateway->name() === PaymentIntent::PROVIDER_FAKE) {
            $blockers[] = [
                'code' => 'simulator',
                'message' => 'The payment gateway is still the test simulator (no Paystack key on this server), so a parent would “pay” without any money moving.',
            ];
        } elseif ($this->gateway->name() === PaymentIntent::PROVIDER_PAYSTACK
            && trim((string) $school->getPaystackSubaccountCode()) === '') {
            $blockers[] = [
                'code' => 'no_subaccount',
                'message' => 'No settlement account has been registered for this school yet — Edus creates it from your bank details before parents can pay.',
            ];
        }

        return $blockers;
    }

    /**
     * One line a parent can act on, or null when there is nothing to say.
     *
     * A school that never switched online payment on has nothing to explain —
     * it simply does not offer it. A school that *did* switch it on and still
     * cannot take money online gets a plain sentence, with no server internals.
     */
    public function parentNotice(?School $school): ?string
    {
        $codes = array_column($this->blockers($school), 'code');

        if ($codes === [] || $codes === ['school_off'] || $codes === ['no_school']) {
            return null;
        }

        if (in_array('platform_off', $codes, true)) {
            return 'Online payment is paused at the moment. Please pay at the school office and the bursar will record it.';
        }

        return 'Online payment has been switched on for this school but is not ready yet. Please pay at the school office for now.';
    }
}
