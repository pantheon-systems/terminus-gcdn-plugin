<?php

namespace Pantheon\TerminusGCDN;

use Pantheon\Terminus\Exceptions\TerminusException;

/**
 * Class CustomCertResponse.
 *
 * Pure input checks and response mapping for the gcdn:cert:* commands. No I/O
 * except reading a certificate file the customer names, so it's unit-testable
 * without a network.
 *
 * Ygg (EDRT-9976) answers errors as `{"code", "message", ...}`. Its messages
 * are written for customers and carry the details (limits, certificate IDs,
 * hostnames), so they're shown as sent, with a Terminus hint added for some
 * codes. Ygg's access check answers before the handler, in plain text with no
 * code: 401 for no session, 404 for a role below Team Member on a write.
 *
 * @package Pantheon\TerminusGCDN
 */
final class CustomCertResponse
{
    public const MALFORMED_MESSAGE = 'Unexpected response from the custom certificate service. '
        . 'Try again; if this persists, contact Pantheon Support.';

    /** Shown after a remove or delete: the revert isn't instant. */
    public const REVERT_NOTICE = 'Pantheon\'s managed certificate replaces the custom certificate once it validates, '
        . 'usually within minutes when the domain points to Pantheon or has its DCV delegation record. '
        . 'The custom certificate keeps serving until then. Check progress with `terminus gcdn:verify {site_env} <domain>`.';

    /** A certificate expiring within this many days shows as "Expiring soon". */
    public const EXPIRING_SOON_DAYS = 30;

    private const SERVER_MESSAGE_MAX_LENGTH = 2048;
    private const PEM_MAX_BYTES = 65536;

    /**
     * Lowercases and checks a domain; `*.example.com` is accepted when $allowWildcard.
     * Whether it's on the environment is the server's call.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public static function hostname(string $value, bool $allowWildcard = false): string
    {
        $value = rtrim(strtolower(trim($value)), '.');
        if ($allowWildcard && strpos($value, '*.') === 0) {
            return '*.' . UABypassResponse::hostname(substr($value, 2));
        }
        if (strpos($value, '*') !== false) {
            throw new TerminusException(
                $allowWildcard
                    ? 'A wildcard must start with "*." followed by a domain, for example *.example.com.'
                    : 'Use a domain, not a wildcard.'
            );
        }
        return UABypassResponse::hostname($value);
    }

    /**
     * A certificate ID from the command line.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public static function certId($value): int
    {
        $value = trim((string) $value);
        if (!preg_match('/^[1-9][0-9]{0,18}\z/', $value)) {
            throw new TerminusException('The certificate ID must be a number. See `terminus gcdn:cert:list`.');
        }
        return (int) $value;
    }

    /**
     * PEM text from a file path or the value itself. A private key is refused
     * here, so it never leaves the customer's machine.
     *
     * @param string $what What the value is, for messages: "certificate" or "chain".
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public static function certificateInput(string $value, string $what): string
    {
        $pem = $value;
        if (strpos($value, '-----BEGIN') === false && is_file($value)) {
            if (!is_readable($value) || filesize($value) > self::PEM_MAX_BYTES) {
                throw new TerminusException(sprintf('Can\'t read the %s file %s.', $what, $value));
            }
            $pem = (string) file_get_contents($value);
        }
        if (preg_match('/-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----/', $pem)) {
            throw new TerminusException(
                'Don\'t upload a private key. Pantheon generated it with your CSR and keeps it. '
                . 'Upload only the certificate (and chain). Nothing was sent.'
            );
        }
        if (strlen($pem) > self::PEM_MAX_BYTES || strpos($pem, '-----BEGIN CERTIFICATE-----') === false) {
            throw new TerminusException(sprintf(
                'The %s must be a PEM certificate (-----BEGIN CERTIFICATE-----) or the path to a file containing one.',
                $what
            ));
        }
        return $pem;
    }

    /**
     * A message the customer can act on, or null for success.
     *
     * @param mixed $data Decoded JSON body (an object), or the raw text when it isn't JSON.
     */
    public static function errorMessage(int $status, $data, string $siteEnv): ?string
    {
        if ($status >= 200 && $status < 300) {
            return null;
        }

        $code = self::field($data, 'code');
        $message = self::field($data, 'message');
        switch ($code) {
            case '':
                break;
            case 'unavailable':
                return CustomCertApi::UNAVAILABLE_MESSAGE;
            case 'not_entitled':
                return self::join($message, 'Contact your account manager or Pantheon Support to add it.');
            case 'hostname_not_found':
                return self::join($message, sprintf('Add domains with `terminus domain:add %s <domain>`.', $siteEnv));
            case 'hostname_not_cloudflare':
                return self::join($message, 'See `terminus help gcdn:upgrade`.');
            case 'certificate_delete_conflict':
                return self::join($message, self::conflictHostnames($data));
            default:
                return $message !== '' ? $message : sprintf('The request was refused (%s).', $code);
        }

        switch (true) {
            case $status === 401:
                return 'Your session has expired. Run `terminus auth:login` and try again.';
            case $status === 403:
                return sprintf('You don\'t have access to %s.', $siteEnv);
            case $status === 404:
                return sprintf(
                    'Not found, or your role on %s can\'t manage custom certificates (Team Member or higher is needed).',
                    $siteEnv
                );
            case $status >= 500:
                return CustomCertApi::UNAVAILABLE_MESSAGE;
            default:
                return sprintf('The custom certificate request failed (HTTP %d).', $status);
        }
    }

    /**
     * @param mixed $data
     *
     * @return array<int, mixed>
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public static function listBody($data): array
    {
        if (!is_array($data)) {
            throw new TerminusException(self::MALFORMED_MESSAGE);
        }
        return $data;
    }

    /**
     * @param mixed $data
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public static function objectBody($data): object
    {
        if (!is_object($data)) {
            throw new TerminusException(self::MALFORMED_MESSAGE);
        }
        return $data;
    }

    /**
     * Rows for gcdn:cert:list.
     *
     * @param array<int, object> $certs
     *
     * @return array<int, array<string, string>>
     */
    public static function certificateRows(array $certs, ?\DateTimeImmutable $now = null): array
    {
        $now = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $rows = [];
        foreach ($certs as $cert) {
            if (!is_object($cert)) {
                continue;
            }
            $rows[] = [
                'id' => (string) ($cert->id ?? ''),
                'environment' => (string) ($cert->environment ?? ''),
                'hostnames' => self::names($cert->hostnames ?? []),
                'serving' => self::names($cert->serving_hostnames ?? []),
                'state' => self::state($cert),
                'status' => self::status($cert, $now),
                'expires' => substr((string) ($cert->expires ?? ''), 0, 10),
            ];
        }
        return $rows;
    }

    /**
     * Certificates sorted latest-expiring first, then by higher ID; ones without an expiry go last.
     *
     * @param array<int, object> $certs
     *
     * @return array<int, object>
     */
    public static function latestExpiringFirst(array $certs): array
    {
        $certs = array_values(array_filter($certs, 'is_object'));
        usort($certs, function (object $a, object $b): int {
            $byExpiry = strcmp((string) ($b->expires ?? ''), (string) ($a->expires ?? ''));
            return $byExpiry !== 0 ? $byExpiry : strcmp(
                str_pad((string) ($b->id ?? ''), 20, '0', STR_PAD_LEFT),
                str_pad((string) ($a->id ?? ''), 20, '0', STR_PAD_LEFT)
            );
        });
        return $certs;
    }

    /**
     * Rows for gcdn:cert:upload: one per domain the certificate was installed on, skipped or failed.
     *
     * @return array<int, array<string, string>>
     */
    public static function uploadRows(object $result): array
    {
        $rows = [];
        foreach ((array) ($result->applied_hostnames ?? []) as $hostname) {
            $rows[] = ['hostname' => (string) $hostname, 'result' => 'Installed'];
        }
        foreach ((array) ($result->skipped_hostnames ?? []) as $skipped) {
            $reason = is_object($skipped) ? (string) ($skipped->reason ?? '') : '';
            $rows[] = [
                'hostname' => is_object($skipped) ? (string) ($skipped->hostname ?? '') : (string) $skipped,
                'result' => $reason === 'different_zone'
                    ? 'Skipped: in another Cloudflare zone (contact Pantheon Support)'
                    : 'Skipped: uses another custom certificate (use `gcdn:cert:apply` to replace it)',
            ];
        }
        foreach ((array) ($result->failed_hostnames ?? []) as $hostname) {
            $rows[] = ['hostname' => (string) $hostname, 'result' => 'Failed: run `gcdn:cert:apply` to try again'];
        }
        return $rows;
    }

    /**
     * The hostnames of a certificate that a delete would revert: the ones it serves, when known.
     *
     * @return string[]
     */
    public static function servingHostnames(object $cert): array
    {
        $serving = $cert->serving_hostnames ?? null;
        if (is_array($serving)) {
            return array_values(array_map('strval', $serving));
        }
        return array_values(array_filter(
            array_map('strval', (array) ($cert->hostnames ?? [])),
            fn($hostname) => strpos($hostname, '*.') !== 0
        ));
    }

    private static function state(object $cert): string
    {
        $state = (string) ($cert->state ?? '');
        switch ($state) {
            case 'retiring':
                $since = substr((string) ($cert->retiring_since ?? ''), 0, 10);
                return sprintf(
                    'Retiring: being replaced by %s%s',
                    (string) ($cert->retiring_for ?? '?'),
                    $since === '' ? '' : ' since ' . $since
                );
            case 'inheriting':
                return sprintf('Replacing %s', implode(', ', array_map('strval', (array) ($cert->inherits_from ?? []))));
            case 'retired':
                return 'Retired: serves no domain';
            case 'primary':
                return 'In use';
            case 'expired':
                return 'Expired';
            case 'pending':
                return 'Installing';
            case 'failed':
                return 'Failed: serves no domain';
            default:
                return $state;
        }
    }

    private static function status(object $cert, \DateTimeImmutable $now): string
    {
        $status = (string) ($cert->status ?? '');
        $expires = self::date($cert->expires ?? null);
        if ($status === 'Expired' || ($expires !== null && $expires <= $now)) {
            return 'Expired';
        }
        if ($status === 'UploadPending') {
            return 'Installing';
        }
        if ($status === 'UploadFailed') {
            return 'Failed';
        }
        if ($expires !== null && $expires <= $now->modify(sprintf('+%d days', self::EXPIRING_SOON_DAYS))) {
            return 'Expiring soon';
        }
        return $status === 'Uploaded' ? 'Active' : $status;
    }

    private static function date($value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * @param mixed $names
     */
    private static function names($names): string
    {
        return implode(', ', array_map('strval', is_array($names) ? $names : []));
    }

    /**
     * @param mixed $data
     */
    private static function conflictHostnames($data): string
    {
        $hostnames = is_object($data) && isset($data->hostnames) && is_array($data->hostnames) ? $data->hostnames : [];
        $names = [];
        foreach ($hostnames as $item) {
            if (is_object($item) && isset($item->hostname)) {
                $names[] = self::clean((string) $item->hostname);
            }
        }
        return empty($names) ? '' : 'Domains: ' . implode(', ', $names) . '.';
    }

    private static function join(string $message, string $hint): string
    {
        $message = $message === '' ? 'The request was refused.' : $message;
        return $hint === '' ? $message : $message . ' ' . $hint;
    }

    /**
     * One field of the error body as printable text, or '' when the body isn't a JSON object.
     *
     * @param mixed $data
     */
    private static function field($data, string $name): string
    {
        if (!is_object($data) || !isset($data->{$name}) || !is_string($data->{$name})) {
            return '';
        }
        return self::clean($data->{$name});
    }

    private static function clean(string $value): string
    {
        $value = (string) preg_replace('/[\x00-\x1f\x7f]/', ' ', $value);
        return substr($value, 0, self::SERVER_MESSAGE_MAX_LENGTH);
    }
}
