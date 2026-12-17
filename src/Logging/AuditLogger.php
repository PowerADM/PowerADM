<?php

namespace App\Logging;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Bundle\SecurityBundle\Security;

class AuditLogger {
	public function __construct(private Connection $connection, private Security $security) {
	}

	public function log(array $entity, array $change, string $action): void {
		$user = $this->security->getUser();
		$userId = $user instanceof User ? $user->getId() : null;
		if ($action === 'DELETE' && $entity['entityType'] === 'user' && $entity['id'] === $userId) {
			$userId = null;
		}

		// Doctrine lifecycle callbacks already run inside the entity's transaction.
		$this->connection->insert('audit_log', [
			'action' => $action,
			'entity' => $entity,
			'change_set' => $change,
			'created' => new \DateTimeImmutable(),
			'user_id' => $userId,
		], [
			'entity' => Types::JSON,
			'change_set' => Types::JSON,
			'created' => Types::DATETIME_IMMUTABLE,
			'user_id' => Types::INTEGER,
		]);
	}
}
