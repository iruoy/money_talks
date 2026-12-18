<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Repository\AllowedIpRepository;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;

// Run before the session listener (128), router (32) and firewall (8).
#[AsEventListener(priority: 160)]
final readonly class IpAllowlistListener
{
    public function __construct(private AllowedIpRepository $allowedIps)
    {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $address = $event->getRequest()->getClientIp();
        if (null === $address || !IpUtils::checkIp($address, $this->allowedIps->findAllAddresses())) {
            $event->setResponse(new Response(status: Response::HTTP_FORBIDDEN));
        }
    }
}
