<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\Entity\AllowedIp;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class IpAllowlistListenerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->beginTransaction();
        $this->entityManager->createQuery('DELETE FROM '.AllowedIp::class)->execute();
    }

    protected function tearDown(): void
    {
        if (isset($this->entityManager) && $this->entityManager->getConnection()->isTransactionActive()) {
            $this->entityManager->rollback();
        }

        parent::tearDown();
    }

    public function testEmptyAllowlistBlocksEvenLocalRequests(): void
    {
        $this->client->request('GET', '/login', server: ['REMOTE_ADDR' => '127.0.0.1']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAuthenticatedSessionCannotBypassAllowlist(): void
    {
        $this->allow('192.0.2.7');
        $this->client->loginUser(new InMemoryUser('admin', null, ['ROLE_ADMIN']));
        $this->client->request('GET', '/', server: ['REMOTE_ADDR' => '192.0.2.8']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    #[DataProvider('blockedRequests')]
    public function testBlocksBeforeRoutingAndAuthentication(string $path, ?string $address): void
    {
        $this->allow('192.0.2.7');
        $this->client->getCookieJar()->set(new Cookie('PHPSESSID', 'session'));
        $this->client->getCookieJar()->set(new Cookie('REMEMBERME', 'remember'));
        $this->client->request('POST', $path, server: [
            'REMOTE_ADDR' => $address,
            'HTTP_X_FORWARDED_FOR' => '192.0.2.7',
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertFalse($this->client->getRequest()->attributes->has('_route'));
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function blockedRequests(): iterable
    {
        yield 'login' => ['/login', '192.0.2.8'];
        yield 'live component' => ['/_components/ExchangeRateHistory', '2001:db8::1'];
        yield 'live action' => ['/_components/CurrencyConverter/selectPair', '192.0.2.8'];
        yield 'unknown route' => ['/unknown', '192.0.2.8'];
        yield 'missing IP' => ['/unknown', null];
    }

    #[DataProvider('allowedRequests')]
    public function testAllowsRoutingOnlyForMatchingClients(string $entry, string $address, string $outside): void
    {
        $this->client->disableReboot();
        $this->allow($entry);
        $this->client->request('GET', '/login', server: ['REMOTE_ADDR' => $address]);
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/login', server: ['REMOTE_ADDR' => $outside]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function allowedRequests(): iterable
    {
        yield 'IPv4 host' => ['192.0.2.7', '192.0.2.7', '192.0.2.8'];
        yield 'IPv6 host' => ['2001:db8::7', '2001:0DB8::7', '2001:db8::8'];
        yield 'IPv4 subnet' => ['192.0.2.0/24', '192.0.2.8', '192.0.3.0'];
        yield 'IPv6 subnet' => ['2001:db8::/32', '2001:db8:1::1', '2001:db9::'];
    }

    #[RunInSeparateProcess]
    public function testUsesForwardedAddressFromTrustedProxy(): void
    {
        $this->allow('192.0.2.7');
        Request::setTrustedProxies(['192.0.2.8'], Request::HEADER_X_FORWARDED_FOR);
        $this->client->request('GET', '/unknown', server: [
            'REMOTE_ADDR' => '192.0.2.8',
            'HTTP_X_FORWARDED_FOR' => '192.0.2.7',
        ]);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    private function allow(string $address): void
    {
        $this->entityManager->persist(new AllowedIp($address));
        $this->entityManager->flush();
    }
}
