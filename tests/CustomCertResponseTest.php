<?php

namespace Pantheon\TerminusGCDN\Tests;

use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\TerminusGCDN\CustomCertApi;
use Pantheon\TerminusGCDN\CustomCertResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CustomCertResponseTest extends TestCase
{
    private const CERT = "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n";

    private static function obj(array $data): object
    {
        return json_decode(json_encode($data));
    }

    public function testHostnameNormalizesAndAcceptsWildcardsOnlyWhenAllowed(): void
    {
        $this->assertSame('www.example.com', CustomCertResponse::hostname(' WWW.Example.com. '));
        $this->assertSame('*.example.com', CustomCertResponse::hostname('*.Example.com', true));
        $this->expectException(TerminusException::class);
        CustomCertResponse::hostname('*.example.com');
    }

    public function testMalformedWildcardRefused(): void
    {
        $this->expectExceptionMessage('must start with "*."');
        CustomCertResponse::hostname('www.*.example.com', true);
    }

    public function testCertId(): void
    {
        $this->assertSame(12, CustomCertResponse::certId('12'));
        foreach (['0', '-1', 'abc', '1.5', ''] as $bad) {
            try {
                CustomCertResponse::certId($bad);
                $this->fail("accepted {$bad}");
            } catch (TerminusException $e) {
                $this->assertStringContainsString('gcdn:cert:list', $e->getMessage());
            }
        }
    }

    public function testCertificateInputFromTextOrFile(): void
    {
        $this->assertSame(self::CERT, CustomCertResponse::certificateInput(self::CERT, 'certificate'));
        $file = tempnam(sys_get_temp_dir(), 'cert');
        file_put_contents($file, self::CERT);
        try {
            $this->assertSame(self::CERT, CustomCertResponse::certificateInput($file, 'certificate'));
        } finally {
            unlink($file);
        }
    }

    public static function privateKeys(): array
    {
        return [
            'pkcs8' => ["-----BEGIN PRIVATE KEY-----\nAAA\n-----END PRIVATE KEY-----\n"],
            'ec' => ["-----BEGIN EC PRIVATE KEY-----\nAAA\n-----END EC PRIVATE KEY-----\n"],
            'rsa' => ["-----BEGIN RSA PRIVATE KEY-----\nAAA\n-----END RSA PRIVATE KEY-----\n"],
            'encrypted' => ["-----BEGIN ENCRYPTED PRIVATE KEY-----\nAAA\n-----END ENCRYPTED PRIVATE KEY-----\n"],
        ];
    }

    #[DataProvider('privateKeys')]
    public function testPrivateKeyRefusedLocally(string $key): void
    {
        $this->expectExceptionMessage('Don\'t upload a private key');
        CustomCertResponse::certificateInput(self::CERT . $key, 'certificate');
    }

    public function testNonPemRefused(): void
    {
        $this->expectExceptionMessage('must be a PEM certificate');
        CustomCertResponse::certificateInput('/no/such/file.pem', 'chain');
    }

    public static function errors(): array
    {
        return [
            'quota relays the server message' => [
                409,
                ['code' => 'quota_exceeded', 'message' => 'Your organization has used all 1 of its custom certificate slots.'],
                'Your organization has used all 1 of its custom certificate slots.',
            ],
            'quota as 429' => [
                429,
                ['code' => 'quota_exceeded', 'message' => 'At the limit.'],
                'At the limit.',
            ],
            'not entitled adds a hint' => [
                403,
                ['code' => 'not_entitled', 'message' => 'Custom certificates require the add-on.'],
                'Custom certificates require the add-on. Contact your account manager',
            ],
            'hostname not found adds domain:add' => [
                404,
                ['code' => 'hostname_not_found', 'message' => 'x.example.com isn\'t a domain on this environment.'],
                '`terminus domain:add my-site.live <domain>`',
            ],
            'not cloudflare adds upgrade help' => [
                422,
                ['code' => 'hostname_not_cloudflare', 'message' => 'Not on Next-Gen GCDN.'],
                'gcdn:upgrade',
            ],
            'delete conflict lists domains' => [
                409,
                [
                    'code' => 'certificate_delete_conflict',
                    'message' => 'Certificate 5 can\'t be deleted here.',
                    'hostnames' => [['hostname' => 'www.example.com', 'reason' => 'uses_duplicate_certificate']],
                ],
                'Domains: www.example.com.',
            ],
            'unknown code with no message' => [422, ['code' => 'something_new'], '(something_new)'],
            'unavailable' => [503, ['code' => 'unavailable', 'message' => 'x'], CustomCertApi::UNAVAILABLE_MESSAGE],
            'plain 401' => [401, 'Not Authorized. No identity presented.', 'auth:login'],
            'plain 404 is the role message' => [404, 'Not found.', 'Team Member or higher'],
            'plain 403' => [403, null, 'You don\'t have access to my-site.live'],
            'plain 5xx' => [502, null, CustomCertApi::UNAVAILABLE_MESSAGE],
            'other' => [418, null, 'HTTP 418'],
        ];
    }

    #[DataProvider('errors')]
    public function testErrorMessage(int $status, $body, string $expected): void
    {
        $data = is_array($body) ? self::obj($body) : $body;
        $this->assertStringContainsString($expected, CustomCertResponse::errorMessage($status, $data, 'my-site.live'));
    }

    public function testSuccessHasNoError(): void
    {
        $this->assertNull(CustomCertResponse::errorMessage(200, null, 'x'));
        $this->assertNull(CustomCertResponse::errorMessage(201, null, 'x'));
    }

    public function testServerMessageControlCharactersRemoved(): void
    {
        $message = CustomCertResponse::errorMessage(409, self::obj(['code' => 'x', 'message' => "a\x1b[31mb\nc"]), 's');
        $this->assertSame('a [31mb c', $message);
    }


    public function testLatestExpiringFirst(): void
    {
        $sorted = CustomCertResponse::latestExpiringFirst([
            self::obj(['id' => 1, 'expires' => '2027-03-01T00:00:00Z']),
            self::obj(['id' => 2]),
            self::obj(['id' => 9, 'expires' => '2027-06-01T00:00:00Z']),
            self::obj(['id' => 10, 'expires' => '2027-06-01T00:00:00Z']),
            'not a certificate',
        ]);
        // Later expiry first; the same expiry: the higher ID (compared as numbers, so 10 before 9); no expiry last.
        $this->assertSame([10, 9, 1, 2], array_map(fn($cert) => $cert->id, $sorted));
    }
    public function testCertificateRows(): void
    {
        $now = new \DateTimeImmutable('2026-12-04T00:00:00Z');
        $rows = CustomCertResponse::certificateRows([
            self::obj(['id' => 1, 'hostnames' => ['example.com', 'www.example.com'], 'serving_hostnames' => ['www.example.com'], 'status' => 'Uploaded', 'expires' => '2027-03-01T00:00:00Z', 'state' => 'retiring', 'retiring_for' => 2, 'retiring_since' => '2026-12-03T10:00:00Z']),
            self::obj(['id' => 2, 'hostnames' => ['example.com'], 'serving_hostnames' => ['example.com'], 'status' => 'Uploaded', 'expires' => '2026-12-20T00:00:00Z', 'state' => 'inheriting', 'inherits_from' => [1]]),
            self::obj(['id' => 3, 'hostnames' => ['old.example.com'], 'serving_hostnames' => [], 'status' => 'Uploaded', 'expires' => '2026-11-01T00:00:00Z', 'state' => 'expired']),
            self::obj(['id' => 4, 'hostnames' => ['shop.example.com'], 'serving_hostnames' => [], 'status' => 'Uploaded', 'expires' => '2027-06-01T00:00:00Z', 'state' => 'retired']),
            self::obj(['id' => 5, 'hostnames' => ['a.example.com'], 'status' => 'UploadFailed', 'expires' => '2027-06-01T00:00:00Z', 'state' => 'failed']),
            self::obj(['id' => 6, 'hostnames' => ['b.example.com'], 'status' => 'UploadPending', 'expires' => '2027-06-01T00:00:00Z', 'state' => 'pending']),
        ], $now);

        $this->assertSame(['id', 'environment', 'hostnames', 'serving', 'state', 'status', 'expires'], array_keys($rows[0]));
        $this->assertSame('Retiring: being replaced by 2 since 2026-12-03', $rows[0]['state']);
        $this->assertSame('Active', $rows[0]['status']);
        $this->assertSame('www.example.com', $rows[0]['serving']);
        $this->assertSame(['Replacing 1', 'Expiring soon'], [$rows[1]['state'], $rows[1]['status']]);
        $this->assertSame(['Expired', 'Expired'], [$rows[2]['state'], $rows[2]['status']]);
        $this->assertSame('Retired: serves no domain', $rows[3]['state']);
        $this->assertSame(['Failed: serves no domain', 'Failed'], [$rows[4]['state'], $rows[4]['status']]);
        $this->assertSame(['Installing', 'Installing'], [$rows[5]['state'], $rows[5]['status']]);
        $this->assertSame('2027-03-01', $rows[0]['expires']);
    }

    public function testUploadRows(): void
    {
        $rows = CustomCertResponse::uploadRows(self::obj([
            'applied_hostnames' => ['example.com'],
            'skipped_hostnames' => [
                ['hostname' => 'blog.example.com', 'reason' => 'has_other_custom_cert'],
                ['hostname' => 'old.example.com', 'reason' => 'different_zone'],
            ],
            'failed_hostnames' => ['shop.example.com'],
        ]));
        $this->assertSame(['example.com', 'blog.example.com', 'old.example.com', 'shop.example.com'], array_column($rows, 'hostname'));
        $this->assertSame('Installed', $rows[0]['result']);
        $this->assertStringContainsString('gcdn:cert:apply', $rows[1]['result']);
        $this->assertStringContainsString('another Cloudflare zone', $rows[2]['result']);
        $this->assertStringStartsWith('Failed', $rows[3]['result']);
    }

    public function testServingHostnamesFallsBackToNonWildcardNames(): void
    {
        $this->assertSame(['www.example.com'], CustomCertResponse::servingHostnames(self::obj(['serving_hostnames' => ['www.example.com']])));
        $this->assertSame([], CustomCertResponse::servingHostnames(self::obj(['serving_hostnames' => []])));
        $this->assertSame(['example.com'], CustomCertResponse::servingHostnames(self::obj(['hostnames' => ['example.com', '*.example.com']])));
    }
}
