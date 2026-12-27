<?php

namespace Tests\Unit\Email;

use App\Services\Email\EmailFailureClassifier;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mime\Exception\RfcComplianceException;

class EmailFailureClassifierTest extends TestCase
{
    public function test_classifies_temporary_4xx_and_connection_refused_from_transport_exceptions(): void
    {
        $classifier = new EmailFailureClassifier;

        $temp4xx = $classifier->classify(new UnexpectedResponseException('Expected response code "250" but got code "451", with message "451 4.7.1 Try again later"', 451));
        $this->assertSame(EmailFailureClassifier::OUTCOME_TEMP_FAILURE, $temp4xx['outcome']);
        $this->assertSame('451', $temp4xx['smtp_code']);
        $this->assertSame('4.7.1', $temp4xx['enhanced_code']);
        $this->assertTrue($temp4xx['retry_eligible']);

        $refused = $classifier->classify(new TransportException('Connection could not be established with host "ssl://mail.example.com:465": Connection refused'));
        $this->assertSame(EmailFailureClassifier::OUTCOME_TEMP_FAILURE, $refused['outcome']);
        $this->assertTrue($refused['retry_eligible']);
    }

    public function test_classifies_permanent_5xx_and_rfc_compliance_as_non_retryable(): void
    {
        $classifier = new EmailFailureClassifier;

        $perm = $classifier->classify(new UnexpectedResponseException('550 5.1.1 User unknown in virtual mailbox table', 550));
        $this->assertSame(EmailFailureClassifier::OUTCOME_PERM_FAILURE, $perm['outcome']);
        $this->assertSame('550', $perm['smtp_code']);
        $this->assertSame('5.1.1', $perm['enhanced_code']);
        $this->assertFalse($perm['retry_eligible']);

        $rfc = $classifier->classify(new RfcComplianceException('Email "bad@" does not comply with addr-spec'));
        $this->assertSame(EmailFailureClassifier::OUTCOME_PERM_FAILURE, $rfc['outcome']);
        $this->assertNull($rfc['smtp_code']);
        $this->assertFalse($rfc['retry_eligible']);
    }

    public function test_classifies_auth_failure_as_critical_non_retryable_without_fabricating_code(): void
    {
        $classifier = new EmailFailureClassifier;

        $auth = $classifier->classify(new UnexpectedResponseException('Failed to authenticate on SMTP server with code 535 AUTH LOGIN secretToken123', 535));
        $this->assertSame(EmailFailureClassifier::OUTCOME_AUTH_FAILURE, $auth['outcome']);
        $this->assertSame('535', $auth['smtp_code']);
        $this->assertFalse($auth['retry_eligible']);
        $this->assertTrue($auth['is_critical']);
        $this->assertStringNotContainsString('secretToken123', $auth['summary']);

        $authNoCode = $classifier->classify(new TransportException('Failed to authenticate on SMTP server'));
        $this->assertSame(EmailFailureClassifier::OUTCOME_AUTH_FAILURE, $authNoCode['outcome']);
        $this->assertNull($authNoCode['smtp_code']);
    }

    public function test_arbitrary_non_transport_exception_is_always_ambiguous_never_inferred_from_text(): void
    {
        $classifier = new EmailFailureClassifier;

        // Even if arbitrary text mentions "550" or "user unknown", non-transport exceptions are AMBIGUOUS
        $unknown = $classifier->classify(new RuntimeException('550 5.1.1 User unknown mailbox unavailable'));
        $this->assertSame(EmailFailureClassifier::OUTCOME_AMBIGUOUS, $unknown['outcome']);
        $this->assertNull($unknown['smtp_code']);
        $this->assertNull($unknown['enhanced_code']);
        $this->assertFalse($unknown['retry_eligible']);
        $this->assertTrue($unknown['is_critical']);
    }

    public function test_redacts_otp_digits_when_requested(): void
    {
        $classifier = new EmailFailureClassifier;

        $result = $classifier->classify(new TransportException('Rejected message containing code 482913'), true);
        $this->assertStringNotContainsString('482913', $result['summary']);
        $this->assertStringContainsString('[CODE]', $result['summary']);
    }
}
