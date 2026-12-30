<?php

namespace App\Controller;

use App\Entity\User;
use App\Form\RegistrationFormType;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Password reset by email, with no stored token: the link is signed, expires after an hour, and carries a fingerprint of
 * the current password and address, so it stops working as soon as either changes.
 */
class PasswordResetController extends AbstractController
{
    public function __construct(#[Autowire('%kernel.secret%')] private string $secret)
    {
    }

    #[Route('/reset-password', name: 'app_forgot_password')]
    public function request(Request $request, UserRepository $users, UriSigner $signer, MailerInterface $mailer, #[Target('password_reset')] RateLimiterFactoryInterface $passwordResetLimiter): Response
    {
        $form = $this->createFormBuilder()
            ->add('email', EmailType::class, ['constraints' => [new NotBlank(message: 'Please enter an email')]])
            ->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if (!$passwordResetLimiter->create('ip-' . IpUtils::anonymize($request->getClientIp(), 0, 8))->consume()->isAccepted()) {
                $form->addError(new FormError('Too many requests from your network. Try again in an hour.'));

                return $this->render('reset_password/request.html.twig', ['form' => $form], new Response(status: 429));
            }

            $email = $form->get('email')->getData();
            $user = $users->findOneBy(['email' => $email]);
            // the answer is the same whether or not the address has an account, so it cannot be used to find out
            if ($user !== null && $passwordResetLimiter->create('user-' . $user->getId())->consume()->isAccepted()) {
                $url = $this->generateUrl('app_reset_password', ['id' => $user->getId(), 'v' => $this->fingerprint($user)], UrlGeneratorInterface::ABSOLUTE_URL);
                $mailer->send((new TemplatedEmail())
                    ->from(new Address('contact@canacepa.com', 'HoardHQ'))
                    ->to((string) $user->getEmail())
                    ->subject('Reset your password')
                    ->htmlTemplate('reset_password/email.html.twig')
                    ->context(['url' => $signer->sign($url, new \DateInterval('PT1H')), 'username' => $user->getUsername()]));
            }
            $this->addFlash('success', 'If that address has an account, a reset link is on its way. It works for one hour.');

            return $this->redirectToRoute('app_forgot_password');
        }

        return $this->render('reset_password/request.html.twig', ['form' => $form]);
    }

    #[Route('/reset-password/{id}', name: 'app_reset_password', requirements: ['id' => '\d+'])]
    public function reset(int $id, Request $request, UserRepository $users, UriSigner $signer, UserPasswordHasherInterface $hasher, EntityManagerInterface $em): Response
    {
        $user = $signer->checkRequest($request) ? $users->find($id) : null;
        if ($user === null || !hash_equals($this->fingerprint($user), $request->query->getString('v'))) {
            $this->addFlash('error', 'That reset link has expired or was already used. Ask for a new one.');

            return $this->redirectToRoute('app_forgot_password');
        }

        $form = $this->createFormBuilder()
            ->add('plainPassword', PasswordType::class, [
                'label' => 'New password',
                'attr' => ['autocomplete' => 'new-password'],
                'constraints' => RegistrationFormType::passwordConstraints(),
            ])
            ->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $user->setPassword($hasher->hashPassword($user, $form->get('plainPassword')->getData()));
            $user->setIsVerified(true); // the link could only be read in that mailbox
            $em->flush();
            $this->addFlash('success', 'Your password has been changed. Log in with the new one.');

            return $this->redirectToRoute('app_login');
        }

        return $this->render('reset_password/reset.html.twig', ['form' => $form, 'username' => $user->getUsername()]);
    }

    private function fingerprint(User $user): string
    {
        return hash_hmac('sha256', $user->getPassword() . "\0" . $user->getEmail(), $this->secret);
    }
}
