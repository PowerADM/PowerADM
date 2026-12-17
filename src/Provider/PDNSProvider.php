<?php

namespace App\Provider;

use App\Entity\ForwardZone;
use App\Entity\ReverseZone;
use App\Repository\ForwardZoneRepository;
use App\Repository\ReverseZoneRepository;
use Doctrine\ORM\EntityManagerInterface;
use Exonet\Powerdns\Connector;
use Exonet\Powerdns\Powerdns;
use Exonet\Powerdns\Resources\Comment;
use Exonet\Powerdns\Resources\Record;
use Exonet\Powerdns\Resources\ResourceRecord;
use Exonet\Powerdns\Resources\Zone as ZoneResource;
use Exonet\Powerdns\Zone;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class PDNSProvider {
	private Powerdns $pdns;

	public function __construct(private ForwardZoneRepository $forwardZoneRepository, private ReverseZoneRepository $reverseZoneRepository, private EntityManagerInterface $entityManager, private HttpClientInterface $httpClient) {
		$this->pdns = new Powerdns($_ENV['PDNS_API_URL'], $_ENV['PDNS_API_KEY']);
	}

	public function get(): Powerdns {
		return $this->pdns;
	}

	public function getConnector(): Connector {
		return new Connector($this->pdns);
	}

	public function resourceRecordsToSingleRecords(array $resourceRecords, string $zone): array {
		$records = [];
		foreach ($resourceRecords as $resourceRecord) {
			$name = $resourceRecord->getName();
			$version = $this->rrsetVersion($resourceRecord);
			$comment = $this->rrsetComment($resourceRecord);
			$displayName = $name === $zone ? '@' : (str_ends_with($name, '.'.$zone) ? substr($name, 0, -\strlen($zone) - 1) : $name);
			foreach ($resourceRecord->getRecords() as $record) {
				$records[] = [
					'displayName' => $displayName,
					'name' => $name,
					'type' => $resourceRecord->getType(),
					'ttl' => $resourceRecord->getTtl(),
					'content' => $record->getContent(),
					'comment' => $comment,
					'version' => $version,
				];
			}
		}

		return $this->sortRecords($records);
	}

	public function sortRecords(array $records, array $orderBy = ['displayName', 'type', 'content']): array {
		usort($records, function ($a, $b) use ($orderBy) {
			foreach ($orderBy as $key) {
				if ($a[$key] === $b[$key]) {
					continue;
				}

				return $a[$key] <=> $b[$key];
			}

			return 0;
		});

		return $records;
	}

	public function syncZoneFromPDNS(ForwardZone|ReverseZone $zone, ZoneResource $resource): void {
		$zone->setType($resource->getKind())
			 ->setSerial($resource->getSerial())
		;
		$this->entityManager->persist($zone);
		$this->entityManager->flush();
	}

	public function syncZonesFromPDNS(bool $forward = true): void {
		$this->withZoneInventoryLock(fn () => $this->reconcileZones($forward));
	}

	public function withZoneInventoryLock(callable $operation): void {
		$connection = $this->entityManager->getConnection();
		// Share the lock across workers, and scope it to this PowerADM database.
		$lock = 'poweradm-zones:'.md5($connection->getDatabase() ?? '');
		if ((int) $connection->fetchOne('SELECT GET_LOCK(?, 10)', [$lock]) !== 1) {
			throw new ServiceUnavailableHttpException(5, 'The zone list is being updated. Try again shortly.');
		}
		try {
			$operation();
		} finally {
			$connection->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
		}
	}

	public function withExistingZone(ForwardZone|ReverseZone $zone, callable $operation): void {
		$connection = $this->entityManager->getConnection();
		$table = $zone instanceof ForwardZone ? 'forward_zone' : 'reverse_zone';
		$connection->transactional(function () use ($connection, $table, $zone, $operation): void {
			// Serialize DNS changes and deletion of the same zone across PowerADM workers.
			if ($connection->fetchOne("SELECT id FROM $table WHERE id = ? FOR UPDATE", [$zone->getId()]) === false) {
				throw new NotFoundHttpException('Zone not found.');
			}
			$operation();
		});
	}

	private function reconcileZones(bool $forward): void {
		$repository = $forward ? $this->forwardZoneRepository : $this->reverseZoneRepository;
		$localZones = [];
		foreach ($repository->findAll() as $localZone) {
			$localZones[strtolower($localZone->getName())][] = $localZone;
		}

		// The SDK treats an invalid or empty response body as an empty inventory.
		// Validate the full response before using absence as a reason to remove grants.
		$config = $this->pdns->getConfig();
		$url = \sprintf('%s:%d/api/v1/servers/%s/zones?dnssec=true', rtrim($config['host'], '/'), $config['port'], $config['server']);
		$response = $this->httpClient->request('GET', $url, [
			'headers' => ['X-API-Key' => $config['apiKey'], 'Accept' => 'application/json'],
			'max_redirects' => 0,
			'timeout' => 10,
		]);
		$zones = json_decode($response->getContent(), flags: \JSON_THROW_ON_ERROR);
		if (!\is_array($zones)) {
			throw new \UnexpectedValueException('PowerDNS did not return a zone inventory.');
		}
		$inventory = [];
		foreach ($zones as $zone) {
			if (!\is_string($zone->name ?? null) || $zone->name === '' || !str_ends_with($zone->name, '.') || !\is_string($zone->kind ?? null)) {
				throw new \UnexpectedValueException('PowerDNS returned an invalid zone inventory entry.');
			}
			$name = strtolower($zone->name);
			$isReverse = $name === 'in-addr.arpa.' || $name === 'ip6.arpa.'
				|| str_ends_with($name, '.in-addr.arpa.') || str_ends_with($name, '.ip6.arpa.');
			if ($forward === $isReverse) {
				continue;
			}

			$inventory[$name] = $zone;
		}

		// Apply changes only after the entire upstream inventory has been read successfully.
		foreach ($inventory as $name => $resource) {
			$matchingZones = $localZones[$name] ?? [($forward ? new ForwardZone() : new ReverseZone())->setName($resource->name)];
			foreach ($matchingZones as $localZone) {
				$localZone->setType($resource->kind);
				if (\is_int($resource->serial ?? null)) {
					$localZone->setSerial($resource->serial);
				}
				$this->entityManager->persist($localZone);
			}
			unset($localZones[$name]);
		}

		foreach ($localZones as $missingZones) {
			foreach ($missingZones as $missingZone) {
				$this->entityManager->remove($missingZone);
			}
		}
		$this->entityManager->flush();
	}

	public function createRecord(Zone $zone, array $record, string $actor): array {
		$record['name'] = $this->ownerName($zone->getCanonicalName(), $record['name']);
		$rrset = $this->withRecord($zone, $record, $actor);
		$this->patch($zone, [$rrset]);

		return $this->auditRecord($rrset, $record['content'], false);
	}

	public function deleteRecord(Zone $zone, array $record): array {
		$record['name'] = $this->ownerName($zone->getCanonicalName(), $record['name']);
		[$rrset, $index] = $this->existingRecord($zone, $record);
		$before = $this->auditRecord($rrset, $record['content'], $rrset->getRecords()[$index]->isDisabled());
		$this->patch($zone, [$this->withoutRecord($rrset, $index)]);

		return $before;
	}

	public function updateRecord(Zone $zone, array $oldRecord, array $newRecord, string $actor): array {
		$oldRecord['name'] = $this->ownerName($zone->getCanonicalName(), $oldRecord['name']);
		$newRecord['name'] = $this->ownerName($zone->getCanonicalName(), $newRecord['name']);
		[$rrset, $index] = $this->existingRecord($zone, $oldRecord);
		$records = $rrset->getRecords();
		$disabled = $records[$index]->isDisabled();
		$before = $this->auditRecord($rrset, $oldRecord['content'], $disabled);
		if ($oldRecord['name'] !== $newRecord['name'] || $oldRecord['type'] !== $newRecord['type']) {
			$replacement = $this->withRecord($zone, $newRecord, $actor, $disabled);
			$this->patch($zone, [$this->withoutRecord($rrset, $index), $replacement]);

			return [$before, $this->auditRecord($replacement, $newRecord['content'], $disabled)];
		}

		foreach ($records as $recordIndex => $record) {
			if ($recordIndex !== $index && $record->getContent() === $newRecord['content']) {
				throw new ConflictHttpException('That record already exists.');
			}
		}
		$records[$index]->setContent($newRecord['content']);
		$rrset->setRecords($records)->setTtl($newRecord['ttl']);
		$this->applyComment($rrset, $newRecord['comment'], $actor);
		$this->patch($zone, [$rrset]);

		return [$before, $this->auditRecord($rrset, $newRecord['content'], $disabled)];
	}

	public function templateRrsets(string $zone, iterable $records, string $actor): array {
		$rrsets = [];
		foreach ($records as $record) {
			$name = $this->ownerName($zone, $record->getName());
			$key = $name.' '.$record->getType();
			$rrsets[$key] ??= ['name' => $name, 'type' => $record->getType(), 'ttl' => $record->getTtl(), 'records' => [], 'comments' => []];
			if ($rrsets[$key]['ttl'] !== $record->getTtl()) {
				throw new UnprocessableEntityHttpException('Records in the same template RRset must have the same TTL.');
			}
			$rrsets[$key]['records'][$record->getContent()] = ['content' => $record->getContent(), 'disabled' => false];
			if ($record->getComment() !== null && $record->getComment() !== '') {
				$rrsets[$key]['comments'][$record->getComment()] = ['content' => $record->getComment(), 'account' => $actor, 'modified_at' => time()];
			}
		}
		foreach ($rrsets as &$rrset) {
			$rrset['records'] = array_values($rrset['records']);
			$rrset['comments'] = array_values($rrset['comments']);
		}

		return array_values($rrsets);
	}

	private function ownerName(string $zone, string $name): string {
		$apex = strtolower($zone);
		$name = strtolower($name);
		if ($name === '@') {
			return $apex;
		}
		if (!str_ends_with($name, '.')) {
			$name = $name === rtrim($apex, '.') || str_ends_with($name, '.'.rtrim($apex, '.'))
				? $name.'.'
				: $name.'.'.$apex;
		}
		if ($name !== $apex && !str_ends_with($name, '.'.$apex)) {
			throw new UnprocessableEntityHttpException('The DNS record name must belong to the selected zone.');
		}

		return $name;
	}

	private function withRecord(Zone $zone, array $record, string $actor, bool $disabled = false): ResourceRecord {
		$rrset = $this->findRrset($zone, $record) ?? $this->newRrset($record['name'], $record['type'], $record['ttl']);
		if ($rrset->getTtl() !== $record['ttl']) {
			throw new ConflictHttpException('Use the same TTL as the existing records with this name and type.');
		}
		foreach ($rrset->getRecords() as $existing) {
			if ($existing->getContent() === $record['content']) {
				throw new ConflictHttpException('That record already exists.');
			}
		}
		$rrset->addRecord((new Record($record['content']))->setDisabled($disabled));
		// Blank comments on a new member leave any existing RRset comments intact.
		if ($record['comment'] !== '') {
			$this->applyComment($rrset, $record['comment'], $actor);
		}

		return $rrset;
	}

	private function existingRecord(Zone $zone, array $record): array {
		$rrset = $this->findRrset($zone, $record);
		if ($rrset !== null && $this->rrsetVersion($rrset) === $record['version'] && $rrset->getTtl() === $record['ttl']) {
			foreach ($rrset->getRecords() as $index => $existing) {
				if ($existing->getContent() === $record['content']) {
					return [$rrset, $index];
				}
			}
		}

		throw new ConflictHttpException('The record changed or was removed. Reload the zone and try again.');
	}

	private function findRrset(Zone $zone, array $record): ?ResourceRecord {
		foreach ($zone->get($record['type']) as $rrset) {
			if (strcasecmp($rrset->getName(), $record['name']) === 0) {
				return $rrset;
			}
		}

		return null;
	}

	private function rrsetVersion(ResourceRecord $rrset): string {
		$records = array_map(static fn (Record $record) => [$record->getContent(), $record->isDisabled()], $rrset->getRecords());
		$comments = array_map(static fn (Comment $comment) => [$comment->getContent(), $comment->getAccount(), $comment->getModifiedAt()], $rrset->getComments());
		sort($records);
		sort($comments);

		return hash('sha256', json_encode([strtolower($rrset->getName()), $rrset->getType(), $rrset->getTtl(), $records, $comments], \JSON_THROW_ON_ERROR));
	}

	private function withoutRecord(ResourceRecord $rrset, int $index): ResourceRecord {
		$records = $rrset->getRecords();
		unset($records[$index]);
		if ($records === []) {
			return $rrset->setChangeType('DELETE')->setRecords([])->setComments([]);
		}

		return $rrset->setRecords($records);
	}

	private function applyComment(ResourceRecord $rrset, string $content, string $actor): void {
		if ($content !== $this->rrsetComment($rrset)) {
			$rrset->setComments($content === '' ? [] : [$this->comment($content, $actor)]);
		}
	}

	private function rrsetComment(ResourceRecord $rrset): string {
		return implode("\n", array_map(static fn (Comment $comment) => $comment->getContent(), $rrset->getComments()));
	}

	private function auditRecord(ResourceRecord $rrset, string $content, bool $disabled): array {
		return [
			'name' => $rrset->getName(),
			'type' => $rrset->getType(),
			'ttl' => $rrset->getTtl(),
			'content' => $content,
			'comment' => $this->rrsetComment($rrset),
			'disabled' => $disabled,
		];
	}

	private function comment(string $content, string $actor): Comment {
		return (new Comment())->setAccount($actor)->setContent($content)->setModifiedAt(time());
	}

	private function newRrset(string $name, string $type, int $ttl): ResourceRecord {
		return (new ResourceRecord())->setName($name)->setType($type)->setTtl($ttl)->setRecords([]);
	}

	private function patch(Zone $zone, array $rrsets): void {
		if (!$zone->patch($rrsets)) {
			throw new \RuntimeException('PowerDNS did not confirm the record write.');
		}
	}
}
