<?php

namespace App\Controller\Landlord;

use App\Entity\Landlord\ApiKey;
use App\Repository\Landlord\ApiKeyRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Issue and revoke machine API keys for the public API.
 *
 * The raw key exists in exactly three places: the browser that created it, the
 * operator's clipboard, and the external system they paste it into. The database
 * only ever holds a SHA-256 hash and a short prefix, so a dump cannot be replayed.
 */
#[Route('/landlord/api-keys', name: 'landlord_api_key_')]
#[IsGranted('ROLE_SUPER_ADMIN')]
class ApiKeyAdminController extends AbstractController
{
    private const SESSION_KEY = 'landlord_new_api_key';

    public function __construct(private readonly ManagerRegistry $registry)
    {
    }

    private function em(): EntityManagerInterface
    {
        return $this->registry->getManager('landlord');
    }

    /** @return ApiKeyRepository */
    private function keys(): ApiKeyRepository
    {
        return $this->em()->getRepository(ApiKey::class);
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        // Shown once after creation. Session, not flash: base.html.twig renders
        // every flash bag before the page body, which would swallow the banner.
        $newKey = $request->getSession()->remove(self::SESSION_KEY);

        return $this->render('landlord/api_key/index.html.twig', [
            'keys' => $this->keys()->findAllOrdered(),
            'newKey' => is_array($newKey) ? $newKey : null,
            'scopes' => ApiKey::SCOPES,
            'endpoint' => $this->generateUrl('api_blog_store', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'readEndpoint' => $this->generateUrl('api_blog_index', [], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('api_key_create', (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Your session expired. Please try again.');

            return $this->redirectToRoute('landlord_api_key_index');
        }

        $name = trim((string) $request->request->get('name', ''));
        /** @var list<string> $scopes */
        $scopes = array_values(array_filter((array) $request->request->all('scopes'), 'is_string'));

        if ($name === '') {
            $this->addFlash('error', 'Give the key a name so you can recognise it later.');

            return $this->redirectToRoute('landlord_api_key_index');
        }

        if (mb_strlen($name) > 100) {
            $this->addFlash('error', 'Key name must be 100 characters or fewer.');

            return $this->redirectToRoute('landlord_api_key_index');
        }

        if ($scopes === []) {
            $this->addFlash('error', 'Select at least one scope.');

            return $this->redirectToRoute('landlord_api_key_index');
        }

        $rawKey = 'edus_lk_' . bin2hex(random_bytes(24));

        $key = (new ApiKey())
            ->setName($name)
            ->setKeyPrefix(substr($rawKey, 0, 12))
            ->setKeyHash(hash('sha256', $rawKey))
            ->setScopes($scopes);

        $em = $this->em();
        $em->persist($key);
        $em->flush();

        // The only time the raw key is ever visible. It is not stored anywhere.
        $request->getSession()->set(self::SESSION_KEY, [
            'name' => $key->getName(),
            'key' => $rawKey,
            'scopes' => $key->getScopes(),
        ]);

        $this->addFlash('success', sprintf('API key "%s" created. Copy it now — it will not be shown again.', $name));

        return $this->redirectToRoute('landlord_api_key_index');
    }

    #[Route('/{id}/revoke', name: 'revoke', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function revoke(ApiKey $key, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('api_key_revoke_' . $key->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Your session expired. Please try again.');

            return $this->redirectToRoute('landlord_api_key_index');
        }

        $key->setIsActive(false);
        $this->em()->flush();

        $this->addFlash('success', sprintf('Key "%s" revoked. Calls using it now fail with 401.', $key->getName()));

        return $this->redirectToRoute('landlord_api_key_index');
    }

    #[Route('/{id}/restore', name: 'restore', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function restore(ApiKey $key, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('api_key_restore_' . $key->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Your session expired. Please try again.');

            return $this->redirectToRoute('landlord_api_key_index');
        }

        $key->setIsActive(true);
        $this->em()->flush();

        $this->addFlash('success', sprintf('Key "%s" restored.', $key->getName()));

        return $this->redirectToRoute('landlord_api_key_index');
    }
}
