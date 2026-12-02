<?php

namespace App\Entity\Landlord;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use App\Repository\Landlord\BlogPostRepository;

/**
 * An article on the Edus marketing site.
 *
 * Lives on the **landlord** entity manager: a blog post belongs to Edus, not to
 * any one school, so it must never be written into a tenant database.
 *
 * Two writers exist — a human in the Landlord admin (`source = 'manual'`) and the
 * external Marketing Orchestrator through `POST /api/v1/blog` (`source = 'api'`).
 * The source badge is what tells the operator which one they are looking at.
 */
#[ORM\Entity(repositoryClass: BlogPostRepository::class)]
#[ORM\Table(name: 'blog_post')]
#[ORM\UniqueConstraint(name: 'uniq_blog_post_slug', columns: ['slug'])]
#[ORM\Index(name: 'idx_blog_post_status_published', columns: ['status', 'published_at'])]
class BlogPost
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_PUBLISHED = 'published';

    public const SOURCE_MANUAL = 'manual';
    public const SOURCE_API = 'api';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private string $title = '';

    /** The public URL segment. 190 chars so the unique index fits a utf8mb4 key. */
    #[ORM\Column(length: 190)]
    private string $slug = '';

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $excerpt = null;

    #[ORM\Column(name: 'meta_description', length: 320)]
    private string $metaDescription = '';

    #[ORM\Column(name: 'primary_keyword', length: 140)]
    private string $primaryKeyword = '';

    #[ORM\Column(name: 'html_body', type: Types::TEXT)]
    private string $htmlBody = '';

    #[ORM\Column(name: 'cover_image_url', length: 255, nullable: true)]
    private ?string $coverImageUrl = null;

    /**
     * Captions the Marketing Orchestrator generated for Facebook / YouTube /
     * TikTok. Shape is owned by the caller, so it is stored verbatim and only
     * displayed — never trusted as markup.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(name: 'social_metadata', type: Types::JSON, nullable: true)]
    private ?array $socialMetadata = null;

    /**
     * The generated 60-second video script, one entry per scene.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(name: 'video_script', type: Types::JSON, nullable: true)]
    private ?array $videoScript = null;

    #[ORM\Column(length: 20, options: ['default' => self::STATUS_DRAFT])]
    private string $status = self::STATUS_DRAFT;

    #[ORM\Column(length: 20, options: ['default' => self::SOURCE_MANUAL])]
    private string $source = self::SOURCE_MANUAL;

    #[ORM\Column(name: 'published_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    /**
     * How many times the public article page has been opened.
     *
     * Counted server-side and de-duplicated per session (see HomeController),
     * so a refresh is not a reader. Landlord admins previewing the page are not
     * counted either — a marketing number the operator inflates by looking at
     * it is worse than no number at all.
     */
    #[ORM\Column(name: 'view_count', options: ['default' => 0])]
    private int $viewCount = 0;

    #[ORM\Column(name: 'last_viewed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastViewedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }

    public function getTitle(): string { return $this->title; }
    public function setTitle(string $title): static { $this->title = $title; return $this; }

    public function getSlug(): string { return $this->slug; }
    public function setSlug(string $slug): static { $this->slug = $slug; return $this; }

    public function getExcerpt(): ?string { return $this->excerpt; }
    public function setExcerpt(?string $excerpt): static { $this->excerpt = $excerpt; return $this; }

    public function getMetaDescription(): string { return $this->metaDescription; }
    public function setMetaDescription(string $metaDescription): static { $this->metaDescription = $metaDescription; return $this; }

    public function getPrimaryKeyword(): string { return $this->primaryKeyword; }
    public function setPrimaryKeyword(string $primaryKeyword): static { $this->primaryKeyword = $primaryKeyword; return $this; }

    public function getHtmlBody(): string { return $this->htmlBody; }
    public function setHtmlBody(string $htmlBody): static { $this->htmlBody = $htmlBody; return $this; }

    public function getCoverImageUrl(): ?string { return $this->coverImageUrl; }
    public function setCoverImageUrl(?string $coverImageUrl): static { $this->coverImageUrl = $coverImageUrl; return $this; }

    /** @return array<string, mixed>|null */
    public function getSocialMetadata(): ?array { return $this->socialMetadata; }

    /** @param array<string, mixed>|null $socialMetadata */
    public function setSocialMetadata(?array $socialMetadata): static { $this->socialMetadata = $socialMetadata; return $this; }

    /** @return array<string, mixed>|null */
    public function getVideoScript(): ?array { return $this->videoScript; }

    /** @param array<string, mixed>|null $videoScript */
    public function setVideoScript(?array $videoScript): static { $this->videoScript = $videoScript; return $this; }

    public function getStatus(): string { return $this->status; }

    public function setStatus(string $status): static
    {
        $this->status = $status === self::STATUS_PUBLISHED ? self::STATUS_PUBLISHED : self::STATUS_DRAFT;

        // Publishing stamps the date once. Unpublishing keeps it, so the history
        // of when the article first went live is not lost, and re-publishing
        // does not move it to the top of the "most recent" list.
        if ($this->status === self::STATUS_PUBLISHED && $this->publishedAt === null) {
            $this->publishedAt = new \DateTimeImmutable();
        }

        return $this;
    }

    public function isPublished(): bool { return $this->status === self::STATUS_PUBLISHED; }

    public function getSource(): string { return $this->source; }

    public function setSource(string $source): static
    {
        $this->source = $source === self::SOURCE_API ? self::SOURCE_API : self::SOURCE_MANUAL;

        return $this;
    }

    public function isApiSourced(): bool { return $this->source === self::SOURCE_API; }

    public function getPublishedAt(): ?\DateTimeImmutable { return $this->publishedAt; }
    public function setPublishedAt(?\DateTimeImmutable $publishedAt): static { $this->publishedAt = $publishedAt; return $this; }

    public function getViewCount(): int { return $this->viewCount; }
    public function getLastViewedAt(): ?\DateTimeImmutable { return $this->lastViewedAt; }

    /** Reflect the counter this request just incremented, for the current render. */
    public function setViewedNow(): static
    {
        $this->viewCount++;
        $this->lastViewedAt = new \DateTimeImmutable();

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function setCreatedAt(\DateTimeImmutable $createdAt): static { $this->createdAt = $createdAt; return $this; }

    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }

    public function touch(): static
    {
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }
}
