<?php

namespace App\Tests\Service\Help;

use App\Help\Manual;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Locks the routing and access rules of the in-app help centre.
 */
final class ManualTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/edus-help-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/docs/manual/help/screens', 0775, true);
        mkdir($this->dir . '/docs/manual/help/playbooks', 0775, true);

        file_put_contents($this->dir . '/docs/manual/help/index.md', "---\ntitle: Help Centre\n---\n\n# Home\n");

        file_put_contents($this->dir . '/docs/manual/help/screens/payments.md', <<<MD
---
title: Payments
route: app_tenant_payment
scope: tenant
roles: ROLE_BURSAR
summary: Take money.
---

# Payments

Verify a transfer at the terminal.
MD);

        file_put_contents($this->dir . '/docs/manual/help/screens/students.md', <<<MD
---
title: Students
route: app_tenant_student
scope: tenant
roles: ROLE_ADMIN, ROLE_BURSAR
summary: Pupils.
---

# Students
MD);

        file_put_contents($this->dir . '/docs/manual/help/screens/reports.md', <<<MD
---
title: Fee reports
route: app_tenant_report
scope: tenant
roles: ROLE_ADMIN, ROLE_BURSAR
summary: Reports.
---

# Fee reports
MD);

        file_put_contents($this->dir . '/docs/manual/help/screens/fee-payment-report.md', <<<MD
---
title: Payment register
route: app_tenant_report_payments
scope: tenant
roles: ROLE_ADMIN, ROLE_BURSAR
summary: Every payment.
---

# Payment register
MD);

        file_put_contents($this->dir . '/docs/manual/help/screens/hidden.md', <<<MD
---
title: Hidden guide
route: app_tenant_secret
scope: tenant
hidden: 1
summary: Reachable by the icon only.
---

# Hidden
MD);

        file_put_contents($this->dir . '/docs/manual/help/screens/landlord-schools.md', <<<MD
---
title: Schools
route: landlord_school
scope: landlord
roles: ROLE_SUPER_ADMIN
summary: Schools.
---

# Schools
MD);

        file_put_contents($this->dir . '/docs/manual/help/playbooks/shop-day.md', <<<MD
---
title: Collecting payments
scope: tenant
roles: ROLE_BURSAR
summary: A bursar's day.
---

# Collecting payments
MD);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->dir);
    }

    /** @param list<string> $granted */
    private function manual(array $granted = ['ROLE_ADMIN', 'ROLE_BURSAR']): Manual
    {
        $auth = $this->createStub(AuthorizationCheckerInterface::class);
        $auth->method('isGranted')->willReturnCallback(
            static fn (mixed $role): bool => \is_string($role) && \in_array($role, $granted, true)
        );

        return new Manual($this->dir, $auth);
    }

    public function testExactRouteWinsOverPrefix(): void
    {
        $manual = $this->manual();

        self::assertSame('payments', $manual->slugForRoute('app_tenant_payment_terminal', 'tenant'));
        self::assertSame('students', $manual->slugForRoute('app_tenant_student_index', 'tenant'));
    }

    public function testLongestPrefixWins(): void
    {
        $manual = $this->manual();

        self::assertSame('fee-payment-report', $manual->slugForRoute('app_tenant_report_payments_csv', 'tenant'));
        self::assertSame('reports', $manual->slugForRoute('app_tenant_report_debtors', 'tenant'));
    }

    public function testUnknownRouteFallsBackToTheHelpCentre(): void
    {
        $manual = $this->manual();

        self::assertSame('index', $manual->slugForRoute('app_tenant_nothing_like_this', 'tenant'));
        self::assertSame('index', $manual->slugForRoute(null, 'tenant'));
    }

    public function testRolesAreCheckedThroughTheAuthorizationChecker(): void
    {
        $bursar = $this->manual(['ROLE_BURSAR']);
        $payments = $bursar->page('payments');

        self::assertNotNull($payments);
        self::assertTrue($bursar->can($payments, 'tenant'));

        $teacher = $this->manual(['ROLE_TEACHER']);
        self::assertFalse($teacher->can($payments, 'tenant'));
    }

    public function testScopeIsolationBetweenAreas(): void
    {
        $manual = $this->manual(['ROLE_ADMIN', 'ROLE_SUPER_ADMIN']);

        // The landlord page exists only in the landlord console.
        self::assertSame('index', $manual->slugForRoute('landlord_school_edit', 'tenant'));
        self::assertSame('landlord-schools', $manual->slugForRoute('landlord_school_edit', 'landlord'));

        self::assertArrayNotHasKey('landlord-schools', $manual->nav('tenant')['screen']);
        self::assertArrayHasKey('landlord-schools', $manual->nav('landlord')['screen']);
    }

    public function testHiddenPagesAreReachableButNotListed(): void
    {
        $manual = $this->manual();
        $nav = $manual->nav('tenant');

        self::assertArrayNotHasKey('hidden', $nav['screen']);
        self::assertSame('hidden', $manual->slugForRoute('app_tenant_secret', 'tenant'));
    }

    public function testSearchOnlyReturnsPagesTheUserMayRead(): void
    {
        $bursar = $this->manual(['ROLE_BURSAR']);
        $hits = $bursar->search('transfer', 'tenant');

        self::assertSame(['payments'], array_column($hits, 'slug'));

        $teacher = $this->manual(['ROLE_TEACHER']);
        self::assertSame([], $teacher->search('transfer', 'tenant'));
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($dir);
    }
}
