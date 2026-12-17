<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Rules\NotInternalIp;
use App\Services\WebhookUrlGuard;
use PHPUnit\Framework\TestCase;

class WebhookUrlGuardTest extends TestCase
{
    public function testItRejectsAHostWhenAnyDnsAnswerIsNotPublic(): void
    {
        $guard = new WebhookUrlGuard(static fn (string $host): array => ['93.184.216.34', '10.0.0.8']);

        $this->assertFalse($guard->isSafe('https://hooks.example.test/receive'));
    }

    public function testItRejectsPrivateIpv6DnsAnswersAlongsidePublicIpv4(): void
    {
        $guard = new WebhookUrlGuard(static fn (string $host): array => ['93.184.216.34', 'fd00::1']);

        $this->assertFalse($guard->isSafe('https://dual-stack.example.test/receive'));
    }

    public function testItRejectsUnresolvedOrMalformedDnsAnswers(): void
    {
        $unresolved = new WebhookUrlGuard(static fn (string $host): array => []);
        $malformed = new WebhookUrlGuard(static fn (string $host): array => ['not-an-ip']);

        $this->assertFalse($unresolved->isSafe('https://missing.example.test/receive'));
        $this->assertFalse($malformed->isSafe('https://invalid.example.test/receive'));
    }

    public function testItRejectsDomainDestinationsWithoutCurlButAllowsPublicIpLiterals(): void
    {
        $guard = new WebhookUrlGuard(
            static fn (string $host): array => ['93.184.216.34'],
            supportsCurl: false,
        );

        $this->assertFalse($guard->isSafe('https://hooks.example.test/receive'));
        $this->assertTrue($guard->isSafe('https://93.184.216.34/receive'));
    }

    public function testItRejectsPrivateIpv4AndIpv6Addresses(): void
    {
        $guard = new WebhookUrlGuard;

        $this->assertFalse($guard->isSafe('http://127.0.0.1/hook'));
        $this->assertFalse($guard->isSafe('http://[::1]/hook'));
        $this->assertFalse($guard->isSafe('http://[::ffff:127.0.0.1]/hook'));
    }

    public function testWebhookRequestsAllowPrivateDestinationsWithoutCurlOrDnsResolution(): void
    {
        $guard = new WebhookUrlGuard(
            static fn (string $host): array => [],
            supportsCurl: false,
        );

        $options = $guard->requestOptions('http://127.0.0.1:8080/hooks/receive');

        $this->assertFalse($options['allow_redirects']);
        $this->assertSame(['no' => ['*']], $options['proxy']);
        $this->assertArrayNotHasKey('curl', $options);
    }

    public function testWebhookRequestsAllowOfflineHostnames(): void
    {
        $guard = new WebhookUrlGuard(
            static fn (string $host): array => [],
            supportsCurl: false,
        );

        $options = $guard->requestOptions('http://alert-manager.internal/hooks/receive');

        $this->assertFalse($options['allow_redirects']);
        $this->assertSame(['no' => ['*']], $options['proxy']);
    }

    public function testRequestOptionsDisableRedirectsAndProxiesWithoutPinningDns(): void
    {
        $guard = new WebhookUrlGuard(static fn (string $host): array => ['93.184.216.34']);

        $options = $guard->requestOptions('https://hooks.example.test/receive');

        $this->assertFalse($options['allow_redirects']);
        $this->assertSame(['no' => ['*']], $options['proxy']);
        $this->assertArrayNotHasKey('curl', $options);
    }

    public function testInternalIpRuleContinuesToAcceptPlainPublicHostValues(): void
    {
        $rule = new NotInternalIp(new WebhookUrlGuard(static fn (string $host): array => ['93.184.216.34']));
        $errors = [];

        $rule->validate('host', 'ping.example.test', static function (string $message) use (&$errors): void {
            $errors[] = $message;
        });

        $this->assertSame([], $errors);
    }

    public function testInternalIpRuleStillRejectsPrivateHostsForPingTargetValidation(): void
    {
        $rule = new NotInternalIp;
        $errors = [];

        $rule->validate('host', '127.0.0.1', static function (string $message) use (&$errors): void {
            $errors[] = $message;
        });

        $this->assertNotSame([], $errors);
    }
}
