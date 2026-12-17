<?php

namespace App\Controller;

use App\Entity\Template;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\KeyValueStore;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

class TemplateCrudController extends AbstractCrudController {
	public static function getEntityFqcn(): string {
		return Template::class;
	}

	public function configureCrud(Crud $crud): Crud {
		return $crud
				->setEntityLabelInSingular('Template')
				->setEntityLabelInPlural('Templates')
				->setSearchFields(['name', 'description'])
				->renderContentMaximized()
				->showEntityActionsInlined(true)
				->setEntityPermission('ROLE_ADMIN')
				->overrideTemplate('crud/detail', 'template_detail.html.twig')
		;
	}

	public function detail(AdminContext $context) {
		$responseParameters = parent::detail($context);
		if (!$responseParameters instanceof KeyValueStore) {
			return $responseParameters;
		}
		$template = $context->getEntity()->getInstance();
		$responseParameters->set('zone', $template->getId());
		$responseParameters->set('zoneType', 'template');
		$responseParameters->set('zoneTypes', array_unique(explode(',', $this->getParameter('forward_record_types').','.$this->getParameter('reverse_record_types'))));
		$responseParameters->set('records', $template->getTemplateRecords());

		return $responseParameters;
	}

	public function configureActions(Actions $actions): Actions {
		return $actions
			->disable(Action::BATCH_DELETE)
			->add(Crud::PAGE_INDEX, Action::DETAIL)
		;
	}

	public function configureFields(string $pageName): iterable {
		yield IdField::new('id')->onlyOnIndex();
		yield TextField::new('name')
						->setColumns('col-8 col-xl-6 col-xxl-4')
		;
		yield FormField::addRow();
		yield TextareaField::new('description')
						->setColumns('col-8 col-xl-6 col-xxl-4')
		;
	}
}
