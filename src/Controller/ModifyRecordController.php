<?php

namespace App\Controller;

use App\Entity\ForwardZone;
use App\Entity\ReverseZone;
use App\Entity\Template;
use App\Entity\TemplateRecord;
use App\Entity\User;
use App\Logging\AuditLogger;
use App\Provider\PDNSProvider;
use App\Repository\ForwardZoneRepository;
use App\Repository\ReverseZoneRepository;
use App\Repository\TemplateRecordRepository;
use App\Repository\TemplateRepository;
use Doctrine\ORM\EntityManagerInterface;
use Exonet\Powerdns\Exceptions\ValidationException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/modify-record', name: 'modify_record', methods: ['POST', 'PUT', 'DELETE'])]
class ModifyRecordController extends AbstractController {
	public function __construct(
		private PDNSProvider $pdnsProvider,
		private ForwardZoneRepository $forwardZoneRepository,
		private ReverseZoneRepository $reverseZoneRepository,
		private TemplateRepository $templateRepository,
		private TemplateRecordRepository $templateRecordRepository,
		private EntityManagerInterface $entityManager,
		private AuditLogger $auditLogger,
		private LoggerInterface $logger,
	) {
	}

	public function __invoke(Request $request): Response {
		$user = $this->getUser();
		if (!$user instanceof User || !$this->isCsrfTokenValid('modify_record', $request->headers->get('X-CSRF-Token'))) {
			return $this->json(['error' => 'The record request could not be authorized. Reload the page and try again.'], 403);
		}
		if ($request->getContentTypeFormat() !== 'json') {
			return $this->json(['error' => 'Expected an application/json request.'], 415);
		}

		try {
			$body = json_decode($request->getContent(), true, 32, \JSON_THROW_ON_ERROR);
			$zone = $this->getZone($body);
			$method = $request->getMethod();
			if ($zone instanceof Template) {
				$this->modifyTemplateRecord($zone, $body, $method);
			} else {
				$this->modifyPDNSRecord($zone, $body, $method, $user);
			}
		} catch (\JsonException|BadRequestHttpException $e) {
			return $this->json(['error' => $e instanceof \JsonException ? 'Invalid JSON body.' : $e->getMessage()], 400);
		} catch (HttpExceptionInterface $e) {
			return $this->json(['error' => $e->getMessage()], $e->getStatusCode(), $e->getHeaders());
		} catch (ValidationException $e) {
			$this->logger->notice('PowerDNS rejected a record change.', ['exception' => $e]);

			return $this->json(['error' => 'PowerDNS rejected the record change. Check the name, type, and record data.'], 422);
		} catch (\Exception $e) {
			$this->logger->error('Could not complete the record request.', ['exception' => $e]);

			return $this->json(['error' => 'Could not complete the record request. Reload the zone before retrying.'], 500);
		}

		return new Response(status: Response::HTTP_NO_CONTENT);
	}

	private function modifyPDNSRecord(ForwardZone|ReverseZone $zone, array $body, string $method, User $user): void {
		$before = match ($method) {
			'PUT' => $this->record($body['old_record'] ?? null, requireVersion: true),
			'DELETE' => $this->record($body['record'] ?? null, requireVersion: true),
			default => null,
		};
		$after = $method === 'DELETE' ? null : $this->record($body['record'] ?? null);
		$this->pdnsProvider->withExistingZone($zone, function () use ($zone, $method, $user, $before, $after): void {
			$pdnsZone = $this->pdnsProvider->get()->zone($zone->getName());
			$actor = $user->getUserIdentifier();
			[$previous, $current] = match ($method) {
				'POST' => [null, $this->pdnsProvider->createRecord($pdnsZone, $after, $actor)],
				'PUT' => $this->pdnsProvider->updateRecord($pdnsZone, $before, $after, $actor),
				'DELETE' => [$this->pdnsProvider->deleteRecord($pdnsZone, $before), null],
			};
			$this->auditLogger->log(
				['entityType' => 'dnsRecord', 'id' => $zone->getId(), 'name' => $zone->getName()],
				['before' => $previous, 'after' => $current],
				match ($method) {'POST' => 'CREATE', 'PUT' => 'UPDATE', 'DELETE' => 'DELETE'},
			);
		});
	}

	private function modifyTemplateRecord(Template $template, array $body, string $method): void {
		if ($method === 'POST') {
			$this->entityManager->persist(new TemplateRecord($template, $this->record($body['record'] ?? null)));
		} else {
			$selectedRecord = $body[$method === 'PUT' ? 'old_record' : 'record'] ?? null;
			$id = $this->integer(is_array($selectedRecord) ? ($selectedRecord['id'] ?? null) : null, 1, \PHP_INT_MAX);
			$record = $this->templateRecordRepository->findOneBy(['id' => $id, 'template' => $template]);
			if ($record === null) {
				throw $this->createNotFoundException('Template record not found.');
			}
			if ($method === 'DELETE') {
				$this->entityManager->remove($record);
			} else {
				$record->setRecordData($this->record($body['record'] ?? null));
			}
		}
		$this->entityManager->flush();
	}

	private function getZone(mixed $body): ForwardZone|ReverseZone|Template {
		if (!\is_array($body)) {
			throw new BadRequestHttpException('Expected a record request object.');
		}
		$id = $this->integer($body['zone'] ?? null, 1, \PHP_INT_MAX);
		[$repository, $permission] = match ($body['zoneType'] ?? null) {
			'forward' => [$this->forwardZoneRepository, 'FORWARD_ZONE_EDIT'],
			'reverse' => [$this->reverseZoneRepository, 'REVERSE_ZONE_EDIT'],
			'template' => [$this->templateRepository, 'ROLE_ADMIN'],
			default => throw new BadRequestHttpException('Invalid zone type.'),
		};
		$zone = $repository->find($id);
		if ($zone === null || !$this->isGranted($permission, $zone)) {
			throw $this->createNotFoundException('Zone or template not found.');
		}

		return $zone;
	}

	private function record(mixed $record, bool $requireVersion = false): array {
		if (!\is_array($record)
			|| !\is_string($record['name'] ?? null) || !preg_match('/\A(?:@|[a-z0-9_*-]+(?:\.[a-z0-9_*-]+)*\.?)\z/i', $record['name']) || \strlen($record['name']) > 255
			|| !\is_string($record['type'] ?? null) || !preg_match('/\A[A-Z][A-Z0-9]{0,15}\z/', $record['type']) || $record['type'] === 'SOA'
			|| !\is_string($record['content'] ?? null) || $record['content'] === ''
			|| !\is_string($record['comment'] ?? '')) {
			throw new BadRequestHttpException('Invalid DNS record fields.');
		}

		$fields = [
			'name' => $record['name'],
			'type' => $record['type'],
			'ttl' => $this->integer($record['ttl'] ?? null, 0, 2147483647),
			'content' => $record['content'],
			'comment' => $record['comment'] ?? '',
		];
		if ($requireVersion) {
			if (!\is_string($record['version'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/', $record['version'])) {
				throw new BadRequestHttpException('The record version is missing or invalid. Reload the page and try again.');
			}
			$fields['version'] = $record['version'];
		}

		return $fields;
	}

	private function integer(mixed $value, int $min, int $max): int {
		$number = \is_int($value) || (\is_string($value) && ctype_digit($value))
			? filter_var($value, \FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]])
			: false;
		if ($number === false) {
			throw new BadRequestHttpException('Invalid numeric field.');
		}

		return $number;
	}
}
