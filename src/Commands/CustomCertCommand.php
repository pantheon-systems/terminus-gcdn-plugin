<?php

namespace Pantheon\TerminusGCDN\Commands;

use Consolidation\OutputFormatters\StructuredData\PropertyList;
use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\Request\RequestAwareInterface;
use Pantheon\Terminus\Request\RequestAwareTrait;
use Pantheon\Terminus\Request\RequestOperationResult;
use Pantheon\Terminus\Site\SiteAwareInterface;
use Pantheon\Terminus\Site\SiteAwareTrait;
use Pantheon\TerminusGCDN\CustomCertApi;
use Pantheon\TerminusGCDN\CustomCertResponse;

/**
 * Class CustomCertCommand.
 *
 * Customer custom certificates on Next-Gen GCDN: generate a CSR,
 * upload the certificate a CA signs from it, apply it to more domains, and
 * revert to Pantheon's managed certificate. Pantheon generates and keeps the
 * private key; customers never send one.
 *
 * Thin client of Pantheon's custom certificate API routes, which check the
 * site role, the organization's custom certificate add-on and limit, and the
 * certificate. Errors are shown as the API sends them.
 *
 * @package Pantheon\TerminusGCDN\Commands
 */
class CustomCertCommand extends TerminusCommand implements SiteAwareInterface, RequestAwareInterface
{
    use SiteAwareTrait;
    use RequestAwareTrait;
    use DomainOutputTrait;

    /** How many certificates gcdn:cert:list shows unless --limit or --all says otherwise. */
    public const LIST_LIMIT = 10;

    /**
     * Shows the custom certificate allotment of a site's organization.
     *
     * The limit is set per organization. A certificate counts while it serves
     * a domain; a certificate and the renewal replacing it count once, and
     * certificates that serve no domain or have expired don't count. Every
     * stored certificate counts toward a ceiling of twice the limit.
     *
     * @authorize
     *
     * @command gcdn:cert:allotment
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     *
     * @field-labels
     *     entitled: Custom certificates enabled
     *     limit: Limit
     *     used: Used
     *     remaining: Remaining
     *     records: Stored
     *     ceiling: Most that can be stored
     * @return \Consolidation\OutputFormatters\StructuredData\PropertyList
     *
     * @usage <site>.<env> Shows the allotment of <site>'s organization.
     * @usage <site>.<env> --format=json Machine-readable output.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function allotment($site_env)
    {
        [$site, , $label] = $this->target($site_env);
        $allotment = CustomCertResponse::objectBody($this->call((new CustomCertApi($this->request()))->allotment($site->id), $label));
        if (isset($allotment->self_service_enabled) && $allotment->self_service_enabled === false) {
            $this->log()->warning(
                'Self-service custom certificates aren\'t available for this site\'s organization yet. '
                . 'Contact Pantheon Support to manage custom certificates.'
            );
        }

        $properties = [
            'entitled' => !empty($allotment->entitled) ? 'Yes' : 'No',
            'limit' => (int) ($allotment->limit ?? 0),
            'used' => (int) ($allotment->used ?? 0),
            'remaining' => (int) ($allotment->remaining ?? 0),
        ];
        // records and ceiling come with the renewal rules; older servers don't send them.
        if (isset($allotment->records, $allotment->ceiling)) {
            $properties['records'] = (int) $allotment->records;
            $properties['ceiling'] = (int) $allotment->ceiling;
        }
        return new PropertyList($properties);
    }

    /**
     * Generates a certificate signing request (CSR) for custom domains.
     *
     * Have your CA sign the CSR, then upload the certificate with
     * `terminus gcdn:cert:upload`. Pantheon generates and keeps the private
     * key (ECDSA P-256), so there's no key to download or upload.
     *
     * Each domain must be a custom domain on the environment, served by
     * Next-Gen GCDN; it doesn't need to be verified yet. Wildcards
     * (`*.example.com`) cover one level, and a wildcard's base doesn't have to
     * be on the environment. The first domain becomes the common name. The
     * CSR's organization and location fields are Pantheon's; your CA uses its
     * own validated details for your certificate.
     *
     * @authorize
     *
     * @command gcdn:cert:csr
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     * @param array $hostnames Domains the certificate will cover
     * @option file Write the CSR to this file instead of printing it
     *
     * @usage <site>.<env> example.com www.example.com Generates a CSR for both domains and prints it.
     * @usage <site>.<env> example.com "*.example.com" --file=example.csr Writes a wildcard CSR to example.csr.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function csr($site_env, array $hostnames, $options = ['file' => null])
    {
        if (empty($hostnames)) {
            throw new TerminusException('Name at least one domain.');
        }
        $normalized = [];
        foreach ($hostnames as $hostname) {
            $hostname = CustomCertResponse::hostname((string) $hostname, true);
            if (!in_array($hostname, $normalized, true)) {
                $normalized[] = $hostname;
            }
        }
        $file = (string) ($options['file'] ?? '');
        if ($file !== '' && file_exists($file)) {
            throw new TerminusException(sprintf('%s already exists. Choose another --file.', $file));
        }

        [$site, $env, $label] = $this->target($site_env);
        $api = new CustomCertApi($this->request());
        $this->warnAboutAllotment($api, $site->id);

        $csr = CustomCertResponse::objectBody($this->call($api->createCsr($site->id, $env->id, $normalized), $label));
        $pem = (string) ($csr->csr_pem ?? '');
        if (strpos($pem, '-----BEGIN CERTIFICATE REQUEST-----') === false) {
            throw new TerminusException(CustomCertResponse::MALFORMED_MESSAGE);
        }

        if ($file !== '') {
            if (@file_put_contents($file, $pem) === false) {
                throw new TerminusException(sprintf('Couldn\'t write %s. The CSR is listed by `terminus gcdn:cert:csr:list %s --pem`.', $file, $label));
            }
            $this->log()->notice('Wrote the CSR to {file}.', ['file' => $file]);
        } else {
            $this->output()->writeln(rtrim($pem));
        }
        $this->log()->notice(
            'Next: have your CA sign this CSR, then run `terminus gcdn:cert:upload {site_env} <certificate-file>`. '
            . 'To download it again later: `terminus gcdn:cert:csr:list {site_env} --pem`.',
            ['site_env' => $label]
        );
    }

    /**
     * Lists the pending CSRs of an environment.
     *
     * A CSR stays pending until a certificate signed from it is uploaded.
     * Use --pem to print them again instead of generating a new one.
     *
     * @authorize
     *
     * @command gcdn:cert:csr:list
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     * @option pem Print each CSR's PEM
     *
     * @field-labels
     *     hostnames: Domains
     *     created_at: Created
     * @return \Consolidation\OutputFormatters\StructuredData\RowsOfFields
     *
     * @usage <site>.<env> Lists the pending CSRs.
     * @usage <site>.<env> --pem Prints each pending CSR.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function listCsrs($site_env, $options = ['pem' => false])
    {
        [$site, $env, $label] = $this->target($site_env);
        $csrs = CustomCertResponse::listBody($this->call((new CustomCertApi($this->request()))->listCsrs($site->id, $env->id), $label));

        if (!empty($options['pem'])) {
            foreach ($csrs as $csr) {
                if (is_object($csr) && isset($csr->csr_pem)) {
                    $this->output()->writeln(sprintf('# %s', implode(', ', (array) ($csr->hostnames ?? []))));
                    $this->output()->writeln(rtrim((string) $csr->csr_pem));
                }
            }
            return null;
        }

        $rows = [];
        foreach ($csrs as $csr) {
            if (is_object($csr)) {
                $rows[] = [
                    'hostnames' => implode(', ', array_map('strval', (array) ($csr->hostnames ?? []))),
                    'created_at' => (string) ($csr->created_at ?? ''),
                ];
            }
        }
        if (empty($rows)) {
            $this->log()->notice('{site_env} has no pending CSRs.', ['site_env' => $label]);
        }
        return new RowsOfFields($rows);
    }

    /**
     * Uploads a certificate signed from one of the environment's CSRs.
     *
     * Pantheon finds the CSR the certificate was signed from and installs it on
     * its domains, then on the environment's other custom domains a wildcard in
     * it covers. Domains that use another custom certificate are skipped by the
     * wildcard; replace theirs with `terminus gcdn:cert:apply`.
     *
     * <certificate> and --chain take a file path or PEM text. The certificate
     * may be a full chain (certificate first). Never upload the private key:
     * Pantheon generated it with the CSR.
     *
     * Renewing at the organization's limit works: a renewal and the
     * certificate it replaces count once. When the organization stores as many
     * certificates as it can, --delete-retired lets Pantheon delete this
     * site's certificates that serve no domain to make room.
     *
     * @authorize
     *
     * @command gcdn:cert:upload
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     * @param string $certificate Certificate file or PEM text
     * @option chain Intermediate certificate chain file or PEM text
     * @option contact-email Expiry contact email (defaults to you)
     * @option contact-first-name Expiry contact first name (defaults to you)
     * @option contact-last-name Expiry contact last name (defaults to you)
     * @option delete-retired At the storage ceiling, delete this site's certificates that serve no domain to make room
     *
     * @field-labels
     *     hostname: Domain
     *     result: Result
     * @return \Consolidation\OutputFormatters\StructuredData\RowsOfFields
     *
     * @usage <site>.<env> cert.pem --chain=chain.pem Uploads cert.pem with its chain.
     * @usage <site>.<env> fullchain.pem Uploads a full chain file.
     * @usage <site>.<env> cert.pem --delete-retired For automation: makes room at the ceiling without a prompt.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function upload(
        $site_env,
        $certificate,
        $options = [
            'chain' => null,
            'contact-email' => null,
            'contact-first-name' => null,
            'contact-last-name' => null,
            'delete-retired' => false,
        ]
    ) {
        $certificatePem = CustomCertResponse::certificateInput((string) $certificate, 'certificate');
        $chainPem = empty($options['chain']) ? '' : CustomCertResponse::certificateInput((string) $options['chain'], 'chain');
        $contact = [];
        foreach (['email' => 'contact-email', 'first_name' => 'contact-first-name', 'last_name' => 'contact-last-name'] as $field => $option) {
            if (isset($options[$option]) && trim((string) $options[$option]) !== '') {
                $contact[$field] = trim((string) $options[$option]);
            }
        }

        [$site, $env, $label] = $this->target($site_env);
        $result = CustomCertResponse::objectBody($this->call(
            (new CustomCertApi($this->request()))->upload(
                $site->id,
                $env->id,
                $certificatePem,
                $chainPem,
                $contact,
                !empty($options['delete-retired'])
            ),
            $label
        ));

        foreach ((array) ($result->auto_deleted ?? []) as $deleted) {
            if (is_object($deleted)) {
                $reason = trim((string) ($deleted->reason ?? ''));
                $this->log()->notice(
                    $reason === ''
                        ? 'Deleted certificate {id} (served no domain) to make room.'
                        : 'Deleted certificate {id} ({reason}, served no domain) to make room.',
                    ['id' => (string) ($deleted->id ?? ''), 'reason' => $reason]
                );
            }
        }
        $this->log()->notice(
            !empty($result->already_uploaded)
                ? 'This certificate was already uploaded as certificate {id}. Its installation is complete.'
                : 'Uploaded certificate {id}, which expires {expires}.',
            ['id' => (string) ($result->id ?? ''), 'expires' => substr((string) ($result->expires ?? ''), 0, 10)]
        );
        $contactBody = is_object($result->contact ?? null) ? $result->contact : new \stdClass();
        $this->log()->notice('Expiry contact: {name} {email}', [
            'name' => trim(sprintf('%s %s', $contactBody->first_name ?? '', $contactBody->last_name ?? '')),
            'email' => (string) ($contactBody->email ?? ''),
        ]);

        return new RowsOfFields(CustomCertResponse::uploadRows($result));
    }

    /**
     * Applies an uploaded certificate to another custom domain.
     *
     * Typically a subdomain added after the upload, under a wildcard in the
     * certificate. Replaces any custom certificate the domain has.
     *
     * @authorize
     *
     * @command gcdn:cert:apply
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     * @param string $cert_id Certificate ID, from `terminus gcdn:cert:list`
     * @param string $hostname Domain e.g. `shop.example.com`
     *
     * @usage <site>.<env> 12 shop.example.com Puts certificate 12 on shop.example.com.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function apply($site_env, $cert_id, $hostname)
    {
        $certId = CustomCertResponse::certId($cert_id);
        $hostname = CustomCertResponse::hostname((string) $hostname);
        [$site, $env, $label] = $this->target($site_env);
        $this->call((new CustomCertApi($this->request()))->apply($site->id, $env->id, $certId, $hostname), $label);
        $this->log()->notice('Applied certificate {id} to {hostname}.', ['id' => $certId, 'hostname' => $hostname]);
    }

    /**
     * Lists the custom certificates of an environment, or of every environment of a site.
     *
     * Renewal shows how each certificate counts toward the limit: In use;
     * Replacing N (a renewal); Retiring (being replaced, still serving some
     * domains); Installing (counts while it installs); or, not counted:
     * Retired (serves no domain), Failed (an upload that reached no domain)
     * and Expired.
     *
     * Give `<site>` alone to list every environment's certificates (one
     * request per environment). Certificates are listed latest-expiring
     * first, 10 at most unless `--limit` or `--all` says otherwise.
     *
     * Each certificate prints as its own table, so IDs and domains stay whole
     * in a narrow terminal. `--format` (json, csv, ...) and `--fields` print
     * the rows instead.
     *
     * @authorize
     *
     * @command gcdn:cert:list
     *
     * @param string $site_env Site, or site & environment, in the format `site-name` or `site-name.env`
     * @option limit Most certificates to list
     * @option all List every certificate (ignores --limit)
     * @option plain Plain text for copying: no tables or colors, one field per line
     *
     * @field-labels
     *     id: ID
     *     environment: Environment
     *     hostnames: Domains
     *     serving: Serving
     *     state: Renewal
     *     status: Status
     *     expires: Expires
     * @return \Consolidation\OutputFormatters\StructuredData\RowsOfFields
     *
     * @usage <site>.<env> Lists the environment's custom certificates (10 at most).
     * @usage <site> Lists the custom certificates of every environment of <site>.
     * @usage <site> --all --format=csv > certs.csv Saves every certificate of <site> as CSV.
     * @usage <site>.<env> --format=json Machine-readable output.
     * @usage <site>.<env> --plain One `Label: value` line per field, for copying.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function listCertificates($site_env, $options = ['limit' => self::LIST_LIMIT, 'all' => false, 'plain' => false])
    {
        $this->setPlainOutput(!empty($options['plain']));
        $limit = empty($options['all']) ? $this->listLimit($options['limit'] ?? self::LIST_LIMIT) : null;
        $siteWide = strpos((string) $site_env, '.') === false;
        if ($siteWide) {
            $site = $this->getSiteById((string) $site_env);
            $label = $site->getName();
            $envIds = array_values(array_map('strval', $site->getEnvironments()->ids()));
        } else {
            [$site, $env, $label] = $this->target($site_env);
            $envIds = [(string) $env->id];
        }
        $api = new CustomCertApi($this->request());
        $certs = [];
        foreach ($envIds as $envId) {
            $envLabel = $siteWide ? sprintf('%s.%s', $label, $envId) : $label;
            foreach (CustomCertResponse::listBody($this->call($api->listCertificates($site->id, $envId), $envLabel)) as $cert) {
                if (is_object($cert)) {
                    $cert->environment = $envId;
                    $certs[] = $cert;
                }
            }
        }

        $allotment = $this->allotmentOrNull($api, $site->id);
        if ($allotment !== null) {
            $this->log()->notice(
                isset($allotment->records, $allotment->ceiling)
                    ? 'Custom certificates: {used} of {limit} used by this site\'s organization ({records} stored, up to {ceiling}).'
                    : 'Custom certificates: {used} of {limit} used by this site\'s organization.',
                [
                    'used' => (int) ($allotment->used ?? 0),
                    'limit' => (int) ($allotment->limit ?? 0),
                    'records' => (int) ($allotment->records ?? 0),
                    'ceiling' => (int) ($allotment->ceiling ?? 0),
                ]
            );
            if (!empty($allotment->entitled) && (int) ($allotment->remaining ?? 0) === 0) {
                $this->log()->notice(
                    'No free slot: renewals of certificates in use still work. To add another certificate, '
                    . 'delete one you no longer use, or contact Pantheon Support to raise the limit.'
                );
            }
        }
        if (empty($certs)) {
            $this->log()->notice('{site_env} has no custom certificates.', ['site_env' => $label]);
        }
        $rows = CustomCertResponse::certificateRows(CustomCertResponse::latestExpiringFirst($certs));
        if ($limit !== null && count($rows) > $limit) {
            $this->log()->notice(
                'Showing {shown} of {total} certificates, latest-expiring first. Use --all to list every one, or --limit to show more.',
                ['shown' => $limit, 'total' => count($rows)]
            );
            $rows = array_slice($rows, 0, $limit);
        }
        if ($this->tableOutputRequested() || $this->plainOutput) {
            foreach ($rows as $n => $row) {
                if ($n > 0) {
                    $this->line('');
                }
                $this->writeCertificateTable($row, $siteWide);
            }
            return null;
        }
        return new RowsOfFields($rows);
    }

    /**
     * --limit as a positive whole number.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    private function listLimit($value): int
    {
        $text = trim((string) $value);
        if (!ctype_digit($text) || (int) $text < 1) {
            throw new TerminusException('--limit must be a whole number of 1 or more, or use --all.');
        }
        return (int) $text;
    }

    /**
     * The default `--format=table` with no `--fields` or `--field`: the
     * certificates print as tables of their own (writeCertificateTable). A
     * one-row-per-certificate table wraps its IDs and domains down narrow
     * columns, unreadable in an 80-column terminal.
     */
    private function tableOutputRequested(): bool
    {
        $input = $this->input();
        if (!$input->hasOption('format') || (string) $input->getOption('format') !== 'table') {
            return false;
        }
        foreach (['fields', 'field'] as $option) {
            if ($input->hasOption($option) && !empty($input->getOption($option))) {
                return false;
            }
        }
        return true;
    }

    /**
     * One certificate: its ID across the top, colored by how it counts, then
     * Renewal, Status, Expires, Serving and Domains (one domain per line).
     *
     * $withEnvironment adds an Environment row, for a site-wide list.
     *
     * @param array<string, string> $row A row of CustomCertResponse::certificateRows()
     */
    private function writeCertificateTable(array $row, bool $withEnvironment = false): void
    {
        $lines = fn(string $names) => $names === '' ? '-' : str_replace(', ', "\n", $names);
        $fields = $withEnvironment ? [['Environment', $row['environment'], '']] : [];
        $this->writeFieldTable('Certificate ' . $row['id'], $this->renewalColor($row['state']), array_merge($fields, [
            ['Renewal', $row['state'], $this->renewalColor($row['state'])],
            ['Status', $row['status'], $this->certStatusColor($row['status'])],
            ['Expires', $row['expires'], ''],
            ['Serving', $lines($row['serving']), ''],
            ['Domains', $lines($row['hostnames']), ''],
        ]));
    }

    /** Green in use, yellow while a renewal is in progress, red when it counts for nothing. */
    private function renewalColor(string $state): string
    {
        if ($state === 'In use') {
            return 'green';
        }
        return preg_match('/^(Retired|Failed|Expired)/', $state) ? 'red' : 'yellow';
    }

    private function certStatusColor(string $status): string
    {
        if ($status === 'Active') {
            return 'green';
        }
        return in_array($status, ['Expired', 'Failed'], true) ? 'red' : 'yellow';
    }

    /**
     * Removes a custom certificate from one domain.
     *
     * The domain switches to Pantheon's managed certificate. The custom
     * certificate stays on its other domains.
     *
     * @authorize
     *
     * @command gcdn:cert:remove
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     * @param string $cert_id Certificate ID, from `terminus gcdn:cert:list`
     * @param string $hostname Domain e.g. `www.example.com`
     *
     * @usage <site>.<env> 12 www.example.com Switches www.example.com from certificate 12 to Pantheon's certificate.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function remove($site_env, $cert_id, $hostname)
    {
        $certId = CustomCertResponse::certId($cert_id);
        $hostname = CustomCertResponse::hostname((string) $hostname);
        [$site, $env, $label] = $this->target($site_env);
        if (!$this->confirm(
            'Switch {hostname} from certificate {id} to Pantheon\'s managed certificate?',
            ['hostname' => $hostname, 'id' => $certId]
        )) {
            $this->log()->notice('Nothing was changed.');
            return;
        }
        $this->call((new CustomCertApi($this->request()))->remove($site->id, $env->id, $certId, $hostname), $label);
        $this->log()->notice('Removed certificate {id} from {hostname}.', ['id' => $certId, 'hostname' => $hostname]);
        $this->log()->notice(CustomCertResponse::REVERT_NOTICE, ['site_env' => $label]);
    }

    /**
     * Deletes a custom certificate.
     *
     * Domains still using it switch to Pantheon's managed certificate. Domains
     * that now use another certificate keep it. To replace a compromised
     * certificate, upload its replacement first, then delete it: the
     * replacement serves right away.
     *
     * @authorize
     *
     * @command gcdn:cert:delete
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     * @param string $cert_id Certificate ID, from `terminus gcdn:cert:list`
     *
     * @usage <site>.<env> 12 Deletes certificate 12 after confirmation.
     * @usage <site>.<env> 12 -y Deletes certificate 12 without asking.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function delete($site_env, $cert_id)
    {
        $certId = CustomCertResponse::certId($cert_id);
        [$site, $env, $label] = $this->target($site_env);
        $api = new CustomCertApi($this->request());

        $serving = null;
        foreach (CustomCertResponse::listBody($this->call($api->listCertificates($site->id, $env->id), $label)) as $cert) {
            if (is_object($cert) && (int) ($cert->id ?? 0) === $certId) {
                $serving = CustomCertResponse::servingHostnames($cert);
            }
        }
        if ($serving === null) {
            throw new TerminusException(sprintf(
                'Certificate %d isn\'t on %s. See `terminus gcdn:cert:list %s`.',
                $certId,
                $label,
                $label
            ));
        }
        $question = empty($serving)
            ? 'Delete certificate {id}? It serves no domain, so no domain changes.'
            : 'Delete certificate {id}? These domains switch to Pantheon\'s managed certificate: {hostnames}.';
        if (!$this->confirm($question, ['id' => $certId, 'hostnames' => implode(', ', $serving)])) {
            $this->log()->notice('Nothing was deleted.');
            return;
        }

        $result = CustomCertResponse::objectBody($this->call($api->delete($site->id, $env->id, $certId), $label));
        $reverted = array_map('strval', (array) ($result->reverted_hostnames ?? []));
        $skipped = array_map('strval', (array) ($result->skipped_hostnames ?? []));
        $this->log()->notice('Deleted certificate {id}.', ['id' => $certId]);
        if (!empty($skipped)) {
            $this->log()->notice('Kept their current certificate: {hostnames}.', ['hostnames' => implode(', ', $skipped)]);
        }
        if (!empty($reverted)) {
            $this->log()->notice('Switching to Pantheon\'s managed certificate: {hostnames}.', ['hostnames' => implode(', ', $reverted)]);
            $this->log()->notice(CustomCertResponse::REVERT_NOTICE, ['site_env' => $label]);
        }
    }

    /**
     * @return array{0: object, 1: object, 2: string} site, environment, `site.env` label
     */
    private function target(string $siteEnv): array
    {
        $env = $this->getEnv($siteEnv);
        $site = $this->getSiteById($siteEnv);
        return [$site, $env, sprintf('%s.%s', $site->getName(), $env->id)];
    }

    /**
     * The response data, or an exception with the message for its error.
     *
     * @return mixed
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    private function call(RequestOperationResult $result, string $label)
    {
        $error = CustomCertResponse::errorMessage($result->getStatusCode(), $result->getData(), $label);
        if ($error !== null) {
            throw new TerminusException($error);
        }
        return $result->getData();
    }

    /**
     * The allotment for notices, or null when it can't be read; the main request reports real errors.
     */
    private function allotmentOrNull(CustomCertApi $api, string $siteId): ?object
    {
        try {
            $result = $api->allotment($siteId);
        } catch (TerminusException $e) {
            return null;
        }
        $data = $result->getData();
        return $result->getStatusCode() === 200 && is_object($data) ? $data : null;
    }

    private function warnAboutAllotment(CustomCertApi $api, string $siteId): void
    {
        $allotment = $this->allotmentOrNull($api, $siteId);
        if ($allotment === null) {
            return;
        }
        if (empty($allotment->entitled)) {
            $this->log()->warning(
                'This site\'s organization doesn\'t have custom certificates enabled, so the certificate can\'t be '
                . 'uploaded. Contact your account manager or Pantheon Support.'
            );
        } elseif ((int) ($allotment->remaining ?? 0) === 0) {
            $this->log()->warning(
                'This site\'s organization has no free custom certificate slot. The upload will work only if it '
                . 'renews a certificate in use (one of its domains uses one of your certificates).'
            );
        }
    }
}
