<?php

namespace App\Controller\Tenant;

use App\Help\AbstractHelpController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The in-app help centre for school staff and parents (`/help`).
 *
 * Content lives in docs/manual/help — see App\Help\Manual.
 */
#[Route('/help', name: 'app_help_')]
#[IsGranted('ROLE_USER')]
final class HelpController extends AbstractHelpController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        return $this->helpIndex($request);
    }

    #[Route('/{slug}', name: 'page', methods: ['GET'], requirements: ['slug' => '[a-z0-9\-]+'])]
    public function page(Request $request, string $slug): Response
    {
        return $this->helpPage($request, $slug);
    }

    protected function scope(): string
    {
        return 'tenant';
    }

    protected function indexRoute(): string
    {
        return 'app_help_index';
    }

    protected function pageRoute(): string
    {
        return 'app_help_page';
    }

    protected function defaultBack(): string
    {
        // A parent-only login goes back to the parent dashboard; staff to the
        // staff dashboard. A dual login is treated as staff.
        $parentOnly = $this->isGranted('ROLE_PARENT')
            && !$this->isGranted('ROLE_ADMIN')
            && !$this->isGranted('ROLE_TEACHER')
            && !$this->isGranted('ROLE_BURSAR')
            && !$this->isGranted('ROLE_STORE')
            && !$this->isGranted('ROLE_ADMISSION_OFFICER');

        return $this->generateUrl($parentOnly ? 'app_parent_dashboard' : 'app_tenant_dashboard');
    }
}
