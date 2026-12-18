<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\AllowedIp;
use App\Entity\Currency;
use App\Entity\CurrencyPair;
use App\Entity\ExchangeRate;
use App\Entity\User;
use App\Repository\ExchangeRateRepository;
use App\Twig\Components\CurrencyConverter;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

final class CurrencyConverterTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private Connection $connection;
    private User $user;

    protected function setUp(): void
    {
        $this->client = self::createClient(server: ['REMOTE_ADDR' => '192.0.2.37']);
        $this->client->disableReboot();
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = $this->manager->getConnection();
        $this->connection->beginTransaction();
        $this->manager->persist(new AllowedIp('192.0.2.37'));
        $this->user = (new User())->setUsername('converter-user')->setPassword('unused');
        $this->manager->persist($this->user);
        $this->manager->flush();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheHomePageAndLiveRequestsRequireAuthentication(): void
    {
        $this->addRates();

        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');

        $this->client->loginUser($this->user);
        $page = $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[data-model="debounce(300)|amount"][value="1"][inputmode="decimal"]');
        self::assertSelectorExists('select[data-model="on(change)|sourceCurrency"] option[value="EUR"][selected]');
        self::assertSelectorNotExists('option[value="QQQ"]');

        $root = $page->filter('[data-live-name-value="CurrencyConverter"]');
        $endpoint = $root->attr('data-live-url-value');
        $this->assertNotNull($endpoint);
        $props = $root->attr('data-live-props-value');
        $this->assertNotNull($props);
        $this->client->getCookieJar()->clear();
        $this->client->request('POST', $endpoint, [
            'data' => json_encode(['props' => json_decode($props, true, flags: \JSON_THROW_ON_ERROR), 'updated' => ['amount' => '3']], \JSON_THROW_ON_ERROR),
        ], server: ['HTTP_ACCEPT' => 'application/vnd.live-component+html', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        self::assertResponseHeaderSame('X-Live-Redirect', '1');
        self::assertResponseHeaderSame('Location', 'http://localhost/login');
    }

    public function testConversionUpdatesWithTheAmountAndSourceCurrency(): void
    {
        $this->addRates();
        $live = $this->liveConverter();

        $component = $this->component($live);
        $this->assertSame('EUR', $component->sourceCurrency);
        $this->assertSame('USD 2.00', (string) $component->getResults()['USD']->amount);

        $live->set('amount', '3.50');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[value="3.50"]');
        $results = $this->component($live)->getResults();
        $this->assertSame('USD 7.00', (string) $results['USD']->amount);
        $this->assertSame('EUR', $results['USD']->quote->sourceCode);

        $live->set('sourceCurrency', 'USD');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('option[value="USD"][selected]');
        $this->assertSame('EUR 1.75', (string) $this->component($live)->getResults()['EUR']->amount);
    }

    public function testWritableInputIsValidatedAndValidInputRestoresResults(): void
    {
        $this->addRates();
        $live = $this->liveConverter();

        foreach (['0', '-1', '1e2', '1.001', 2, ['2']] as $amount) {
            $component = $this->component($live->set('amount', $amount));
            self::assertResponseIsSuccessful();
            $this->assertSame([], $component->getResults());
            $this->assertArrayHasKey('amount', $component->getValidationErrors());
        }

        $live->set('amount', '2');
        foreach (['GBP', 'QQQ', 'eur'] as $currency) {
            $component = $this->component($live->set('sourceCurrency', $currency));
            self::assertResponseIsSuccessful();
            $this->assertSame([], $component->getResults());
            $this->assertArrayHasKey('sourceCurrency', $component->getValidationErrors());
        }

        $component = $this->component($live->set('sourceCurrency', 'EUR'));
        $this->assertSame([], $component->getValidationErrors());
        $this->assertSame('USD 4.00', (string) $component->getResults()['USD']->amount);
    }

    public function testMissingEurFallsBackToAnAvailableCurrencyAndMissingRatesGiveNoResults(): void
    {
        $this->manager->persist(new Currency('USD', 'US Dollar'));
        $this->manager->flush();

        $component = $this->component($this->liveConverter());
        self::assertResponseIsSuccessful();
        $this->assertSame('USD', $component->sourceCurrency);
        $this->assertSame([], $component->getResults());
        $this->assertSame([], $component->getValidationErrors());
    }

    public function testAnEmptyCatalogueDoesNotRequireAConversion(): void
    {
        $component = $this->component($this->liveConverter());
        self::assertResponseIsSuccessful();
        $this->assertSame('', $component->sourceCurrency);
        $this->assertSame([], $component->getSourceCurrencies());
        $this->assertSame([], $component->getResults());
        $this->assertSame([], $component->getValidationErrors());
    }

    private function addRates(): void
    {
        $eur = new Currency('EUR', 'Euro');
        $usd = new Currency('USD', 'US Dollar');
        $pair = new CurrencyPair($eur, $usd);
        foreach ([new Currency('AUD', 'Australian Dollar'), $eur, $usd, new Currency('QQQ', 'Unsupported'), $pair] as $entity) {
            $this->manager->persist($entity);
        }

        $this->manager->flush();
        self::getContainer()->get(ExchangeRateRepository::class)->insert(new ExchangeRate(
            $pair,
            '2',
            '0.5',
            new \DateTimeImmutable('2026-12-18T00:00:00Z'),
            new \DateTimeImmutable('2026-12-18T01:00:00Z'),
        ));
    }

    private function liveConverter(): TestLiveComponent
    {
        return $this->createLiveComponent('CurrencyConverter', client: $this->client)->actingAs($this->user);
    }

    private function component(TestLiveComponent $live): CurrencyConverter
    {
        $component = $live->component();
        $this->assertInstanceOf(CurrencyConverter::class, $component);

        return $component;
    }
}
