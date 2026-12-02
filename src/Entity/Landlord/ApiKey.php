<?php

namespace App\Entity\Landlord;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use App\Repository\Landlord\ApiKeyRepository;

/**
 * A machine credential for the public API, issued from the Landlord admin.
 *
 * The raw key is shown **once**, at creation. Only its SHA-256 hash and a short
 * display prefix are stored, so a database dump cannot be replayed as a live
 * credential — the same reasoning as a password reset token.
 *
 * Lives on the landlord entity manager: the external caller is Edus's own
 * marketing automation, not a school.
 */
#[ORM\Entity(repositoryClass: ApiKeyRepository::class)]
#[ORM\Table(name: 'landlord_api_key')]
#[ORM\UniqueConstraint(name: 'uniq_landlord_api_key_hash', columns: ['key_hash'])]
class ApiKey
{
    public const SCOPE_BLOG_WRITE = 'blog:write';
    public const SCOPE_BLOG_READ = 'blog:read';

    /** Every scope the UI may grant. An unknown scope can never be issued. */
    public const SCOPES = [self::SCOPE_BLOG_WRITE, self::SCOPE_BLOG_READ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100)]
    private string $name = '';

    /** First characters of the key, e.g. `edus_lk_9a4f` — enough to identify it. */
    #[ORM\Column(name: 'key_prefix', length: 16)]
    private string $keyPrefix = '';

    /** SHA-256 of the full key, lowercase hex. 64 chars. */
    #[ORM\Column(name: 'key_hash', length: 64)]
    private string $keyHash = '';

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $scopes = [];

    #[ORM\Column(name: 'is_active', options: ['default' => true])]
    private bool $isActive = true;

    #[ORM\Column(name: 'last_used_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }

    public function getName(): string { return $this->name; }
    public function setName(string $name): static { $this->name = $name; return $this; }

    public function getKeyPrefix(): string { return $this->keyPrefix; }
    public function setKeyPrefix(string $keyPrefix): static { $this->keyPrefix = $keyPrefix; return $this; }

    public function getKeyHash(): string { return $this->keyHash; }
    public function setKeyHash(string $keyHash): static { $this->keyHash = $keyHash; return $this; }

    /** @return list<string> */
    public function getScopes(): array { return $this->scopes; }

    /** @param list<string> $scopes */
    public function setScopes(array $scopes): static
    {
        $this->scopes = array_values(array_intersect(self::SCOPES, $scopes));

        return $this;
    }

    public function hasScope(string $scope): bool { return in_array($scope, $this->scopes, true); }

    public function isActive(): bool { return $this->isActive; }
    public function setIsActive(bool $isActive): static { $this->isActive = $isActive; return $this; }

    public function getLastUsedAt(): ?\DateTimeImmutable { return $this->lastUsedAt; }
    public function setLastUsedAt(?\DateTimeImmutable $lastUsedAt): static { $this->lastUsedAt = $lastUsedAt; return $this; }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function setCreatedAt(\DateTimeImmutable $createdAt): static { $this->createdAt = $createdAt; return $this; }
}
