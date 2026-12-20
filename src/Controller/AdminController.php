<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin', name: 'admin_', methods: ['GET'])]
final class AdminController extends AbstractController
{
    #[Route('', name: 'dashboard')]
    public function dashboard(): Response
    {
        return $this->render('admin/dashboard.html.twig');
    }

    #[Route('/users', name: 'users')]
    public function users(): Response
    {
        return $this->render('admin/users.html.twig');
    }

    #[Route('/allowed-ips', name: 'allowed_ips')]
    public function allowedIps(): Response
    {
        return $this->render('admin/allowed_ips.html.twig');
    }

    #[Route('/exchange-rates', name: 'exchange_rates')]
    public function exchangeRates(): Response
    {
        return $this->render('admin/exchange_rates.html.twig');
    }

    #[Route('/synchronizations', name: 'synchronizations')]
    public function synchronizations(): Response
    {
        return $this->render('admin/synchronizations.html.twig');
    }
}
