<?php

declare(strict_types=1);

namespace App\Migrations\Landlord;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261202181724 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE blog_post (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(255) NOT NULL, slug VARCHAR(190) NOT NULL, excerpt VARCHAR(500) DEFAULT NULL, meta_description VARCHAR(320) NOT NULL, primary_keyword VARCHAR(140) NOT NULL, html_body LONGTEXT NOT NULL, cover_image_url VARCHAR(255) DEFAULT NULL, social_metadata JSON DEFAULT NULL, video_script JSON DEFAULT NULL, status VARCHAR(20) DEFAULT \'draft\' NOT NULL, source VARCHAR(20) DEFAULT \'manual\' NOT NULL, published_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, INDEX idx_blog_post_status_published (status, published_at), UNIQUE INDEX uniq_blog_post_slug (slug), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE landlord_api_key (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(100) NOT NULL, key_prefix VARCHAR(16) NOT NULL, key_hash VARCHAR(64) NOT NULL, scopes JSON NOT NULL, is_active TINYINT DEFAULT 1 NOT NULL, last_used_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, UNIQUE INDEX uniq_landlord_api_key_hash (key_hash), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('ALTER TABLE plan CHANGE free_credit_amount free_credit_amount NUMERIC(10, 2) DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE school CHANGE wallet_balance wallet_balance NUMERIC(12, 2) DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE blog_post');
        $this->addSql('DROP TABLE landlord_api_key');
        $this->addSql('ALTER TABLE plan CHANGE free_credit_amount free_credit_amount NUMERIC(10, 2) DEFAULT \'0.00\' NOT NULL');
        $this->addSql('ALTER TABLE school CHANGE wallet_balance wallet_balance NUMERIC(12, 2) DEFAULT \'0.00\' NOT NULL');
    }
}
