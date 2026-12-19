<?php

declare(strict_types=1);

namespace App\EventListener;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\KernelEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class ApiListener
{
    public function __construct(private Security $security)
    {
    }

    // After the IP allowlist (160), before routing treats HEAD as GET.
    #[AsEventListener(priority: 150)]
    public function onRequest(RequestEvent $event): void
    {
        if (self::isApi($event) && !$event->getRequest()->isMethod('GET')) {
            $event->setResponse(new Response(status: Response::HTTP_METHOD_NOT_ALLOWED, headers: ['Allow' => 'GET']));
        }
    }

    // Before the firewall redirects anonymous users to the login form (1).
    #[AsEventListener(priority: 2)]
    public function onSecurityException(ExceptionEvent $event): void
    {
        if (!self::isApi($event)) {
            return;
        }

        $exception = $event->getThrowable();
        if ($exception instanceof AuthenticationException || ($exception instanceof AccessDeniedException && !$this->security->getUser() instanceof UserInterface)) {
            $event->setResponse(new Response(status: Response::HTTP_UNAUTHORIZED));
        }
    }

    // Let Symfony log exceptions before replacing the HTML error page.
    #[AsEventListener(priority: -1)]
    public function onException(ExceptionEvent $event): void
    {
        if (!self::isApi($event)) {
            return;
        }

        $exception = $event->getThrowable();
        $event->setResponse($exception instanceof HttpExceptionInterface
            ? new Response(status: $exception->getStatusCode(), headers: $exception->getHeaders())
            : new Response(status: Response::HTTP_INTERNAL_SERVER_ERROR));
    }

    #[AsEventListener(priority: 1)]
    public function onResponse(ResponseEvent $event): void
    {
        if (!self::isApi($event)) {
            return;
        }

        $response = $event->getResponse();
        // The IP allowlist returns a 403 directly, without an exception.
        if ($response->isClientError() || $response->isServerError()) {
            $status = $response->getStatusCode();
            [$code, $message] = match ($status) {
                400, 422 => ['invalid_request', 'The request parameters are invalid.'],
                401 => ['unauthorized', 'Authentication is required.'],
                403 => ['forbidden', 'Access is denied.'],
                404 => ['not_found', 'The requested resource was not found.'],
                405 => ['method_not_allowed', 'Only GET requests are allowed.'],
                503 => ['service_unavailable', 'The service is temporarily unavailable.'],
                default => $response->isServerError()
                    ? ['internal_error', 'An internal error occurred.']
                    : ['request_error', 'The request could not be processed.'],
            };
            $response = new JsonResponse(['code' => $code, 'message' => $message], $status, $response->headers->all());
            $event->setResponse($response);
        }

        $response->headers->set('Cache-Control', 'private, no-store');
    }

    private static function isApi(KernelEvent $event): bool
    {
        return $event->isMainRequest() && str_starts_with(rawurldecode($event->getRequest()->getPathInfo()).'/', '/api/v1/');
    }
}
