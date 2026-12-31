<?php

namespace App\Controller\Landlord;

use App\Help\AbstractHelpController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The in-app help centre for the landlord console (`/admin/help`).
 *
 * Lives under `/admin` so it travels on the landlord firewall/session — a
 * `/help` link would be read by the tenant firewall and bounce the operator to
 * a school's login page.
 */
#[Route('/admin/help', name: 'landlord_help_')]
#[IsGranted('ROLE_SUPER_ADMIN')]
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
        return 'landlord';
    }

    protected function indexRoute(): string
    {
        return 'landlord_help_index';
    }

    protected function pageRoute(): string
    {
        return 'landlord_help_page';
    }

    protected function defaultBack(): string
    {
        return $this->generateUrl('app_landlord_dashboard');
    }
}
