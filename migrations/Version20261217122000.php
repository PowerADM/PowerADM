<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217122000 extends AbstractMigration {
	public function getDescription(): string {
		return 'Create the initial PowerADM schema.';
	}

	public function isTransactional(): bool {
		return false;
	}

	public function up(Schema $schema): void {
		$this->addSql('CREATE TABLE user (
			id INT AUTO_INCREMENT NOT NULL,
			username VARCHAR(180) NOT NULL,
			role VARCHAR(255) NOT NULL,
			password VARCHAR(255) DEFAULT NULL,
			fullname VARCHAR(255) DEFAULT NULL,
			oidc_identity VARCHAR(64) DEFAULT NULL,
			UNIQUE INDEX UNIQ_IDENTIFIER_USERNAME (username),
			UNIQUE INDEX UNIQ_USER_OIDC_IDENTITY (oidc_identity),
			PRIMARY KEY (id)
		) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
		$this->addSql('CREATE TABLE forward_zone (
			id INT AUTO_INCREMENT NOT NULL,
			name VARCHAR(255) NOT NULL,
			type VARCHAR(8) NOT NULL,
			serial INT DEFAULT NULL,
			PRIMARY KEY (id)
		) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
		$this->addSql('CREATE TABLE reverse_zone (
			id INT AUTO_INCREMENT NOT NULL,
			name VARCHAR(255) NOT NULL,
			type VARCHAR(8) NOT NULL,
			serial INT DEFAULT NULL,
			PRIMARY KEY (id)
		) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
		$this->addSql('CREATE TABLE template (
			id INT AUTO_INCREMENT NOT NULL,
			name VARCHAR(255) NOT NULL,
			description LONGTEXT DEFAULT NULL,
			UNIQUE INDEX UNIQ_IDENTIFIER_NAME (name),
			PRIMARY KEY (id)
		) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
		$this->addSql('CREATE TABLE template_record (
			id INT AUTO_INCREMENT NOT NULL,
			template_id INT NOT NULL,
			name VARCHAR(255) NOT NULL,
			ttl INT NOT NULL,
			type VARCHAR(255) NOT NULL,
			content LONGTEXT NOT NULL,
			comment LONGTEXT DEFAULT NULL,
			INDEX IDX_90DC96635DA0FB8 (template_id),
			PRIMARY KEY (id),
			CONSTRAINT FK_90DC96635DA0FB8 FOREIGN KEY (template_id) REFERENCES template (id)
		) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
		$this->addSql('CREATE TABLE audit_log (
			id INT AUTO_INCREMENT NOT NULL,
			user_id INT DEFAULT NULL,
			created DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\',
			change_set JSON NOT NULL COMMENT \'(DC2Type:json)\',
			entity JSON NOT NULL COMMENT \'(DC2Type:json)\',
			action VARCHAR(32) NOT NULL,
			INDEX IDX_F6E1C0F5A76ED395 (user_id),
			PRIMARY KEY (id),
			CONSTRAINT FK_F6E1C0F5A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL
		) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
		$this->addSql('CREATE TABLE user_forward_zone (
			user_id INT NOT NULL,
			forward_zone_id INT NOT NULL,
			INDEX IDX_561B81A8A76ED395 (user_id),
			INDEX IDX_561B81A8B0BC5D7 (forward_zone_id),
			PRIMARY KEY (user_id, forward_zone_id),
			CONSTRAINT FK_561B81A8A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE,
			CONSTRAINT FK_561B81A8B0BC5D7 FOREIGN KEY (forward_zone_id) REFERENCES forward_zone (id) ON DELETE CASCADE
		) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
		$this->addSql('CREATE TABLE user_reverse_zone (
			user_id INT NOT NULL,
			reverse_zone_id INT NOT NULL,
			INDEX IDX_AF682BFBA76ED395 (user_id),
			INDEX IDX_AF682BFBF8152122 (reverse_zone_id),
			PRIMARY KEY (user_id, reverse_zone_id),
			CONSTRAINT FK_AF682BFBA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE,
			CONSTRAINT FK_AF682BFBF8152122 FOREIGN KEY (reverse_zone_id) REFERENCES reverse_zone (id) ON DELETE CASCADE
		) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
	}

	public function down(Schema $schema): void {
		$this->addSql('DROP TABLE user_reverse_zone');
		$this->addSql('DROP TABLE user_forward_zone');
		$this->addSql('DROP TABLE audit_log');
		$this->addSql('DROP TABLE template_record');
		$this->addSql('DROP TABLE template');
		$this->addSql('DROP TABLE reverse_zone');
		$this->addSql('DROP TABLE forward_zone');
		$this->addSql('DROP TABLE user');
	}
}
