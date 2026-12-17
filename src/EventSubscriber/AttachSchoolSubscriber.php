<?php

namespace App\EventSubscriber;

use App\Entity\Tenant\School;
use App\Entity\Tenant\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Make sure a signed-in tenant account points at the school it belongs to.
 *
 * The account created at sign-up has `school` set by the provisioner; staff
 * added later did not, which made screens that read `$user->getSchool()`
 * (settings, subscription, wallet) treat an equal Super Admin as a stranger.
 * Attaching the tenant's single School row on login repairs old accounts too.
 */
final class AttachSchoolSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [LoginSuccessEvent::class => 'onLoginSuccess'];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        if ($event->getFirewallName() !== 'main') {
            return;
        }

        $user = $event->getUser();

        if (!$user instanceof User || $user->getSchool() !== null) {
            return;
        }

        try {
            $school = $this->em->getRepository(School::class)->findOneBy([]);
        } catch (\Throwable) {
            return;
        }

        if ($school !== null) {
            $user->setSchool($school);
            $this->em->flush();
        }
    }
}
