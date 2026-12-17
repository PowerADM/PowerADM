<?php

namespace App\EventListener;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// Run after routing (32) and before the security firewall (8).
#[AsEventListener(priority: 16)]
class OidcDisabledListener {
	public function __construct(#[Autowire('%env(bool:OIDC_ENABLED)%')] private readonly bool $enabled) {
	}

	public function __invoke(RequestEvent $event): void {
		if ($this->enabled) {
			return;
		}

		$request = $event->getRequest();
		$route = $request->attributes->get('_route');
		if ($route === 'login_oidc' || ($route === 'login' && $request->query->has('code') && $request->query->has('state'))) {
			throw new NotFoundHttpException();
		}
	}
}
