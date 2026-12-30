<?php

namespace App\Controller;

use App\Entity\User;
use App\Form\RegistrationFormType;
use App\Repository\UserRepository;
use App\Security\EmailVerifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Address;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;

class RegistrationController extends AbstractController
{
    public function __construct(private EmailVerifier $emailVerifier)
    {
    }

    #[Route('/register', name: 'app_register')]
    public function register(Request $request, UserPasswordHasherInterface $userPasswordHasher, Security $security, EntityManagerInterface $entityManager, #[Target('registration')] RateLimiterFactoryInterface $registrationLimiter, #[Target('sign_up_attempt')] RateLimiterFactoryInterface $signUpAttemptLimiter): Response
    {
        $user = new User();
        $form = $this->createForm(RegistrationFormType::class, $user);
        // counted per IPv4 address or IPv6 /64: one connection has a whole /64 of addresses to switch between
        // The form says when a username or email is taken, so every try counts, and past the limit none is even looked at.
        if ($request->isMethod('POST') && !$signUpAttemptLimiter->create(IpUtils::anonymize($request->getClientIp(), 0, 8))->consume()->isAccepted()) {
            $form->addError(new FormError('Too many sign-up attempts from your network. Try again in an hour.'));

            return $this->render('registration/register.html.twig', ['registrationForm' => $form], new Response(status: 429));
        }
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // only a form that would create an account counts, so typos cost nothing
            if (!$registrationLimiter->create(IpUtils::anonymize($request->getClientIp(), 0, 8))->consume()->isAccepted()) {
                $form->addError(new FormError('Too many accounts were created from your network. Try again in an hour.'));

                return $this->render('registration/register.html.twig', ['registrationForm' => $form], new Response(status: 429));
            }

            /** @var string $plainPassword */
            $plainPassword = $form->get('plainPassword')->getData();

            // encode the plain password
            $user->setPassword($userPasswordHasher->hashPassword($user, $plainPassword));

            $entityManager->persist($user);
            $entityManager->flush();

            $this->sendConfirmation($user);

            return $security->login($user, 'form_login', 'main');
        }

        return $this->render('registration/register.html.twig', [
            'registrationForm' => $form,
        ]);
    }

    /** A new confirmation link for the logged-in user: the first one expires after an hour. */
    #[Route('/verify/resend', name: 'app_verify_resend', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function resend(Request $request, #[Target('confirmation_email')] RateLimiterFactoryInterface $confirmationEmailLimiter): Response
    {
        if (!$this->isCsrfTokenValid('verify-resend', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        /** @var User $user */
        $user = $this->getUser();
        if (!$user->isVerified()) {
            if ($confirmationEmailLimiter->create((string) $user->getId())->consume()->isAccepted()) {
                $this->sendConfirmation($user);
                $this->addFlash('success', 'We sent a new link to ' . $user->getEmail() . '.');
            } else {
                $this->addFlash('error', 'We already sent several links. Check your spam folder, or try again in an hour.');
            }
        }

        return $this->redirectToRoute('app_overview');
    }

    /**
     * For an address typed wrong at sign-up, which could otherwise never be confirmed. Only while unconfirmed, and with
     * the password: the address is what a password reset is sent to.
     */
    #[Route('/verify/change-email', name: 'app_verify_change_email', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function changeEmail(Request $request, UserPasswordHasherInterface $hasher, ValidatorInterface $validator, EntityManagerInterface $em, #[Target('confirmation_email')] RateLimiterFactoryInterface $confirmationEmailLimiter): Response
    {
        if (!$this->isCsrfTokenValid('change-email', $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        /** @var User $user */
        $user = $this->getUser();
        if ($user->isVerified()) {
            return $this->redirectToRoute('app_overview');
        }
        // counted before anything is checked: it limits guessing the password, finding taken addresses and sending mail
        if (!$confirmationEmailLimiter->create((string) $user->getId())->consume()->isAccepted()) {
            $this->addFlash('error', 'Too many tries. Try again in an hour.');
        } elseif (!$hasher->isPasswordValid($user, $request->getPayload()->getString('password'))) {
            $this->addFlash('error', 'Your email address was not changed: that password is wrong.');
        } else {
            $old = (string) $user->getEmail();
            $user->setEmail(trim($request->getPayload()->getString('email')));
            $errors = $validator->validate($user); // the same rules as at sign-up
            if (\count($errors) > 0) {
                $user->setEmail($old);
                $this->addFlash('error', 'Your email address was not changed. ' . $errors[0]->getMessage());
            } else {
                $em->flush();
                $this->sendConfirmation($user); // the link sent to the old address stops working with it
                $this->addFlash('success', 'We sent a link to ' . $user->getEmail() . '.');
            }
        }

        return $this->redirectToRoute('app_overview');
    }

    #[Route('/verify/email', name: 'app_verify_email')]
    public function verifyUserEmail(Request $request, TranslatorInterface $translator, UserRepository $userRepository): Response
    {
        $id = $request->query->get('id');

        if (null === $id) {
            return $this->redirectToRoute('app_register');
        }

        $user = $userRepository->find($id);

        if (null === $user) {
            return $this->redirectToRoute('app_register');
        }

        // validate email confirmation link, sets User::isVerified=true and persists
        try {
            $this->emailVerifier->handleEmailConfirmation($request, $user);
        } catch (VerifyEmailExceptionInterface $exception) {
            // the login page sends someone already logged in on to the overview, where the button for a new link is
            $this->addFlash('error', $translator->trans($exception->getReason(), [], 'VerifyEmailBundle') . ' Once you are logged in, you can ask for a new link.');

            return $this->redirectToRoute('app_login');
        }

        $this->addFlash('success', 'Your email address has been verified.');

        return $this->redirectToRoute('app_login');
    }

    private function sendConfirmation(User $user): void
    {
        $this->emailVerifier->sendEmailConfirmation('app_verify_email', $user,
            (new TemplatedEmail())
                ->from(new Address('contact@canacepa.com', 'HoardHQ'))
                ->to((string) $user->getEmail())
                ->subject('Please Confirm your Email')
                ->htmlTemplate('registration/confirmation_email.html.twig')
        );
    }
}
