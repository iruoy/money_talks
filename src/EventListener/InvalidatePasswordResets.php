<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use App\Repository\ResetPasswordRequestRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;

#[AsEntityListener(event: Events::postUpdate, entity: User::class)]
final readonly class InvalidatePasswordResets
{
    public function __construct(private ResetPasswordRequestRepository $requests)
    {
    }

    public function postUpdate(User $user, PostUpdateEventArgs $event): void
    {
        // Doctrine still holds the user row lock until the flush transaction commits.
        $changes = $event->getObjectManager()->getUnitOfWork()->getEntityChangeSet($user);
        if (isset($changes['password']) || isset($changes['email'])) {
            $this->requests->removeRequests($user);
        }
    }
}
