<?php

namespace Pantheon\TerminusGCDN\Tests\Commands;

use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\TerminusGCDN\Commands\CustomCertCommand;
use Pantheon\TerminusGCDN\Tests\Support\CommandHarness;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;

/**
 * gcdn:cert:* at the command level. CustomCertResponseTest covers the
 * messages, input checks and rows.
 */
final class CustomCertCommandTest extends CommandHarness
{
    private const CERTS = '#^sites/[^/]+/environments/live/custom-certs$#';
    private const CSRS = '#^sites/[^/]+/environments/live/custom-certs/csrs$#';
    private const ALLOTMENT = '#^sites/[^/]+/custom-cert-allotment$#';
    private const CERT_PEM = "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n";
    private const CSR_PEM = "-----BEGIN CERTIFICATE REQUEST-----\nMIIC\n-----END CERTIFICATE REQUEST-----\n";

    private static function obj(array $data)
    {
        return json_decode(json_encode($data));
    }

    private function command(): CustomCertCommand
    {
        $cmd = new CustomCertCommand();
        $this->wire($cmd);
        return $cmd;
    }

    /** Answers confirmations: true is -y, false is a non-interactive "no". */
    private function answer(CustomCertCommand $cmd, bool $yes): void
    {
        $input = new ArrayInput(
            $yes ? ['--yes' => true] : [],
            new InputDefinition([new InputOption('yes', 'y', InputOption::VALUE_NONE)])
        );
        $input->setInteractive(false);
        $cmd->setInput($input);
    }

    private function allotment(array $overrides = []): void
    {
        $this->on('GET', self::ALLOTMENT, $this->apiResult(200, self::obj($overrides + [
            'entitled' => true,
            'limit' => 3,
            'used' => 1,
            'remaining' => 2,
            'records' => 2,
            'ceiling' => 6,
            'source' => 'org_settings',
            'self_service_enabled' => true,
        ])));
    }

    private function certList(): void
    {
        $this->on('GET', self::CERTS, $this->apiResult(200, self::obj([
            ['id' => 12, 'hostnames' => ['example.com', '*.example.com'], 'serving_hostnames' => ['example.com', 'www.example.com'], 'status' => 'Uploaded', 'expires' => '2027-03-01T00:00:00Z', 'state' => 'primary', 'inherits_from' => [], 'retiring_for' => null],
            ['id' => 13, 'hostnames' => ['old.example.com'], 'serving_hostnames' => [], 'status' => 'Uploaded', 'expires' => '2027-03-01T00:00:00Z', 'state' => 'retired', 'inherits_from' => [], 'retiring_for' => null],
        ])));
    }

    public function testAllotment(): void
    {
        $cmd = $this->command();
        $this->allotment();
        $props = $cmd->allotment('my-site.live')->getArrayCopy();
        $this->assertSame(['entitled' => 'Yes', 'limit' => 3, 'used' => 1, 'remaining' => 2, 'records' => 2, 'ceiling' => 6], $props);
        $this->assertSame(['SITES.GET my-site', 'GET sites/' . self::SITE_ID . '/custom-cert-allotment'], array_slice($this->callLog(), -2));
    }

    public function testAllotmentFromAnOlderServerOmitsStorage(): void
    {
        $cmd = $this->command();
        $this->on('GET', self::ALLOTMENT, $this->apiResult(200, self::obj(['entitled' => true, 'limit' => 5, 'used' => 0, 'remaining' => 5])));
        $this->assertSame(['entitled', 'limit', 'used', 'remaining'], array_keys($cmd->allotment('my-site.live')->getArrayCopy()));

        $this->on('GET', self::CERTS, $this->apiResult(200, []));
        $cmd->listCertificates('my-site.live');
        $this->assertStringContainsString('0 of 5 used by this site\'s organization.', $this->logger->text());
        $this->assertStringNotContainsString('stored', $this->logger->text());
    }

    public function testAllotmentWarnsWhenOrgIsNotInTheRollout(): void
    {
        $cmd = $this->command();
        $this->allotment(['self_service_enabled' => false]);
        $cmd->allotment('my-site.live');
        $this->assertStringContainsString('aren\'t available for this site\'s organization yet', $this->logger->text());
    }

    public function testCsrPrintsPemAndSendsNormalizedHostnames(): void
    {
        $cmd = $this->command();
        $this->allotment();
        $this->on('POST', self::CSRS, $this->apiResult(201, self::obj(['csr_pem' => self::CSR_PEM, 'hostnames' => ['example.com', '*.example.com']])));

        $cmd->csr('my-site.live', ['Example.com', '*.example.com', 'example.com.']);

        [[, $path, $options]] = $this->writes();
        $this->assertSame('sites/' . self::SITE_ID . '/environments/live/custom-certs/csrs', $path);
        $this->assertSame(['hostnames' => ['example.com', '*.example.com']], $options['form_params']);
        $this->assertStringContainsString('BEGIN CERTIFICATE REQUEST', $this->plain());
        $this->assertStringContainsString('gcdn:cert:upload my-site.live', $this->logger->text());
    }

    public function testCsrWritesFileAndWarnsWithoutAFreeSlot(): void
    {
        $cmd = $this->command();
        $this->allotment(['remaining' => 0, 'used' => 3]);
        $this->on('POST', self::CSRS, $this->apiResult(201, self::obj(['csr_pem' => self::CSR_PEM])));
        $file = sys_get_temp_dir() . '/gcdn-cert-test-' . uniqid() . '.csr';
        try {
            $cmd->csr('my-site.live', ['www.example.com'], ['file' => $file]);
            $this->assertSame(self::CSR_PEM, file_get_contents($file));
        } finally {
            @unlink($file);
        }
        $this->assertStringContainsString('only if it renews a certificate in use', $this->logger->text());
        $this->assertStringNotContainsString('BEGIN', $this->plain());
    }

    public function testCsrRefusesExistingFileBeforeAnyRequest(): void
    {
        $cmd = $this->command();
        $file = tempnam(sys_get_temp_dir(), 'csr');
        try {
            $this->expectExceptionMessage('already exists');
            $cmd->csr('my-site.live', ['www.example.com'], ['file' => $file]);
        } finally {
            unlink($file);
            $this->assertSame([], $this->calls);
        }
    }

    public function testCsrListAndPem(): void
    {
        $cmd = $this->command();
        $this->on('GET', self::CSRS, $this->apiResult(200, self::obj([
            ['hostnames' => ['example.com', '*.example.com'], 'created_at' => '2026-12-04T05:41:10Z', 'csr_pem' => self::CSR_PEM],
        ])));
        $rows = $cmd->listCsrs('my-site.live')->getArrayCopy();
        $this->assertSame([['hostnames' => 'example.com, *.example.com', 'created_at' => '2026-12-04T05:41:10Z']], $rows);

        $this->assertNull($cmd->listCsrs('my-site.live', ['pem' => true]));
        $out = $this->plain();
        $this->assertStringContainsString("# example.com, *.example.com\n-----BEGIN CERTIFICATE REQUEST-----", $out);
    }

    public function testUploadSendsCertificateChainContactAndDeleteRetired(): void
    {
        $cmd = $this->command();
        $this->on('POST', self::CERTS, $this->apiResult(201, self::obj([
            'id' => 81,
            'hostnames' => ['example.com', '*.example.com'],
            'applied_hostnames' => ['example.com', 'www.example.com'],
            'skipped_hostnames' => [['hostname' => 'blog.example.com', 'reason' => 'has_other_custom_cert']],
            'failed_hostnames' => [],
            'expires' => '2027-03-04T00:16:44Z',
            'contact' => ['email' => 'it@example.com', 'first_name' => 'Jane', 'last_name' => 'Doe'],
            'auto_deleted' => [
                ['id' => 13, 'environment' => 'live', 'reason' => 'retired'],
                ['id' => 14, 'environment' => 'live', 'reason' => null],
            ],
        ])));

        $rows = $cmd->upload('my-site.live', self::CERT_PEM, [
            'chain' => self::CERT_PEM,
            'contact-email' => 'it@example.com',
            'contact-first-name' => ' ',
            'delete-retired' => true,
        ])->getArrayCopy();

        [[, , $options]] = $this->writes();
        $this->assertSame(
            ['certificate_pem' => self::CERT_PEM, 'chain_pem' => self::CERT_PEM, 'contact' => ['email' => 'it@example.com'], 'delete_retired' => true],
            $options['form_params']
        );
        $this->assertSame(['example.com', 'www.example.com', 'blog.example.com'], array_column($rows, 'hostname'));
        $log = $this->logger->text();
        $this->assertStringContainsString('Deleted certificate 13 (retired, served no domain) to make room.', $log);
        $this->assertStringContainsString('Deleted certificate 14 (served no domain) to make room.', $log);
        $this->assertStringNotContainsString('(, served', $log);
        $this->assertStringContainsString('Uploaded certificate 81, which expires 2027-03-04.', $log);
        $this->assertStringContainsString('Expiry contact: Jane Doe it@example.com', $log);
    }

    public function testUploadMinimalBodyAndAlreadyUploaded(): void
    {
        $cmd = $this->command();
        $this->on('POST', self::CERTS, $this->apiResult(200, self::obj([
            'id' => 81, 'applied_hostnames' => ['example.com'], 'skipped_hostnames' => [], 'failed_hostnames' => [],
            'expires' => '2027-03-04T00:16:44Z', 'contact' => ['email' => 'dev@example.com'], 'already_uploaded' => true,
        ])));
        $cmd->upload('my-site.live', self::CERT_PEM);
        $this->assertSame(['certificate_pem' => self::CERT_PEM], $this->writes()[0][2]['form_params']);
        $this->assertStringContainsString('already uploaded as certificate 81', $this->logger->text());
    }

    public function testUploadRefusesPrivateKeyWithoutAnyRequest(): void
    {
        $cmd = $this->command();
        try {
            $cmd->upload('my-site.live', self::CERT_PEM . "-----BEGIN PRIVATE KEY-----\nAA\n-----END PRIVATE KEY-----\n");
            $this->fail('private key accepted');
        } catch (TerminusException $e) {
            $this->assertStringContainsString('Nothing was sent', $e->getMessage());
        }
        try {
            $cmd->upload('my-site.live', self::CERT_PEM, ['chain' => "-----BEGIN EC PRIVATE KEY-----\nAA\n-----END EC PRIVATE KEY-----\n"]);
            $this->fail('private key in chain accepted');
        } catch (TerminusException $e) {
            $this->assertStringContainsString('private key', $e->getMessage());
        }
        $this->assertSame([], $this->calls);
    }

    public function testUploadAtTheCeilingShowsTheServerMessage(): void
    {
        $cmd = $this->command();
        $message = 'Your organization stores 2 custom certificates, the most it can (twice its limit of 1). '
            . 'These no longer serve any hostname: certificate 13 (live environment).';
        $this->on('POST', self::CERTS, $this->apiResult(409, self::obj(['code' => 'quota_exceeded', 'message' => $message, 'retired' => [['id' => 13]]])));
        $this->expectExceptionMessage($message);
        $cmd->upload('my-site.live', self::CERT_PEM);
    }

    public function testApply(): void
    {
        $cmd = $this->command();
        $this->on('POST', '#/custom-certs/12/hostnames$#', $this->apiResult(200, self::obj(['id' => 12, 'hostname' => 'shop.example.com'])));
        $cmd->apply('my-site.live', '12', 'Shop.Example.com');
        $this->assertSame(['hostname' => 'shop.example.com'], $this->writes()[0][2]['form_params']);
        $this->assertStringContainsString('Applied certificate 12 to shop.example.com.', $this->logger->text());
    }

    public function testApplyRejectsBadIdsLocally(): void
    {
        $cmd = $this->command();
        $this->expectExceptionMessage('must be a number');
        try {
            $cmd->apply('my-site.live', 'twelve', 'shop.example.com');
        } finally {
            $this->assertSame([], $this->calls);
        }
    }

    public function testListRowsAndAllotmentNotice(): void
    {
        $cmd = $this->command();
        $this->certList();
        $this->allotment(['used' => 3, 'remaining' => 0, 'records' => 4]);
        $rows = $cmd->listCertificates('my-site.live')->getArrayCopy();
        // The same expiry: the higher ID first.
        $this->assertSame(['13', '12'], array_column($rows, 'id'));
        $this->assertSame(['Retired: serves no domain', 'In use'], array_column($rows, 'state'));
        $this->assertSame(['live', 'live'], array_column($rows, 'environment'));
        $log = $this->logger->text();
        $this->assertStringContainsString('Custom certificates: 3 of 3 used by this site\'s organization (4 stored, up to 6).', $log);
        $this->assertStringContainsString('renewals of certificates in use still work', $log);
    }

    /** Runs gcdn:cert:list with the --format/--fields/--field options Terminus adds, as a terminal would. */
    private function listAs(CustomCertCommand $cmd, array $args, array $options = ['plain' => false], string $target = 'my-site.live')
    {
        $cmd->setInput(new ArrayInput($args, new InputDefinition([
            new InputOption('format', '', InputOption::VALUE_REQUIRED, '', 'table'),
            new InputOption('fields', '', InputOption::VALUE_REQUIRED, '', ''),
            new InputOption('field', '', InputOption::VALUE_REQUIRED, '', ''),
        ])));
        return $cmd->listCertificates($target, $options);
    }

    private function renewalList(): void
    {
        $this->on('GET', self::CERTS, $this->apiResult(200, self::obj([
            ['id' => 5007082035347456, 'hostnames' => ['ccert-c.infulladhd.com', 'ccert-d.infulladhd.com'], 'serving_hostnames' => ['ccert-d.infulladhd.com'], 'status' => 'Uploaded', 'expires' => '2036-03-04T19:49:44Z', 'state' => 'retiring', 'retiring_for' => 6081178429030400, 'retiring_since' => '2026-12-04T21:04:22Z', 'inherits_from' => []],
            ['id' => 6081178429030400, 'hostnames' => ['*.ccert-c.infulladhd.com', 'ccert-c.infulladhd.com'], 'serving_hostnames' => ['ccert-c.infulladhd.com'], 'status' => 'Uploaded', 'expires' => '2036-03-04T19:58:12Z', 'state' => 'inheriting', 'retiring_for' => null, 'inherits_from' => [5007082035347456]],
        ])));
        $this->allotment(['limit' => 1, 'used' => 1, 'remaining' => 0, 'records' => 2, 'ceiling' => 2]);
    }

    public function testListPrintsOneTablePerCertificateThatFitsAnEightyColumnTerminal(): void
    {
        putenv('COLUMNS=80');
        $cmd = $this->command();
        $this->renewalList();
        $this->assertNull($this->listAs($cmd, []));
        $out = $this->plain();
        foreach (explode("\n", rtrim($out)) as $line) {
            $this->assertLessThanOrEqual(80, mb_strlen($line), $line);
        }
        // IDs and domains whole, one domain per line.
        $this->assertMatchesRegularExpression('/^│ Certificate 5007082035347456 +│$/mu', $out);
        $this->assertMatchesRegularExpression('/^│ Renewal +│ Retiring: being replaced by 6081178429030400 since 2026-12-04 +│$/mu', $out);
        $this->assertMatchesRegularExpression('/^│ Renewal +│ Replacing 5007082035347456 +│$/mu', $out);
        $this->assertMatchesRegularExpression('/^│ Domains +│ \*\.ccert-c\.infulladhd\.com +│\n│ +│ ccert-c\.infulladhd\.com +│$/mu', $out);
        $this->assertMatchesRegularExpression('/^│ Serving +│ ccert-d\.infulladhd\.com +│$/mu', $out);
        $this->assertSame(2, substr_count($out, '┌'));
    }

    public function testListWrapsLongValuesAtTheirPartsInAVeryNarrowTerminal(): void
    {
        putenv('COLUMNS=40');
        $cmd = $this->command();
        $this->renewalList();
        $this->listAs($cmd, []);
        $out = $this->plain();
        foreach (explode("\n", rtrim($out)) as $line) {
            $this->assertLessThanOrEqual(40, mb_strlen($line), $line);
        }
        $this->assertStringContainsString('6081178429030400', $out);
    }

    public function testListFormatAndFieldsStillReturnRows(): void
    {
        $cmd = $this->command();
        $this->renewalList();
        $rows = $this->listAs($cmd, ['--format' => 'json'])->getArrayCopy();
        $this->assertSame(['6081178429030400', '5007082035347456'], array_column($rows, 'id'));

        $this->renewalList();
        $this->assertCount(2, $this->listAs($cmd, ['--fields' => 'id,state'])->getArrayCopy());
        $this->assertSame('', $this->plain());
    }

    public function testListPlainPrintsLabelValueLines(): void
    {
        $cmd = $this->command();
        $this->renewalList();
        $this->assertNull($this->listAs($cmd, [], ['plain' => true]));
        $out = $this->plain();
        $this->assertStringContainsString("Certificate 6081178429030400\nRenewal: Replacing 5007082035347456\nStatus: Active\nExpires: 2036-03-04\nServing: ccert-c.infulladhd.com\nDomains: *.ccert-c.infulladhd.com\nDomains: ccert-c.infulladhd.com\n", $out);
        $this->assertStringNotContainsString('│', $out);
    }

    /** n certificates expiring a day apart (id 1 first), for the limit tests. */
    private function manyCerts(int $n, string $envPattern = '#^sites/[^/]+/environments/live/custom-certs$#'): void
    {
        $certs = [];
        for ($i = 1; $i <= $n; $i++) {
            $certs[] = ['id' => $i, 'hostnames' => ["c{$i}.example.com"], 'serving_hostnames' => ["c{$i}.example.com"], 'status' => 'Uploaded', 'expires' => sprintf('2036-01-%02dT00:00:00Z', $i), 'state' => 'primary'];
        }
        $this->on('GET', $envPattern, $this->apiResult(200, self::obj($certs)));
    }

    public function testListShowsTenLatestExpiringByDefault(): void
    {
        $cmd = $this->command();
        $this->manyCerts(12);
        $this->allotment();
        $rows = $this->listAs($cmd, ['--format' => 'json'], ['limit' => CustomCertCommand::LIST_LIMIT, 'all' => false, 'plain' => false])->getArrayCopy();
        $this->assertSame(['12', '11', '10', '9', '8', '7', '6', '5', '4', '3'], array_column($rows, 'id'));
        $this->assertStringContainsString('Showing 10 of 12 certificates, latest-expiring first. Use --all to list every one', $this->logger->text());
    }

    public function testListLimitAndAll(): void
    {
        $cmd = $this->command();
        $this->manyCerts(12);
        $this->allotment();
        $this->assertCount(3, $this->listAs($cmd, ['--format' => 'json'], ['limit' => '3', 'all' => false, 'plain' => false])->getArrayCopy());
        $this->assertCount(12, $this->listAs($cmd, ['--format' => 'json'], ['limit' => '3', 'all' => true, 'plain' => false])->getArrayCopy());
    }

    public function testListUnderTheLimitHasNoShowingNotice(): void
    {
        $cmd = $this->command();
        $this->manyCerts(10);
        $this->allotment();
        $this->assertCount(10, $this->listAs($cmd, ['--format' => 'json'], ['limit' => 10, 'all' => false, 'plain' => false])->getArrayCopy());
        $this->assertStringNotContainsString('Showing', $this->logger->text());
    }

    public function testListRefusesABadLimitBeforeAnyRequest(): void
    {
        $cmd = $this->command();
        $this->expectExceptionMessage('--limit must be a whole number of 1 or more');
        try {
            $cmd->listCertificates('my-site.live', ['limit' => '0', 'all' => false, 'plain' => false]);
        } finally {
            $this->assertSame([], $this->calls);
        }
    }

    public function testListWholeSiteReadsEveryEnvironment(): void
    {
        putenv('COLUMNS=80');
        $this->environmentIds = ['dev', 'test', 'live', 'feature1'];
        $cmd = $this->command();
        foreach (['dev' => [], 'test' => [], 'feature1' => [
            ['id' => 31, 'hostnames' => ['feature1.example.com'], 'serving_hostnames' => ['feature1.example.com'], 'status' => 'Uploaded', 'expires' => '2036-06-01T00:00:00Z', 'state' => 'primary'],
        ]] as $env => $certs) {
            $this->on('GET', "#^sites/[^/]+/environments/{$env}/custom-certs$#", $this->apiResult(200, self::obj($certs)));
        }
        $this->renewalList();
        $this->assertNull($this->listAs($cmd, [], ['limit' => 10, 'all' => false, 'plain' => false], 'my-site'));
        $out = $this->plain();

        $paths = array_column(array_filter($this->calls, fn($call) => str_contains($call[1], '/custom-certs')), 1);
        $this->assertSame(['dev', 'test', 'live', 'feature1'], array_map(fn($path) => explode('/', $path)[3], $paths));
        // Latest-expiring first across environments, each with its environment.
        $this->assertMatchesRegularExpression('/Certificate 31 .*\n.*\n│ Environment +│ feature1 +│$/mu', $out);
        $this->assertMatchesRegularExpression('/^│ Environment +│ live +│$/mu', $out);
        $this->assertLessThan(strpos($out, 'Certificate 6081178429030400'), strpos($out, 'Certificate 31'));
        $this->assertSame(3, substr_count($out, '┌'));
    }

    public function testListOneEnvironmentHasNoEnvironmentRow(): void
    {
        $cmd = $this->command();
        $this->renewalList();
        $this->listAs($cmd, []);
        $this->assertStringNotContainsString('Environment', $this->plain());
        $this->assertCount(1, array_filter($this->calls, fn($call) => str_contains($call[1], '/custom-certs')));
    }

    public function testListStillWorksWhenAllotmentFails(): void
    {
        $cmd = $this->command();
        $this->certList();
        $this->on('GET', self::ALLOTMENT, $this->apiResult(503, self::obj(['code' => 'unavailable'])));
        $this->assertCount(2, $cmd->listCertificates('my-site.live')->getArrayCopy());
        $this->assertStringNotContainsString('Custom certificates:', $this->logger->text());
    }

    public function testRemoveDeclinedChangesNothing(): void
    {
        $cmd = $this->command();
        $this->answer($cmd, false);
        $cmd->remove('my-site.live', '12', 'www.example.com');
        $this->assertSame([], $this->writes());
        $this->assertStringContainsString('Nothing was changed.', $this->logger->text());
    }

    public function testRemoveWithYes(): void
    {
        $cmd = $this->command();
        $this->answer($cmd, true);
        $this->on('DELETE', '#/custom-certs/12/hostnames/www.example.com$#', $this->apiResult(200, self::obj(['id' => 12, 'hostname' => 'www.example.com'])));
        $cmd->remove('my-site.live', '12', 'www.example.com');
        $this->assertCount(1, $this->writes());
        $log = $this->logger->text();
        $this->assertStringContainsString('Removed certificate 12 from www.example.com.', $log);
        $this->assertStringContainsString('terminus gcdn:verify my-site.live <domain>', $log);
    }

    public function testRemoveHostnameOnAnotherCertificate(): void
    {
        $cmd = $this->command();
        $this->answer($cmd, true);
        $this->on('DELETE', '#/hostnames/www.example.com$#', $this->apiResult(409, self::obj([
            'code' => 'hostname_has_other_certificate',
            'message' => 'www.example.com is using a different custom certificate, not certificate 12.',
        ])));
        $this->expectExceptionMessage('using a different custom certificate');
        $cmd->remove('my-site.live', '12', 'www.example.com');
    }

    public function testDeleteDeclinedShowsTheDomainsThatWouldSwitch(): void
    {
        $cmd = $this->command();
        $this->certList();
        $this->answer($cmd, false);
        $cmd->delete('my-site.live', '12');
        $this->assertSame([], $this->writes());
        $this->assertStringContainsString('Nothing was deleted.', $this->logger->text());
    }

    public function testDeleteWithYesReportsRevertedAndSkipped(): void
    {
        $cmd = $this->command();
        $this->certList();
        $this->answer($cmd, true);
        $this->on('DELETE', '#/custom-certs/12$#', $this->apiResult(200, self::obj([
            'id' => 12, 'reverted_hostnames' => ['example.com'], 'skipped_hostnames' => ['www.example.com'],
        ])));
        $cmd->delete('my-site.live', '12');
        $log = $this->logger->text();
        $this->assertStringContainsString('Deleted certificate 12.', $log);
        $this->assertStringContainsString('Kept their current certificate: www.example.com.', $log);
        $this->assertStringContainsString('Switching to Pantheon\'s managed certificate: example.com.', $log);
    }

    public function testDeleteRetiredCertificateHasNoRevertNotice(): void
    {
        $cmd = $this->command();
        $this->certList();
        $this->answer($cmd, true);
        $this->on('DELETE', '#/custom-certs/13$#', $this->apiResult(200, self::obj(['id' => 13, 'reverted_hostnames' => [], 'skipped_hostnames' => []])));
        $cmd->delete('my-site.live', '13');
        $this->assertStringNotContainsString('managed certificate replaces', $this->logger->text());
    }

    public function testDeleteUnknownCertificateRefusedBeforeDeleting(): void
    {
        $cmd = $this->command();
        $this->certList();
        $this->answer($cmd, true);
        try {
            $cmd->delete('my-site.live', '99');
            $this->fail('deleted an unknown certificate');
        } catch (TerminusException $e) {
            $this->assertStringContainsString('Certificate 99 isn\'t on my-site.live', $e->getMessage());
        }
        $this->assertSame([], $this->writes());
    }

    public function testRoleTooLowGetsThePlainTextNotFoundMessage(): void
    {
        $cmd = $this->command();
        $this->on('GET', self::CERTS, $this->apiResult(404, 'Not found.'));
        $this->expectExceptionMessage('Team Member or higher');
        $cmd->listCertificates('my-site.live');
    }

    public function testRetriesExhaustedBecomeTheUnavailableMessage(): void
    {
        $cmd = $this->command();
        $this->on('POST', self::CERTS, function () {
            throw new TerminusException('HTTP request has failed with error "Maximum retry attempts reached".');
        });
        $this->expectExceptionMessage('gcdn:cert:list');
        $cmd->upload('my-site.live', self::CERT_PEM);
    }
}
