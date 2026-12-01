<?php

declare(strict_types=1);

namespace ErdmannFreunde\ContaoLicenseBundle\Tests\License;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use ErdmannFreunde\ContaoLicenseBundle\License\LicenseClient;
use ErdmannFreunde\ContaoLicenseBundle\License\LicenseManager;
use ErdmannFreunde\ContaoLicenseBundle\License\LicenseStatus;
use ErdmannFreunde\ContaoLicenseBundle\License\ProductRegistration;
use ErdmannFreunde\ContaoLicenseBundle\License\ProductRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class LicenseManagerTest extends TestCase
{
    private Connection $connection;
    private ArrayAdapter $cache;
    private RequestStack $requestStack;

    /** @var list<string> Domains, mit denen der Lizenzserver angefragt wurde */
    private array $checkedDomains = [];

    /** @var array<string, mixed>|null Antwort des Lizenzservers, null = nicht erreichbar */
    private ?array $serverResponse = ['state' => LicenseStatus::STATE_VALID];

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE tl_license (product TEXT, license_key TEXT, status TEXT, valid_until TEXT, last_checked INTEGER, tstamp INTEGER)',
        );
        $this->connection->insert('tl_license', [
            'product' => 'pro',
            'license_key' => 'KEY-1',
            'status' => LicenseStatus::STATE_VALID,
            'valid_until' => '',
            'last_checked' => 0,
            'tstamp' => 0,
        ]);

        $this->cache = new ArrayAdapter();
        $this->requestStack = new RequestStack();
    }

    public function testChecksAndCachesEachDomainSeparately(): void
    {
        $manager = $this->createManager();

        $this->requestStack->push(Request::create('https://a.example/'));
        $manager->getStatus('pro');
        $manager->getStatus('pro');

        $this->requestStack->push(Request::create('https://b.example/'));
        $manager->getStatus('pro');

        $this->assertSame(['a.example', 'b.example'], $this->checkedDomains);
    }

    public function testAcceptsHostsWithReservedCacheKeyCharacters(): void
    {
        $this->requestStack->push(Request::create('http://[::1]/'));

        $status = $this->createManager()->getStatus('pro');

        $this->assertSame(LicenseStatus::STATE_VALID, $status->state);
        $this->assertSame(['[::1]'], $this->checkedDomains);
    }

    public function testChecksExplicitDomain(): void
    {
        $manager = $this->createManager();

        $manager->getStatus('pro', 'a.example');
        $manager->clearCache('pro', 'a.example');
        $manager->getStatus('pro', 'a.example');
        $manager->getStatus('pro');

        $this->assertSame(['a.example', 'a.example', 'cli'], $this->checkedDomains);
    }

    public function testGetStatusNeverOverwritesStoredStatus(): void
    {
        $this->serverResponse = ['state' => 'domain_mismatch'];
        $manager = $this->createManager();

        $manager->getStatus('pro');

        $this->requestStack->push(Request::create('https://fremd.example/'));
        $status = $manager->getStatus('pro');

        $this->assertSame('domain_mismatch', $status->state);
        $this->assertSame(['cli', 'fremd.example'], $this->checkedDomains);
        $this->assertSame(LicenseStatus::STATE_VALID, $this->storedStatus());
    }

    public function testRefreshChecksAgainAndStoresStatus(): void
    {
        $this->requestStack->push(Request::create('https://a.example/'));
        $manager = $this->createManager();
        $manager->getStatus('pro');

        $this->serverResponse = ['state' => LicenseStatus::STATE_REVOKED];
        $status = $manager->refresh('pro');

        $this->assertSame(LicenseStatus::STATE_REVOKED, $status->state);
        $this->assertSame(['a.example', 'a.example'], $this->checkedDomains);
        $this->assertSame(LicenseStatus::STATE_REVOKED, $this->storedStatus());
    }

    public function testSetKeyAndRefreshForDomain(): void
    {
        $manager = $this->createManager();

        $manager->setKey('pro', 'KEY-2');
        $status = $manager->refresh('pro', 'a.example');

        $this->assertSame(LicenseStatus::STATE_VALID, $status->state);
        $this->assertSame(['a.example'], $this->checkedDomains);
        $this->assertSame('KEY-2', $this->connection->fetchOne("SELECT license_key FROM tl_license WHERE product = 'pro'"));
        $this->assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_license'));
    }

    public function testSetKeyCreatesMissingRecord(): void
    {
        $this->connection->executeStatement('DELETE FROM tl_license');
        $this->serverResponse = ['state' => LicenseStatus::STATE_REVOKED];
        $manager = $this->createManager();

        $manager->setKey('pro', 'KEY-2');
        $manager->refresh('pro', 'a.example');

        $this->assertSame(LicenseStatus::STATE_REVOKED, $this->storedStatus());
    }

    public function testOfflineGraceAfterValidCheck(): void
    {
        $this->requestStack->push(Request::create('https://a.example/'));
        $manager = $this->createManager();
        $manager->getStatus('pro');

        $this->serverResponse = null;
        $manager->clearCache('pro');

        $this->assertSame(LicenseStatus::STATE_OFFLINE_GRACE, $manager->getStatus('pro')->state);
        $this->assertTrue($manager->getStatus('pro')->isValid());
        $this->assertCount(2, $this->checkedDomains);
    }

    public function testNoOfflineGraceWithoutPriorValidCheck(): void
    {
        $this->serverResponse = null;
        $this->requestStack->push(Request::create('https://a.example/'));

        $status = $this->createManager()->getStatus('pro');

        $this->assertSame(LicenseStatus::STATE_INVALID, $status->state);
        $this->assertFalse($status->isValid());
    }

    public function testNoOfflineGraceAfterInvalidCheck(): void
    {
        $this->requestStack->push(Request::create('https://a.example/'));
        $manager = $this->createManager();
        $manager->getStatus('pro');

        $this->serverResponse = ['state' => LicenseStatus::STATE_REVOKED];
        $manager->clearCache('pro');
        $manager->getStatus('pro');

        $this->serverResponse = null;
        $manager->clearCache('pro');

        $this->assertFalse($manager->getStatus('pro')->isValid());
    }

    public function testOfflineGraceIsBoundToDomain(): void
    {
        $manager = $this->createManager();
        $manager->getStatus('pro', 'a.example');

        $this->serverResponse = null;

        $this->assertFalse($manager->getStatus('pro', 'b.example')->isValid());
    }

    private function createManager(): LicenseManager
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->checkedDomains[] = json_decode($options['body'], true)['domain'];

            return null === $this->serverResponse
                ? new MockResponse('', ['error' => 'Host nicht erreichbar'])
                : new MockResponse(json_encode($this->serverResponse));
        });

        return new LicenseManager(
            $this->connection,
            new LicenseClient($httpClient),
            new ProductRegistry([new ProductRegistration('pro', 'Pro', 1)]),
            $this->cache,
            $this->requestStack,
        );
    }

    private function storedStatus(): string
    {
        return (string) $this->connection->fetchOne("SELECT status FROM tl_license WHERE product = 'pro'");
    }
}
