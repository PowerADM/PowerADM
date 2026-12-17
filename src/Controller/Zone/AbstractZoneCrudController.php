<?php

namespace App\Controller\Zone;

use App\Entity\User;
use App\Provider\PDNSProvider;
use App\Repository\TemplateRepository;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Exonet\Powerdns\Powerdns;
use Exonet\Powerdns\Resources\Zone as ZoneResource;
use Exonet\Powerdns\Exceptions\ValidationException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

abstract class AbstractZoneCrudController extends AbstractCrudController {
	protected Powerdns $pdns;

	public function __construct(protected PDNSProvider $pdnsProvider, private TemplateRepository $templateRepository, private LoggerInterface $logger) {
		$this->pdns = $pdnsProvider->get();
	}

	public function configureActions(Actions $actions): Actions {
		$actions = $actions
					->disable(Action::EDIT)
					->disable(Action::BATCH_DELETE)
					->add(Crud::PAGE_INDEX, Action::DETAIL)
		;
		if (!$this->isGranted('ROLE_ADMIN')) {
			$actions = $actions
						->disable(Action::NEW)
						->disable(Action::DELETE)
			;
		}

		return $actions;
	}

	public function configureCrud(Crud $crud): Crud {
		return $crud
				->setSearchFields(['name'])
				->renderContentMaximized()
				->showEntityActionsInlined(true)
				->overrideTemplate('crud/detail', 'zone_detail.html.twig')
		;
	}

	public function persistEntity(EntityManagerInterface $entityManager, mixed $entityInstance): void {
		$name = strtolower($entityInstance->getName());
		$resource = (new ZoneResource())->setName($name)->setKind($entityInstance->getType());
		$primaries = preg_split('/[\s,]+/', trim($entityInstance->primaryServers ?? ''), -1, \PREG_SPLIT_NO_EMPTY);
		if ($resource->getKind() === 'Slave') {
			if ($primaries === [] || array_filter($primaries, static fn (string $ip) => !filter_var($ip, \FILTER_VALIDATE_IP)) !== []) {
				throw new UnprocessableEntityHttpException('Supply one or more primary server IP addresses for a secondary zone.');
			}
			if ($entityInstance->getTemplate() !== null) {
				throw new UnprocessableEntityHttpException('Secondary zones receive their records from the primary and cannot use a template.');
			}
			$resource->setMasters($primaries);
		} elseif ($primaries !== []) {
			throw new UnprocessableEntityHttpException('Primary server addresses are only used by secondary zones.');
		} elseif ($entityInstance->getTemplate() !== null) {
			$template = $this->templateRepository->find($entityInstance->getTemplate());
			if ($template === null) {
				throw new UnprocessableEntityHttpException('The selected template no longer exists.');
			}
			$resource->setResourceRecords($this->pdnsProvider->templateRrsets($name, $template->getTemplateRecords(), $this->getUser()->getUserIdentifier()));
		}
		$this->pdnsProvider->withZoneInventoryLock(function () use ($entityManager, $entityInstance, $resource, $name): void {
			try {
				$this->pdns->createZoneFromResource($resource);
			} catch (ValidationException $e) {
				$this->logger->notice('PowerDNS rejected a new zone.', ['exception' => $e]);
				throw new UnprocessableEntityHttpException('PowerDNS rejected the zone. Check its name, kind, and template records.');
			} catch (\Exception $e) {
				$this->logger->error('Could not confirm PowerDNS zone creation.', ['exception' => $e]);
				throw new HttpException(502, 'Could not confirm zone creation in PowerDNS. Reload the zone list before retrying.');
			}
			$entityInstance->setName($name);
			parent::persistEntity($entityManager, $entityInstance);
		});
		$this->addFlash('success', 'Zone created successfully');
	}

	public function deleteEntity(EntityManagerInterface $entityManager, mixed $entityInstance): void {
		$this->pdnsProvider->withZoneInventoryLock(fn () => $this->pdnsProvider->withExistingZone($entityInstance, function () use ($entityManager, $entityInstance): void {
			try {
				if (!$this->pdns->deleteZone($entityInstance->getName())) {
					throw new \RuntimeException('PowerDNS did not confirm the zone deletion.');
				}
			} catch (\Exception $e) {
				$this->logger->error('Could not confirm PowerDNS zone deletion.', ['exception' => $e]);
				throw new HttpException(502, 'Could not confirm zone deletion in PowerDNS. Reload the zone list before retrying.');
			}
			parent::deleteEntity($entityManager, $entityInstance);
		}));
		$this->addFlash('success', 'Zone deleted successfully');
	}

	protected function getUser(): User {
		return parent::getUser();
	}

	public function configureFields(string $pageName): iterable {
		yield IdField::new('id')->onlyOnIndex();
		yield TextField::new('name')
						->setColumns('col-8 col-xl-6 col-xxl-4')
						->formatValue(fn ($value, $entity) => rtrim($entity->getName(), '.'))
		;
		yield ChoiceField::new('type')
						->setChoices([
							'pdns.dns.native' => 'Native',
							'pdns.dns.master' => 'Master',
							'pdns.dns.slave' => 'Slave',
						])->renderExpanded()
		;
		yield FormField::addRow();
		yield IntegerField::new('serial')->hideOnForm();
		yield TextField::new('primaryServers', 'Primary server IP addresses (secondary zones only)')
						->setRequired(false)
						->setHelp('Separate multiple addresses with commas or spaces.')
						->onlyWhenCreating()
		;

		if ($pageName !== Crud::PAGE_NEW) {
			return;
		}
		$templates = $this->templateRepository->findAll();
		$choices = [];
		foreach ($templates as $template) {
			$choices[$template->getName()] = $template->getId();
		}
		yield ChoiceField::new('template')
						->setChoices($choices)
						->onlyWhenCreating()
		;
	}

	public function detail(AdminContext $context) {
		$responseParameters = parent::detail($context);
		if (!$responseParameters instanceof KeyValueStore) {
			return $responseParameters;
		}
		$zone = $context->getEntity()->getInstance();
		$pdnsZone = $this->pdns->zone($zone->getName());
		$this->pdnsProvider->syncZoneFromPDNS($zone, $pdnsZone->resource());
		$records = $pdnsZone->resource()->getResourceRecords();
		$responseParameters->set('zone', $zone->getId());
		$responseParameters->set('records', $this->pdnsProvider->resourceRecordsToSingleRecords($records, $pdnsZone->getCanonicalName()));

		return $responseParameters;
	}
}
