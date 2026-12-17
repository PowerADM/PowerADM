<?php

namespace App\EventListener;

use App\Entity\ArrayExpressible;
use App\Entity\Template;
use App\Logging\AuditLogger;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;

#[AsDoctrineListener(event: Events::preRemove, connection: 'default')]
#[AsDoctrineListener(event: Events::preUpdate, connection: 'default')]
#[AsDoctrineListener(event: Events::postPersist, connection: 'default')]
#[AsDoctrineListener(event: Events::postRemove, connection: 'default')]
#[AsDoctrineListener(event: Events::postUpdate, connection: 'default')]
class AuditLogListener {
	private \WeakMap $removed;
	private \WeakMap $changes;

	public function __construct(private AuditLogger $auditLogger) {
		$this->removed = new \WeakMap();
		$this->changes = new \WeakMap();
	}

	public function postPersist(PostPersistEventArgs $args): void {
		$entity = $args->getObject();
		if ($entity instanceof ArrayExpressible) {
			$this->auditLogger->log($entity->toArray(), [], 'CREATE');
		}
	}

	public function preRemove(PreRemoveEventArgs $args): void {
		$entity = $args->getObject();
		if ($entity instanceof ArrayExpressible) {
			$this->removed[$entity] = $entity->toArray();
		}
	}

	public function postRemove(PostRemoveEventArgs $args): void {
		$entity = $args->getObject();
		if (isset($this->removed[$entity])) {
			$this->auditLogger->log($this->removed[$entity], [], 'DELETE');
			unset($this->removed[$entity]);
		}
	}

	public function preUpdate(PreUpdateEventArgs $args): void {
		$entity = $args->getObject();
		if (!$entity instanceof ArrayExpressible) {
			return;
		}

		$changeSet = $args->getEntityChangeSet();
		$fields = match ($entity->toArray()['entityType']) {
			'user' => ['username', 'fullname', 'role'],
			'forwardZone', 'reverseZone' => ['name', 'type', 'serial'],
			'template' => ['name', 'description'],
			'templateRecord' => ['template', 'name', 'type', 'ttl', 'content', 'comment'],
			default => [],
		};
		$changes = array_intersect_key($changeSet, array_flip($fields));
		if (isset($changes['template'])) {
			$changes['template'] = array_map(static fn (?Template $template) => $template?->getId(), $changes['template']);
		}
		if (isset($changeSet['password'])) {
			$changes['passwordChanged'] = true;
		}
		$this->changes[$entity] = $changes;
	}

	public function postUpdate(PostUpdateEventArgs $args): void {
		$entity = $args->getObject();
		if (isset($this->changes[$entity])) {
			$this->auditLogger->log($entity->toArray(), $this->changes[$entity], 'UPDATE');
			unset($this->changes[$entity]);
		}
	}
}
