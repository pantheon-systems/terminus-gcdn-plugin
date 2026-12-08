<?php

namespace Pantheon\TerminusGCDN;

use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\Request\Request;
use Pantheon\Terminus\Request\RequestOperationResult;

/**
 * Class CustomCertApi.
 *
 * Client for Ygg's customer custom certificate routes (EDRT-9976), called with
 * relative paths like gcdn:verify, so core Terminus adds the session and the
 * Ygg host. Ygg checks access, entitlement and the certificate itself, and
 * calls site-certificates; Cloudflare keeps the private key. Request bodies
 * are sent as JSON (core encodes form_params as JSON).
 *
 * The bodies carry only public material (CSRs and certificates). A private key
 * never reaches this class: CustomCertResponse::certificateInput() refuses it.
 *
 * @package Pantheon\TerminusGCDN
 */
class CustomCertApi
{
    public const UNAVAILABLE_MESSAGE =
        'The custom certificate service did not respond successfully after several attempts. '
        . 'Run `terminus gcdn:cert:list` to check whether the change was applied, then try again. '
        . 'If this persists, contact Pantheon Support.';

    private Request $request;

    public function __construct(Request $request)
    {
        $this->request = $request;
    }

    public function allotment(string $siteId): RequestOperationResult
    {
        return $this->send(sprintf('sites/%s/custom-cert-allotment', rawurlencode($siteId)), ['method' => 'get']);
    }

    public function listCertificates(string $siteId, string $env): RequestOperationResult
    {
        return $this->send($this->path($siteId, $env), ['method' => 'get']);
    }

    public function listCsrs(string $siteId, string $env): RequestOperationResult
    {
        return $this->send($this->path($siteId, $env, 'csrs'), ['method' => 'get']);
    }

    /**
     * @param string[] $hostnames
     */
    public function createCsr(string $siteId, string $env, array $hostnames): RequestOperationResult
    {
        return $this->send(
            $this->path($siteId, $env, 'csrs'),
            ['method' => 'post', 'form_params' => ['hostnames' => array_values($hostnames)]]
        );
    }

    /**
     * @param array<string, string> $contact Only the fields the caller set.
     */
    public function upload(
        string $siteId,
        string $env,
        string $certificatePem,
        string $chainPem,
        array $contact,
        bool $deleteRetired
    ): RequestOperationResult {
        $body = ['certificate_pem' => $certificatePem];
        if ($chainPem !== '') {
            $body['chain_pem'] = $chainPem;
        }
        if (!empty($contact)) {
            $body['contact'] = $contact;
        }
        if ($deleteRetired) {
            $body['delete_retired'] = true;
        }
        return $this->send($this->path($siteId, $env), ['method' => 'post', 'form_params' => $body]);
    }

    public function apply(string $siteId, string $env, int $certId, string $hostname): RequestOperationResult
    {
        return $this->send(
            $this->path($siteId, $env, $certId . '/hostnames'),
            ['method' => 'post', 'form_params' => ['hostname' => $hostname]]
        );
    }

    public function remove(string $siteId, string $env, int $certId, string $hostname): RequestOperationResult
    {
        return $this->send(
            $this->path($siteId, $env, $certId . '/hostnames/' . rawurlencode($hostname)),
            ['method' => 'delete']
        );
    }

    public function delete(string $siteId, string $env, int $certId): RequestOperationResult
    {
        return $this->send($this->path($siteId, $env, (string) $certId), ['method' => 'delete']);
    }

    private function path(string $siteId, string $env, string $suffix = ''): string
    {
        $path = sprintf('sites/%s/environments/%s/custom-certs', rawurlencode($siteId), rawurlencode($env));
        return $suffix === '' ? $path : $path . '/' . $suffix;
    }

    /**
     * Core Terminus retries 429 and 5xx and then throws without the response.
     * That message is replaced with one the customer can act on.
     */
    private function send(string $path, array $options): RequestOperationResult
    {
        try {
            return $this->request->request($path, $options);
        } catch (TerminusException $e) {
            if (strpos($e->getMessage(), BotBypassApi::RETRY_EXHAUSTED_MARKER) !== false) {
                throw new TerminusException(self::UNAVAILABLE_MESSAGE);
            }
            throw $e;
        }
    }
}
