<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Form\ChangePasswordFormType;
use App\Form\ResetPasswordRequestFormType;
use App\Repository\UserRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymfonyCasts\Bundle\ResetPassword\Controller\ResetPasswordControllerTrait;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

#[Route('/reset-password')]
final class ResetPasswordController extends AbstractController
{
    use ResetPasswordControllerTrait;

    /** @param ResetPasswordHelperInterface<User> $resetPasswordHelper */
    public function __construct(
        private readonly ResetPasswordHelperInterface $resetPasswordHelper,
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslatorInterface $translator,
        #[Autowire(env: 'DEFAULT_URI')]
        private readonly string $defaultUri,
        #[Autowire(env: 'MAILER_FROM_ADDRESS')]
        private readonly string $mailerFromAddress,
    ) {
    }

    #[Route('', name: 'app_forgot_password_request', methods: ['GET', 'POST'])]
    public function request(
        Request $request,
        MailerInterface $mailer,
        UserRepository $users,
        #[Target('password_recovery')] RateLimiterFactoryInterface $limiter,
    ): Response {
        $form = $this->createForm(ResetPasswordRequestFormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($limiter->create($request->getClientIp())->consume()->isAccepted()) {
                /** @var string $email */
                $email = $form->get('email')->getData();
                $user = $users->findOneByEmail($email);
                if ($user instanceof User) {
                    $this->sendResetEmail($user, $mailer);
                }
            }

            return $this->redirectToRoute('app_check_email', status: Response::HTTP_SEE_OTHER);
        }

        return $this->render('reset_password/request.html.twig', ['requestForm' => $form]);
    }

    #[Route('/check-email', name: 'app_check_email', methods: ['GET'])]
    public function checkEmail(): Response
    {
        return $this->render('reset_password/check_email.html.twig', [
            'resetToken' => $this->resetPasswordHelper->generateFakeResetToken(),
        ]);
    }

    #[Route('/reset/{token}', name: 'app_reset_password', methods: ['GET', 'POST'])]
    public function reset(Request $request, UserPasswordHasherInterface $passwordHasher, ?string $token = null): Response
    {
        if (null !== $token) {
            $this->storeTokenInSession($token);

            return $this->redirectToRoute('app_reset_password');
        }

        $token = $this->getTokenFromSession();
        if (null === $token) {
            return $this->redirectToRoute('app_forgot_password_request');
        }

        try {
            $user = $this->resetPasswordHelper->validateTokenAndFetchUser($token);
            $form = $this->createForm(ChangePasswordFormType::class);
            $form->handleRequest($request);

            if ($form->isSubmitted() && $form->isValid()) {
                /** @var string $plainPassword */
                $plainPassword = $form->get('plainPassword')->getData();
                $hash = $passwordHasher->hashPassword($user, $plainPassword);
                $this->entityManager->wrapInTransaction(function () use ($user, $token, $hash): void {
                    // A concurrent password or email change may have revoked the link during hashing.
                    $this->entityManager->lock($user, LockMode::PESSIMISTIC_WRITE);
                    $this->resetPasswordHelper->validateTokenAndFetchUser($token);
                    $user->setPassword($hash);
                });
                $this->cleanSessionAfterReset();

                return $this->redirectToRoute('app_login', status: Response::HTTP_SEE_OTHER);
            }
        } catch (ResetPasswordExceptionInterface) {
            $this->cleanSessionAfterReset();
            $this->addFlash('reset_password_error', 'This password reset link is invalid or has expired.');

            return $this->redirectToRoute('app_forgot_password_request');
        }

        return $this->render('reset_password/reset.html.twig', ['resetForm' => $form]);
    }

    private function sendResetEmail(User $user, MailerInterface $mailer): void
    {
        $this->entityManager->wrapInTransaction(function () use ($user, $mailer): void {
            $address = $user->getEmail();
            // Serialize account throttling and token creation with changes to the recovery address.
            $this->entityManager->refresh($user, LockMode::PESSIMISTIC_WRITE);
            if (null === $address || $address !== $user->getEmail()) {
                return;
            }

            try {
                $resetToken = $this->resetPasswordHelper->generateResetToken($user);
            } catch (ResetPasswordExceptionInterface) {
                return;
            }

            $path = $this->generateUrl('app_reset_password', ['token' => $resetToken->getToken()]);
            $email = (new TemplatedEmail())
                ->from(new Address($this->mailerFromAddress, 'Money Talks'))
                ->to($address)
                ->subject($this->translator->trans('Your password reset request'))
                ->htmlTemplate('reset_password/email.html.twig')
                ->context([
                    'resetToken' => $resetToken,
                    'resetUrl' => rtrim($this->defaultUri, '/').$path,
                ]);
            $mailer->send($email);
        });
    }
}
