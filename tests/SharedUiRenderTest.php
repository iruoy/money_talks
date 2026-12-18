<?php

declare(strict_types=1);

namespace App\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class SharedUiRenderTest extends KernelTestCase
{
    public function testLayoutRendersLocalAssetsAndLandmarks(): void
    {
        $page = $this->renderPage();

        $this->assertSame('en', $page->filter('html')->attr('lang'));
        $this->assertSame('UI fixture', $page->filter('title')->text());
        $this->assertSame('Money Talks', $page->filter('header')->text());
        $this->assertCount(1, $page->filter('header svg[aria-hidden="true"] path'));
        $this->assertCount(1, $page->filter('a[href="#main-content"]'));
        $this->assertCount(1, $page->filter('main#main-content[tabindex="-1"]'));
        $this->assertCount(1, $page->filter('link[rel="stylesheet"][href^="/assets/styles/app-"]'));
        $this->assertStringContainsString('/assets/app-', $page->filter('script[type="importmap"]')->text());
    }

    public function testFormControlsRenderLabelsDescriptionsAndButtonTypes(): void
    {
        $page = $this->renderPage();

        $this->assertCount(1, $page->filter('main .card.card-border .card-body h1.card-title'));
        $this->assertSame('<Test heading>', $page->filter('h1')->text());
        $this->assertCount(0, $page->filter('h1 *'));
        $this->assertCount(1, $page->filter('input#email.input[type="email"][required][autocomplete="email"][aria-describedby="email-help"]'));
        $this->assertSame('Use your sign-in address.', $page->filter('#email-help')->text());
        $this->assertSame('Email address', $page->filter('label[for="email"]')->text());
        $this->assertCount(2, $page->filter('select#currency.select.select-error[aria-invalid="true"][aria-describedby="currency-error"] option'));
        $this->assertSame('Choose a supported currency.', $page->filter('#currency-error')->text());
        $this->assertSame('Currency', $page->filter('label[for="currency"]')->text());
        $this->assertCount(1, $page->filter('input#remember.checkbox[type="checkbox"]'));
        $this->assertSame('Remember me', $page->filter('label[for="remember"]')->text());
        $this->assertCount(1, $page->filter('button#submit.btn.btn-primary[type="submit"]'));
        $this->assertCount(1, $page->filter('button#clear.btn.btn-ghost[type="button"]'));
        $this->assertCount(1, $page->filter('a.btn[href="#rates"]:not([type])'));
    }

    public function testTableRegionAndAlertsRenderTheirSemantics(): void
    {
        $page = $this->renderPage();

        $this->assertSame('Settings saved.', $page->filter('.alert.alert-success[role="status"]')->text());
        $this->assertSame('Unable to save settings.', $page->filter('.alert.alert-error[role="alert"]')->text());
        $table = $page->filter('[role="region"][aria-label="Example rates"][tabindex="0"].overflow-x-auto > table#rates.table.table-zebra');
        $this->assertSame('Example rates', $table->filter('caption')->text());
        $this->assertSame('Currency', $table->filter('thead th[scope="col"]')->first()->text());
        $this->assertSame('EUR', $table->filter('tbody th[scope="row"]')->text());
    }

    private function renderPage(): Crawler
    {
        $twig = self::getContainer()->get(Environment::class);
        $loader = $twig->getLoader();
        $this->assertInstanceOf(FilesystemLoader::class, $loader);
        $loader->addPath(__DIR__.'/fixtures', 'test');

        return new Crawler($twig->render('@test/ui.html.twig', ['heading' => '<Test heading>']));
    }
}
