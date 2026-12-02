<?php

namespace App\Controller\Api;

use App\Entity\Landlord\ApiKey;
use App\Entity\Landlord\BlogPost;
use App\Repository\Landlord\ApiKeyRepository;
use App\Repository\Landlord\BlogPostRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Public JSON API for the external Marketing Orchestrator.
 *
 * Deliberately outside every session firewall: the credential is the API key in
 * the `X-API-Key` header (or `Authorization: Bearer …`). There is no CSRF token
 * and no login redirect — a machine that is not signed in must get JSON back,
 * never an HTML login page.
 *
 * Only the landlord database is touched.
 */
#[Route('/api/v1/blog', name: 'api_blog_')]
class LandlordBlogApiController extends AbstractController
{
    private const MAX_LIST = 50;

    public function __construct(private readonly ManagerRegistry $registry)
    {
    }

    private function em(): EntityManagerInterface
    {
        return $this->registry->getManager('landlord');
    }

    /** @return BlogPostRepository */
    private function posts(): BlogPostRepository
    {
        return $this->em()->getRepository(BlogPost::class);
    }

    /** @return ApiKeyRepository */
    private function keys(): ApiKeyRepository
    {
        return $this->em()->getRepository(ApiKey::class);
    }

    /**
     * Create or update a post. Idempotent by slug, so the orchestrator can
     * retry a failed call without duplicating the article.
     */
    #[Route('', name: 'store', methods: ['POST'])]
    public function store(Request $request): JsonResponse
    {
        $key = $this->authenticate($request, ApiKey::SCOPE_BLOG_WRITE);
        if ($key instanceof JsonResponse) {
            return $key;
        }

        $payload = json_decode((string) $request->getContent(), true);
        if (!is_array($payload)) {
            return $this->json(['error' => 'Request body must be a JSON object.'], 400);
        }

        $errors = [];
        foreach (['title', 'slug', 'meta_description', 'primary_keyword', 'html_body'] as $field) {
            if (!isset($payload[$field]) || !is_string($payload[$field]) || trim($payload[$field]) === '') {
                $errors[$field] = 'This field is required.';
            }
        }

        $status = strtolower((string) ($payload['status'] ?? BlogPost::STATUS_DRAFT));
        if (!in_array($status, [BlogPost::STATUS_DRAFT, BlogPost::STATUS_PUBLISHED], true)) {
            $errors['status'] = 'Must be "draft" or "published".';
        }

        foreach (['social_captions', 'video_script'] as $arrayField) {
            if (isset($payload[$arrayField]) && !is_array($payload[$arrayField])) {
                $errors[$arrayField] = 'Must be an array/object.';
            }
        }

        if (isset($payload['excerpt']) && $payload['excerpt'] !== null && !is_string($payload['excerpt'])) {
            $errors['excerpt'] = 'Must be a string.';
        }

        if (isset($payload['cover_image_url']) && $payload['cover_image_url'] !== null && !is_string($payload['cover_image_url'])) {
            $errors['cover_image_url'] = 'Must be a string.';
        }

        if ($errors !== []) {
            return $this->json(['error' => 'Validation failed.', 'fields' => $errors], 422);
        }

        $slug = trim((string) $payload['slug']);
        $post = $this->posts()->findOneBy(['slug' => $slug]);
        $created = false;

        if ($post === null) {
            $post = (new BlogPost())
                ->setSlug($slug)
                ->setSource(BlogPost::SOURCE_API);
            $this->em()->persist($post);
            $created = true;
        }

        $post->setTitle(trim((string) $payload['title']))
            ->setMetaDescription(trim((string) $payload['meta_description']))
            ->setPrimaryKeyword(trim((string) $payload['primary_keyword']))
            ->setHtmlBody((string) $payload['html_body'])
            ->setExcerpt(isset($payload['excerpt']) && trim((string) $payload['excerpt']) !== ''
                ? trim((string) $payload['excerpt'])
                : null)
            ->setCoverImageUrl(isset($payload['cover_image_url']) && trim((string) $payload['cover_image_url']) !== ''
                ? trim((string) $payload['cover_image_url'])
                : null)
            ->setSocialMetadata(isset($payload['social_captions']) ? $payload['social_captions'] : null)
            ->setVideoScript(isset($payload['video_script']) ? $payload['video_script'] : null)
            ->setStatus($status);

        // A published post must always have a date — the public index sorts on it
        // and the sitemap needs a <lastmod>. setStatus() stamps the first one;
        // this covers an explicit "published" without a prior draft.
        if ($status === BlogPost::STATUS_PUBLISHED && $post->getPublishedAt() === null) {
            $post->setPublishedAt(new \DateTimeImmutable());
        }

        $post->touch();
        $this->em()->flush();

        return $this->json([
            'id' => $post->getId(),
            'slug' => $post->getSlug(),
            'status' => $post->getStatus(),
            'url' => $this->generateUrl('home_blog_show', ['slug' => $post->getSlug()], UrlGeneratorInterface::ABSOLUTE_URL),
        ], $created ? 201 : 200);
    }

    /**
     * The 50 most recent posts, newest first — enough for the orchestrator to
     * audit what it has published without paginating.
     */
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $key = $this->authenticate($request, ApiKey::SCOPE_BLOG_READ);
        if ($key instanceof JsonResponse) {
            return $key;
        }

        $rows = [];
        foreach ($this->posts()->recentForApi(self::MAX_LIST) as $post) {
            $rows[] = [
                'id' => $post->getId(),
                'title' => $post->getTitle(),
                'slug' => $post->getSlug(),
                'primary_keyword' => $post->getPrimaryKeyword(),
                'status' => $post->getStatus(),
                'url' => $this->generateUrl('home_blog_show', ['slug' => $post->getSlug()], UrlGeneratorInterface::ABSOLUTE_URL),
                'published_at' => $post->getPublishedAt()?->format(\DATE_ATOM),
            ];
        }

        return $this->json(['count' => count($rows), 'data' => $rows]);
    }

    /**
     * Resolve the key and check the scope, or return the 401/403 response.
     *
     * @return ApiKey|JsonResponse
     */
    private function authenticate(Request $request, string $scope): ApiKey|JsonResponse
    {
        $token = $this->tokenFrom($request);
        if ($token === null) {
            return $this->json(['error' => 'Invalid or revoked API key'], 401);
        }

        $key = $this->keys()->findActiveByHash(hash('sha256', $token));
        if ($key === null) {
            return $this->json(['error' => 'Invalid or revoked API key'], 401);
        }

        if (!$key->hasScope($scope)) {
            return $this->json([
                'error' => sprintf('This key does not have the "%s" scope.', $scope),
            ], 403);
        }

        $key->setLastUsedAt(new \DateTimeImmutable());
        $this->em()->flush();

        return $key;
    }

    private function tokenFrom(Request $request): ?string
    {
        $header = trim((string) $request->headers->get('X-API-Key', ''));
        if ($header !== '') {
            return $header;
        }

        $authorization = (string) $request->headers->get('Authorization', '');
        if (preg_match('/^Bearer\s+(.+)$/i', trim($authorization), $m) === 1) {
            return trim($m[1]);
        }

        return null;
    }
}
