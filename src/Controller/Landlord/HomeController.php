<?php

namespace App\Controller\Landlord;

use App\Entity\Landlord\BlogPost;
use App\Repository\Landlord\BlogPostRepository;
use App\Service\Pricing\PricingCatalog;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

// 🟢 FIX: We add the 'host' requirement to the CLASS or METHODS.
// This ensures these pages ONLY load on 'localhost' (the main site),
// allowing subdomains (tenant.localhost) to fall through to your Tenant logic.

class HomeController extends AbstractController
{
    private const BLOG_PER_PAGE = 9;

    public function __construct(private readonly ManagerRegistry $registry)
    {
    }

    /** @return BlogPostRepository */
    private function blogPosts(): BlogPostRepository
    {
        // Blog content belongs to Edus, so it is read from the landlord database.
        return $this->registry->getManager('landlord')->getRepository(BlogPost::class);
    }

    // Using %app.base_domain% allows this to work on both your laptop AND the server
    #[Route('/', name: 'app_home', methods: ['GET'], host: '%app.base_domain%')]
    public function index(): Response
    {
        return $this->render('landlord/home/index.html.twig', [
            'app_name' => 'Edus',
        ]);
    }

    #[Route('/features', name: 'app_features', methods: ['GET'], host: '%app.base_domain%')]
    public function features(): Response
    {
        return $this->render('landlord/home/features.html.twig');
    }

    /**
     * Public price list. Figures come from PricingCatalog — never from the
     * template — so the website cannot quote a price the invoice will not honour.
     */
    #[Route('/pricing', name: 'app_pricing', methods: ['GET'], host: '%app.base_domain%')]
    public function pricing(PricingCatalog $catalog): Response
    {
        return $this->render('landlord/home/pricing.html.twig', [
            'pricing' => $catalog->toArray(),
        ]);
    }

    #[Route('/partners', name: 'app_partners', methods: ['GET'], host: '%app.base_domain%')]
    public function partners(): Response
    {
        return $this->render('landlord/home/partners.html.twig');
    }

    // 🟢 NEW: Add the route for the User Manual
    #[Route('/manual', name: 'app_manual', methods: ['GET'], host: '%app.base_domain%')]
    public function manual(): Response
    {
        return $this->render('landlord/home/manual.html.twig');
    }

    /**
     * The public blog index. Published posts only, newest first.
     *
     * A draft is invisible here — and invisible at /blog/{slug} — even to a
     * landlord admin who is signed in on the same browser. Publishing is an
     * explicit action in the admin, not a side effect of being logged in.
     */
    #[Route('/blog', name: 'home_blog_index', methods: ['GET'], host: '%app.base_domain%')]
    public function blog(Request $request): Response
    {
        $repository = $this->blogPosts();
        $total = $repository->countPublished();
        $pages = max(1, (int) ceil($total / self::BLOG_PER_PAGE));
        $page = (int) $request->query->get('page', 1);
        $page = max(1, min($page, $pages));

        return $this->render('landlord/blog/public/index.html.twig', [
            'posts' => $repository->publishedPage(self::BLOG_PER_PAGE, ($page - 1) * self::BLOG_PER_PAGE),
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
        ]);
    }

    #[Route(
        '/blog/{slug}',
        name: 'home_blog_show',
        methods: ['GET'],
        host: '%app.base_domain%',
        requirements: ['slug' => '[a-z0-9-]+'],
    )]
    public function blogShow(string $slug, Request $request): Response
    {
        $post = $this->blogPosts()->findOnePublishedBySlug($slug);
        if ($post === null) {
            throw $this->createNotFoundException('That article does not exist.');
        }

        $this->countView($post, $request);

        return $this->render('landlord/blog/public/show.html.twig', [
            'post' => $post,
            'canonical' => $this->generateUrl('home_blog_show', ['slug' => $post->getSlug()], UrlGeneratorInterface::ABSOLUTE_URL),
            'related' => $this->blogPosts()->publishedPage(3, 0),
        ]);
    }

    /**
     * One reader, one view.
     *
     * Three things are deliberately not counted:
     *  • a reload in the same session (the session flag),
     *  • a link-preview crawler (WhatsApp, Facebook, Slack — they fetch the
     *    page to build a card, which is not a reader),
     *  • the Landlord admin previewing their own work.
     */
    private function countView(BlogPost $post, Request $request): void
    {
        if ($this->isGranted('ROLE_SUPER_ADMIN')) {
            return;
        }

        $agent = (string) $request->headers->get('User-Agent', '');
        // Link unfurlers are the noisy ones: WhatsApp, Facebook, Slack, Telegram
        // and friends all fetch the page to build a preview card. None of them
        // is a reader, and a marketing number that counts them is a lie.
        if ($agent !== '' && preg_match(
            '/bot|crawl|spider|preview|unfurl|facebookexternalhit|slurp|whatsapp|telegram|slack|discord|linkedin|pinterest|skype|embedly|w3c_validator/i',
            $agent
        ) === 1) {
            return;
        }

        $session = $request->getSession();
        $seen = 'blog_viewed_' . $post->getId();
        if ($session->has($seen)) {
            return;
        }

        $this->blogPosts()->incrementViews((int) $post->getId());
        $session->set($seen, true);

        // Keep the number on this render in step with what was just written.
        $post->setViewedNow();
    }
}