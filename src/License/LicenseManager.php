<?php

declare(strict_types=1);

namespace ErdmannFreunde\ContaoLicenseBundle\License;

use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Zentraler Service. Pro-Bundles fragen hier:  $manager->isValid('swiper-pro').
 */
final class LicenseManager
{
    private const CACHE_TTL = 86400;          // 24h
    private const OFFLINE_GRACE = 7 * 86400;  // 7 Tage Karenz ab der letzten gültigen Prüfung
    private const OFFLINE_RETRY = 3600;       // 1h bis zum nächsten Versuch, wenn der Server nicht antwortet

    public function __construct(
        private readonly Connection $connection,
        private readonly LicenseClient $client,
        private readonly ProductRegistry $registry,
        private readonly CacheInterface&CacheItemPoolInterface $cache,
        private readonly RequestStack $requestStack,
    ) {
    }

    public function isValid(string $productKey): bool
    {
        return $this->getStatus($productKey)->isValid();
    }

    /**
     * Prüft die Lizenz für die angegebene Domain (Standard: Domain des aktuellen
     * Requests) und cacht das Ergebnis. Schreibt nicht nach tl_license.
     */
    public function getStatus(string $productKey, ?string $domain = null): LicenseStatus
    {
        $product = $this->registry->get($productKey);
        if (null === $product) {
            return new LicenseStatus(LicenseStatus::STATE_INVALID, message: 'Unbekanntes Produkt.');
        }

        $row = $this->loadKeyFromDb($productKey);
        if (null === $row || '' === ($row['license_key'] ?? '')) {
            return LicenseStatus::noKey();
        }

        $domain ??= $this->currentDomain();
        $cacheKey = $this->cacheKey($productKey, (string) $row['license_key'], $domain);

        return $this->cache->get($cacheKey, function (ItemInterface $item) use ($row, $product, $domain, $cacheKey): LicenseStatus {
            $item->expiresAfter(self::CACHE_TTL);

            $response = $this->client->check(
                (string) $row['license_key'],
                $product->getProductKey(),
                $product->getCurrentMajor(),
                $domain,
            );

            // Merkt sich für die Dauer der Karenzzeit, dass die letzte Prüfung gültig war.
            $graceKey = $cacheKey.'.grace';

            if (null === $response) {
                $item->expiresAfter(self::OFFLINE_RETRY);

                if ($this->cache->hasItem($graceKey)) {
                    return new LicenseStatus(
                        LicenseStatus::STATE_OFFLINE_GRACE,
                        message: 'Lizenzserver derzeit nicht erreichbar – Karenzzeit aktiv.',
                    );
                }

                return new LicenseStatus(
                    LicenseStatus::STATE_INVALID,
                    message: 'Lizenzserver derzeit nicht erreichbar – die Lizenz konnte nicht geprüft werden.',
                );
            }

            $status = $this->mapResponse($response);

            if ($status->isValid()) {
                $this->cache->save($this->cache->getItem($graceKey)->set(true)->expiresAfter(self::OFFLINE_GRACE));
            } else {
                $this->cache->deleteItem($graceKey);
            }

            return $status;
        });
    }

    /**
     * Hinterlegt den Lizenzschlüssel eines Produkts in tl_license.
     */
    public function setKey(string $productKey, string $licenseKey): void
    {
        $data = ['license_key' => $licenseKey, 'tstamp' => time()];

        if (null === $this->loadKeyFromDb($productKey)) {
            $this->connection->insert('tl_license', $data + ['product' => $productKey]);
        } else {
            $this->connection->update('tl_license', $data, ['product' => $productKey]);
        }
    }

    /**
     * Prüft die Lizenz neu und speichert das Ergebnis in tl_license. Gedacht
     * für das Hinterlegen eines Schlüssels (Backend, Konsole).
     */
    public function refresh(string $productKey, ?string $domain = null): LicenseStatus
    {
        $this->clearCache($productKey, $domain);
        $status = $this->getStatus($productKey, $domain);
        $this->persistStatus($productKey, $status);

        return $status;
    }

    private function persistStatus(string $productKey, LicenseStatus $status): void
    {
        $this->connection->executeStatement(
            'UPDATE tl_license SET status = :status, valid_until = :validUntil, last_checked = :now, tstamp = :now WHERE product = :product',
            [
                'status'     => $status->state,
                'validUntil' => $status->expiresAt?->format('Y-m-d') ?? '',
                'now'        => time(),
                'product'    => $productKey,
            ],
        );
    }

    /**
     * Verwirft das zwischengespeicherte Ergebnis für die angegebene Domain
     * (Standard: Domain des aktuellen Requests).
     */
    public function clearCache(string $productKey, ?string $domain = null): void
    {
        $row = $this->loadKeyFromDb($productKey);
        if (null === $row) {
            return;
        }

        $this->cache->delete($this->cacheKey($productKey, (string) $row['license_key'], $domain ?? $this->currentDomain()));
    }

    private function currentDomain(): string
    {
        return $this->requestStack->getCurrentRequest()?->getHost() ?? 'cli';
    }

    private function cacheKey(string $productKey, string $licenseKey, string $domain): string
    {
        // Domain gehasht, weil Hosts wie "[::1]" Zeichen enthalten, die in
        // Cache-Schlüsseln reserviert sind.
        return sprintf('license.%s.%s.%s', $productKey, sha1($licenseKey), sha1($domain));
    }

    private function loadKeyFromDb(string $productKey): ?array
    {
        $stmt = $this->connection->executeQuery(
            'SELECT license_key, status, valid_until FROM tl_license WHERE product = :p LIMIT 1',
            ['p' => $productKey],
        );

        $row = $stmt->fetchAssociative();

        return false === $row ? null : $row;
    }

    private function mapResponse(array $response): LicenseStatus
    {
        $state = (string) ($response['state'] ?? LicenseStatus::STATE_INVALID);
        $expires = isset($response['expires_at'])
            ? new \DateTimeImmutable((string) $response['expires_at'])
            : null;

        return new LicenseStatus(
            state: $state,
            licensee: $response['licensee'] ?? null,
            licensedMajor: isset($response['licensed_major']) ? (int) $response['licensed_major'] : null,
            expiresAt: $expires,
            message: $response['message'] ?? null,
            raw: $response,
        );
    }
}
