<?php

namespace App\Controller\Agent;

use App\Help\AbstractHelpController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The in-app help centre for the agent/reseller portal (`/agent/help`).
 *
 * Under `/agent` so it stays on the agent firewall and session.
 */
#[Route('/agent/help', name: 'agent_help_')]
#[IsGranted('ROLE_AGENT')]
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
        return 'agent';
    }

    protected function indexRoute(): string
    {
        return 'agent_help_index';
    }

    protected function pageRoute(): string
    {
        return 'agent_help_page';
    }

    protected function defaultBack(): string
    {
        return $this->generateUrl('app_agent_dashboard');
    }
}
