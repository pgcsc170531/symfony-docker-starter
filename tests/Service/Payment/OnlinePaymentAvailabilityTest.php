<?php

namespace App\Tests\Service\Payment;

use App\Entity\Tenant\PaymentIntent;
use App\Entity\Tenant\School;
use App\Service\Payment\OnlinePaymentAvailability;
use App\Service\Payment\PaymentGatewayInterface;
use App\Service\Payments\PlatformPaymentSwitch;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;

/**
 * The operator's per-school switch: Edus can switch online payment off for one
 * school without touching what that school itself chose.
 */
final class OnlinePaymentAvailabilityTest extends TestCase
{
    private function availability(): OnlinePaymentAvailability
    {
        $gateway = $this->createStub(PaymentGatewayInterface::class);
        $gateway->method('isConfigured')->willReturn(true);
        $gateway->method('name')->willReturn(PaymentIntent::PROVIDER_PAYSTACK);

        // With no landlord manager the platform switch falls back to its safe
        // default (enabled), which is what these tests want to isolate.
        $doctrine = $this->createStub(ManagerRegistry::class);
        $doctrine->method('getManager')->willThrowException(new \RuntimeException('no landlord db in unit tests'));

        return new OnlinePaymentAvailability($gateway, new PlatformPaymentSwitch($doctrine));
    }

    private function school(): School
    {
        return (new School())
            ->setName('Test')
            ->setPaymentMethod(School::PAYMENT_BOTH)
            ->setPaystackSubaccountCode('ACCT_1234567890abcdef');
    }

    public function testOnlinePaymentIsAvailableByDefault(): void
    {
        $availability = $this->availability();
        $school = $this->school();

        self::assertTrue($school->isOnlinePaymentAllowed());
        self::assertTrue($availability->isAvailable($school));
        self::assertNull($availability->parentNotice($school));
    }

    public function testTheOperatorCanSwitchOnlinePaymentOffWithoutTouchingTheSchoolsChoice(): void
    {
        $availability = $this->availability();
        $school = $this->school()->setOnlinePaymentAllowed(false);

        self::assertTrue($school->acceptsOnlinePayment(), 'the school\'s own setting must be preserved');
        self::assertFalse($availability->isAvailable($school));

        $codes = array_column($availability->blockers($school), 'code');
        self::assertContains('operator_off', $codes);
        self::assertStringContainsString('not available', (string) $availability->parentNotice($school));
    }

    public function testTheOperatorCanSwitchItBackOn(): void
    {
        $availability = $this->availability();
        $school = $this->school()->setOnlinePaymentAllowed(false)->setOnlinePaymentAllowed(true);

        self::assertTrue($availability->isAvailable($school));
    }

    public function testNoNoticeWhenTheSchoolItselfDoesNotOfferOnlinePayment(): void
    {
        $availability = $this->availability();
        $school = $this->school()
            ->setPaymentMethod(School::PAYMENT_OFFLINE)
            ->setOnlinePaymentAllowed(false);

        self::assertFalse($availability->isAvailable($school));
        self::assertNull($availability->parentNotice($school));
    }
}
