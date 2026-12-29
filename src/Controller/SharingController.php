<?php

namespace App\Controller;

use App\Entity\CollectionInvitation;
use App\Entity\Collections;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\EntrySorter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Who else can see or edit a collection: people added by name or invited by email, and the secret view-only link.
 * Messages use the "share" and "share_error" flashes, which the share dialog shows (and opens for).
 */
final class SharingController extends AbstractController
{
    use RendersCollection;

    private const TOKEN = '[a-f0-9]{32}';

    #[Route('/collections/{id}/share/people', name: 'app_share_add', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function addPerson(Collections $collection, Request $request, UserRepository $users, EntityManagerInterface $em): Response
    {
        $this->assertOwnerPost($collection, $request);
        $role = $this->role($request);
        $name = trim($request->getPayload()->getString('username'));
        $user = $users->findOneBy(['username' => $name]);
        if ($user === null) {
            $this->addFlash('share_error', sprintf('There is no user called "%s".', $name));
        } elseif ($user === $collection->getOwner()) {
            $this->addFlash('share_error', 'This collection is already yours.');
        } else {
            $collection->setRole($user, $role);
            $em->flush();
            $this->addFlash('share', sprintf('%s is now a %s.', $user->getUsername(), $role));
        }

        return $this->back($collection);
    }

    #[Route('/collections/{id}/share/people/{person}/remove', name: 'app_share_remove', requirements: ['id' => '\d+', 'person' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function removePerson(Collections $collection, int $person, Request $request, UserRepository $users, EntityManagerInterface $em): Response
    {
        $this->assertOwnerPost($collection, $request);
        $user = $users->find($person) ?? throw $this->createNotFoundException();
        $collection->setRole($user, null);
        $em->flush();
        $this->addFlash('share', sprintf('%s no longer has access.', $user->getUsername()));

        return $this->back($collection);
    }

    #[Route('/collections/{id}/share/link', name: 'app_share_link', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function link(Collections $collection, Request $request, EntityManagerInterface $em): Response
    {
        $this->assertOwnerPost($collection, $request);
        $on = $request->getPayload()->getBoolean('enabled');
        // turning it off is always allowed
        if ($on && !$this->isEmailConfirmed()) {
            $this->addFlash('share_error', 'Confirm your email address to share a link.');
        } else {
            $collection->setLinkSharing($on);
            $em->flush();
            $this->addFlash('share', $on ? 'The secret link is on.' : 'The secret link is off. The old address no longer works.');
        }

        return $this->back($collection);
    }

    #[Route('/collections/{id}/share/invitations', name: 'app_share_invite', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function invite(Collections $collection, Request $request, EntityManagerInterface $em, MailerInterface $mailer, ValidatorInterface $validator, #[Target('invitation')] RateLimiterFactoryInterface $invitationLimiter): Response
    {
        $this->assertOwnerPost($collection, $request);
        $role = $this->role($request);
        $email = trim($request->getPayload()->getString('email'));
        /** @var User $me */
        $me = $this->getUser();
        if (!$this->isEmailConfirmed()) {
            $this->addFlash('share_error', 'Confirm your email address to send invitations.');
        } elseif (\count($validator->validate($email, [new NotBlank(), new Email(mode: Email::VALIDATION_MODE_STRICT), new Length(max: 255)])) > 0) {
            $this->addFlash('share_error', 'That is not a valid email address.');
        } elseif (!$invitationLimiter->create((string) $me->getId())->consume()->isAccepted()) {
            $this->addFlash('share_error', 'You have sent too many invitations today. Try again tomorrow.');
        } else {
            $invitation = $em->getRepository(CollectionInvitation::class)->findOneBy(['collection' => $collection, 'email' => $email])
                ?? new CollectionInvitation($collection, $email);
            $token = $invitation->renew($role);
            $em->persist($invitation);
            $em->flush();
            $mailer->send((new TemplatedEmail())
                ->from(new Address('contact@canacepa.com', 'HoardHQ'))
                ->to($email)
                ->subject('A collection was shared with you')
                ->htmlTemplate('sharing/email.html.twig')
                ->context([
                    'owner' => $me->getUsername(),
                    'role' => $role,
                    'url' => $this->generateUrl('app_invitation', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL),
                ]));
            // said the same way whether or not the address has an account
            $this->addFlash('share', sprintf('Invitation sent to %s. It works once, for 7 days.', $email));
        }

        return $this->back($collection);
    }

    #[Route('/collections/{id}/share/invitations/{invitation}/cancel', name: 'app_share_cancel', requirements: ['id' => '\d+', 'invitation' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function cancel(Collections $collection, int $invitation, Request $request, EntityManagerInterface $em): Response
    {
        $this->assertOwnerPost($collection, $request);
        // scoped to this collection, so another collection's invitation is a 404
        $found = $em->getRepository(CollectionInvitation::class)->findOneBy(['id' => $invitation, 'collection' => $collection])
            ?? throw $this->createNotFoundException();
        $em->remove($found);
        $em->flush();
        $this->addFlash('share', 'Invitation cancelled.');

        return $this->back($collection);
    }

    /** GET only shows the invitation: mail scanners and link prefetching open links, and must not use it up. */
    #[Route('/invitations/{token}', name: 'app_invitation', requirements: ['token' => self::TOKEN], methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_USER')]
    public function invitation(string $token, Request $request, EntityManagerInterface $em): Response
    {
        $invitation = $em->getRepository(CollectionInvitation::class)->findOneBy(['tokenHash' => CollectionInvitation::hash($token)]);
        if ($invitation === null || $invitation->isExpired()) {
            // a page of our own: the error page of production would not say why
            return $this->render('sharing/invitation.html.twig', ['invitation' => null], new Response(status: Response::HTTP_NOT_FOUND));
        }
        $collection = $invitation->getCollection();
        /** @var User $user */
        $user = $this->getUser();
        if ($user === $collection->getOwner()) {
            return $this->back($collection);
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('invitation', $request->getPayload()->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            // accepting never takes rights away
            $collection->setRole($user, $collection->canBeEditedBy($user) ? Collections::CONTRIBUTOR : $invitation->getRole());
            $em->remove($invitation);
            $em->flush();

            return $this->back($collection);
        }

        return $this->render('sharing/invitation.html.twig', ['invitation' => $invitation, 'collection' => $collection]);
    }

    #[Route('/collections/{id}/leave', name: 'app_share_leave', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function leave(Collections $collection, Request $request, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('leave' . $collection->getId(), $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        /** @var User $user */
        $user = $this->getUser();
        $collection->setRole($user, null);
        $em->flush();
        $this->addFlash('success', sprintf('You left "%s".', $collection->getName()));

        return $this->redirectToRoute('user_profile', ['slug' => $user->getUserIdentifier()]);
    }

    /** The secret link: read-only, no account needed. */
    #[Route('/shared/{token}', name: 'app_collections_shared', requirements: ['token' => self::TOKEN], methods: ['GET'])]
    public function shared(string $token, Request $request, EntityManagerInterface $em, EntrySorter $sorter): Response
    {
        $collection = $em->getRepository(Collections::class)->findOneBy(['shareToken' => $token])
            ?? throw $this->createNotFoundException();
        $user = $this->getUser();
        if ($user !== null && $collection->canBeViewedBy($user)) {
            return $this->back($collection);
        }

        $response = $this->renderCollection($collection, $request, $sorter);
        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->headers->set('Referrer-Policy', 'same-origin');

        return $response;
    }

    private function assertOwnerPost(Collections $collection, Request $request): void
    {
        if ($collection->getOwner() !== $this->getUser()
            || !$this->isCsrfTokenValid('share' . $collection->getId(), $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
    }

    private function role(Request $request): string
    {
        $role = $request->getPayload()->getString('role');

        return \in_array($role, Collections::ROLES, true) ? $role : throw new BadRequestHttpException();
    }

    private function back(Collections $collection): Response
    {
        return $this->redirectToRoute('app_collections_show', ['id' => $collection->getId()]);
    }
}
