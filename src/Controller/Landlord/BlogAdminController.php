<?php

namespace App\Controller\Landlord;

use App\Entity\Landlord\BlogPost;
use App\Repository\Landlord\BlogPostRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Blog management for the Edus marketing site.
 *
 * Deliberately mounted at `/landlord/blog` (not `/admin/blog`): this is the
 * Landlord operator's own content, and the URL says so. The landlord firewall
 * pattern in security.yaml covers both prefixes.
 *
 * Everything here reads and writes the **landlord** entity manager. A blog post
 * is not school data, so it must never touch a tenant database.
 */
#[Route('/landlord/blog', name: 'landlord_blog_')]
#[IsGranted('ROLE_SUPER_ADMIN')]
class BlogAdminController extends AbstractController
{
    private const PER_PAGE = 50;

    public function __construct(private readonly ManagerRegistry $registry)
    {
    }

    private function em(): EntityManagerInterface
    {
        return $this->registry->getManager('landlord');
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $q = (string) $request->query->get('q', '');
        $status = (string) $request->query->get('status', '');
        $repository = $this->blogPosts();

        return $this->render('landlord/blog/index.html.twig', [
            'posts' => $repository->forAdmin($q, $status),
            'q' => $q,
            'status' => $status,
            'total' => count($repository->findAll()),
            'stats' => [
                'published' => $repository->countByStatus(BlogPost::STATUS_PUBLISHED),
                'drafts' => $repository->countByStatus(BlogPost::STATUS_DRAFT),
                'views' => $repository->totalViews(),
            ],
            'topPosts' => $repository->mostViewed(3),
        ]);
    }

    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $post = new BlogPost();

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('blog_post_new', (string) $request->request->get('_token'))) {
                $this->addFlash('error', 'Your session expired. Please try again.');

                return $this->redirectToRoute('landlord_blog_new');
            }

            $errors = $this->applyForm($request, $post);
            if ($errors === []) {
                $post->setSource(BlogPost::SOURCE_MANUAL);
                $em = $this->em();
                $em->persist($post);
                $em->flush();

                $this->addFlash('success', sprintf('Post "%s" created.', $post->getTitle()));

                return $this->redirectToRoute('landlord_blog_index');
            }

            foreach ($errors as $error) {
                $this->addFlash('error', $error);
            }
        }

        return $this->render('landlord/blog/form.html.twig', [
            'post' => $post,
            'isNew' => true,
        ]);
    }

    #[Route('/{id}/edit', name: 'edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(BlogPost $post, Request $request): Response
    {
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('blog_post_edit_' . $post->getId(), (string) $request->request->get('_token'))) {
                $this->addFlash('error', 'Your session expired. Please try again.');

                return $this->redirectToRoute('landlord_blog_edit', ['id' => $post->getId()]);
            }

            $errors = $this->applyForm($request, $post);
            if ($errors === []) {
                $post->touch();
                $this->em()->flush();

                $this->addFlash('success', sprintf('Post "%s" saved.', $post->getTitle()));

                return $this->redirectToRoute('landlord_blog_index');
            }

            foreach ($errors as $error) {
                $this->addFlash('error', $error);
            }
        }

        return $this->render('landlord/blog/form.html.twig', [
            'post' => $post,
            'isNew' => false,
        ]);
    }

    #[Route('/{id}/publish', name: 'toggle', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function toggle(BlogPost $post, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('blog_post_publish_' . $post->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Your session expired. Please try again.');

            return $this->redirectToRoute('landlord_blog_index');
        }

        $post->setStatus($post->isPublished() ? BlogPost::STATUS_DRAFT : BlogPost::STATUS_PUBLISHED);
        $post->touch();
        $this->em()->flush();

        $this->addFlash('success', $post->isPublished()
            ? sprintf('"%s" is now live at /blog/%s.', $post->getTitle(), $post->getSlug())
            : sprintf('"%s" has been unpublished.', $post->getTitle()));

        return $this->redirectToRoute('landlord_blog_index');
    }

    #[Route('/{id}/delete', name: 'delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(BlogPost $post, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('blog_post_delete_' . $post->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Your session expired. Please try again.');

            return $this->redirectToRoute('landlord_blog_index');
        }

        $title = $post->getTitle();
        $em = $this->em();
        $em->remove($post);
        $em->flush();

        $this->addFlash('success', sprintf('Post "%s" deleted.', $title));

        return $this->redirectToRoute('landlord_blog_index');
    }

    private function blogPosts(): BlogPostRepository
    {
        /** @var BlogPostRepository $repo */
        $repo = $this->em()->getRepository(BlogPost::class);

        return $repo;
    }

    /**
     * Copy the submitted fields onto the entity, enforcing the same required
     * set the API enforces, and return a list of human-readable errors.
     *
     * @return list<string>
     */
    private function applyForm(Request $request, BlogPost $post): array
    {
        $title = trim((string) $request->request->get('title', ''));
        $slug = trim((string) $request->request->get('slug', ''));
        $excerpt = trim((string) $request->request->get('excerpt', ''));
        $metaDescription = trim((string) $request->request->get('meta_description', ''));
        $primaryKeyword = trim((string) $request->request->get('primary_keyword', ''));
        $htmlBody = (string) $request->request->get('html_body', '');
        $coverImageUrl = trim((string) $request->request->get('cover_image_url', ''));
        $status = (string) $request->request->get('status', BlogPost::STATUS_DRAFT);

        $errors = [];

        if ($title === '') {
            $errors[] = 'Title is required.';
        } elseif (mb_strlen($title) > 255) {
            $errors[] = 'Title must be 255 characters or fewer.';
        }

        if ($metaDescription === '') {
            $errors[] = 'Meta description is required (SEO).';
        } elseif (mb_strlen($metaDescription) > 320) {
            $errors[] = 'Meta description must be 320 characters or fewer.';
        }

        if ($primaryKeyword === '') {
            $errors[] = 'Primary keyword is required (SEO).';
        } elseif (mb_strlen($primaryKeyword) > 140) {
            $errors[] = 'Primary keyword must be 140 characters or fewer.';
        }

        if (trim(strip_tags($htmlBody)) === '') {
            $errors[] = 'The article body cannot be empty.';
        }

        if ($excerpt !== '' && mb_strlen($excerpt) > 500) {
            $errors[] = 'Excerpt must be 500 characters or fewer.';
        }

        if ($coverImageUrl !== '' && !filter_var($coverImageUrl, FILTER_VALIDATE_URL)) {
            $errors[] = 'Cover image URL must be a full URL (https://…).';
        }

        $slug = $slug !== '' ? $this->slugify($slug) : $this->slugify($title);

        if ($slug === '') {
            $errors[] = 'Slug is required.';
        } elseif ($this->blogPosts()->slugTaken($slug, $post->getId())) {
            $errors[] = sprintf('The slug "%s" is already used by another post.', $slug);
        }

        if ($errors !== []) {
            return $errors;
        }

        $post->setTitle($title)
            ->setSlug($slug)
            ->setExcerpt($excerpt !== '' ? $excerpt : null)
            ->setMetaDescription($metaDescription)
            ->setPrimaryKeyword($primaryKeyword)
            ->setHtmlBody($htmlBody)
            ->setCoverImageUrl($coverImageUrl !== '' ? $coverImageUrl : null)
            ->setStatus($status === BlogPost::STATUS_PUBLISHED ? BlogPost::STATUS_PUBLISHED : BlogPost::STATUS_DRAFT);

        return [];
    }

    private function slugify(string $value): string
    {
        $value = trim(mb_strtolower($value));
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT', $value);
        if ($ascii !== false && $ascii !== '') {
            $value = mb_strtolower($ascii);
        }

        $value = preg_replace('/[^a-z0-9]+/', '-', $value) ?? '';
        $value = trim($value, '-');

        return mb_substr($value, 0, 190);
    }
}
