<?php

namespace Pantheon\TerminusGCDN\Tests\Support;

/**
 * Names for the domain fixtures in tests/fixtures/domains/, one per state in
 * the expected-output table for the challenge keys.
 *
 * Shapes follow the domains API (`target_dns`, `dns_status_details`,
 * `challenges`). Replace them with sanitized real
 * responses, captured read-only from a test site, when available.
 */
final class DomainFixtures
{
    /** Newer challenge keys. Absent from older API responses. */
    public const CHALLENGE_KEYS = [
        'display_dns_records',
        'dcv_delegation',
        'cloudflare_routed_o2o_candidate',
        'zone_hold_detected',
        'ssl_active',
        'cloudflare_status',
        'cloudflare_ssl_status',
        'cloudflare_status_observed_at',
    ];

    public const PENDING = 'pending';
    public const PENDING_CERT = 'pending-cert';
    public const ACTIVE = 'active';
    public const ACTIVE_BEFORE_CUTOVER = 'active-before-cutover';
    public const READY = 'ready';
    public const READY_MOVED = 'ready-moved';
    public const READY_MOVED_CERT_LOST = 'ready-moved-cert-lost';
    public const BLOCKED = 'blocked';
    public const DELETED = 'deleted';
    public const CANDIDATE = 'candidate';
    public const ZONE_HOLD = 'zone-hold';
    public const ZONE_HOLD_BLOCKED = 'zone-hold-blocked';
    public const PLATFORM = 'platform';
    public const FASTLY = 'fastly';
    public const NO_CHALLENGES = 'no-challenges';
    public const CDN_BLANK = 'cdn-blank';
    public const CDN_BOTH = 'cdn-both';
    public const UNKNOWN_ZONE = 'unknown-zone';
    public const CANARY_ZONE = 'canary-zone';
    public const NO_ZONE = 'no-zone';
    public const WILDCARD = 'wildcard';
    public const LEGACY_ACME = 'legacy-acme';
}
