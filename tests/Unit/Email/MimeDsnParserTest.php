<?php

namespace Tests\Unit\Email;

use App\Services\Email\MimeDsnParser;
use Tests\TestCase;

class MimeDsnParserTest extends TestCase
{
    public function test_parses_structured_rfc3464_hard_bounce_with_tracking_and_message_id(): void
    {
        $raw = implode("\r\n", [
            'From: Mail Delivery System <MAILER-DAEMON@mx.example.com>',
            'To: info@nubibillerp.nubivagant.in',
            'Subject: Undelivered Mail Returned to Sender',
            'Message-ID: <dsn-001@mx.example.com>',
            'Content-Type: multipart/report; report-type=delivery-status; boundary="BND123"',
            '',
            '--BND123',
            'Content-Type: text/plain; charset=utf-8',
            '',
            'Your message could not be delivered.',
            '',
            '--BND123',
            'Content-Type: message/delivery-status',
            '',
            'Reporting-MTA: dns; mx.example.com',
            'Arrival-Date: Sun, 27 Dec 2026 06:00:00 +0000',
            '',
            'Final-Recipient: rfc822; bounced@customer.example',
            'Original-Recipient: rfc822; bounced@customer.example',
            'Action: failed',
            'Status: 5.1.1',
            'Remote-MTA: dns; gmail-smtp-in.l.google.com',
            'Diagnostic-Code: smtp; 550-5.1.1 The email account that you tried to reach does not exist.',
            '',
            '--BND123',
            'Content-Type: text/rfc822-headers',
            '',
            'From: NubiBill <info@nubibillerp.nubivagant.in>',
            'To: bounced@customer.example',
            'Message-ID: <nb-01j0abc123def456@nubibillerp.nubivagant.in>',
            'X-NubiBill-Tracking-Id: nb-01j0abc123def456',
            '',
            '--BND123--',
        ]);

        $parsed = (new MimeDsnParser)->parse($raw);

        $this->assertTrue($parsed['is_dsn']);
        $this->assertSame('DSN_PERMANENT', $parsed['classification']);
        $this->assertSame('dsn-001@mx.example.com', $parsed['inbound_message_id']);
        $this->assertSame('nb-01j0abc123def456@nubibillerp.nubivagant.in', $parsed['original_message_id']);
        $this->assertSame('nb-01j0abc123def456', $parsed['tracking_id']);
        $this->assertCount(1, $parsed['reports']);
        $this->assertSame('failed', $parsed['reports'][0]['action']);
        $this->assertSame('5.1.1', $parsed['reports'][0]['status']);
        $this->assertSame('bounced@customer.example', $parsed['reports'][0]['final_recipient']);
        $this->assertSame('PERMANENT', $parsed['reports'][0]['severity']);
    }

    public function test_parses_delayed_and_delivered_dsn_events(): void
    {
        $delayed = implode("\r\n", [
            'From: postmaster@mx.example.com',
            'Subject: Delivery Status Notification (Delay)',
            'Content-Type: multipart/report; report-type=delivery-status; boundary="D1"',
            '',
            '--D1',
            'Content-Type: message/delivery-status',
            '',
            'Final-Recipient: rfc822; user@example.com',
            'Action: delayed',
            'Status: 4.4.1',
            '',
            '--D1--',
        ]);

        $parsedDelayed = (new MimeDsnParser)->parse($delayed);
        $this->assertTrue($parsedDelayed['is_dsn']);
        $this->assertSame('DSN_DELAYED', $parsedDelayed['classification']);
        $this->assertSame('DELAYED', $parsedDelayed['reports'][0]['severity']);

        $delivered = str_replace(['Delay', 'delayed', '4.4.1'], ['Success', 'delivered', '2.0.0'], $delayed);
        $parsedDelivered = (new MimeDsnParser)->parse($delivered);
        $this->assertTrue($parsedDelivered['is_dsn']);
        $this->assertSame('DSN_DELIVERED', $parsedDelivered['classification']);
        $this->assertSame('DELIVERED', $parsedDelivered['reports'][0]['severity']);
    }

    public function test_ignores_regular_non_dsn_email(): void
    {
        $regular = implode("\r\n", [
            'From: customer@example.com',
            'To: support@nubibillerp.nubivagant.in',
            'Subject: Question about my invoice',
            'Message-ID: <cust-999@example.com>',
            'Content-Type: text/plain; charset=utf-8',
            '',
            'Hello support team, please help with invoice #42.',
        ]);

        $parsed = (new MimeDsnParser)->parse($regular);
        $this->assertFalse($parsed['is_dsn']);
        $this->assertSame('NON_DSN', $parsed['classification']);
        $this->assertSame([], $parsed['reports']);
    }

    public function test_parses_mailbaby_quoted_printable_and_folded_headers_multi_recipient_dsn(): void
    {
        $raw = implode("\r\n", [
            'From: Mail Delivery System <MAILER-DAEMON@relay.mailbaby.net>',
            'To: info@nubibillerp.nubivagant.in',
            'Subject: Delivery Status Notification (Failure)',
            'Message-ID: <mb-dsn-42@relay.mailbaby.net>',
            'Content-Type: multipart/report; report-type=delivery-status; boundary="MB_BND"',
            '',
            '--MB_BND',
            'Content-Type: text/plain; charset=utf-8',
            'Content-Transfer-Encoding: quoted-printable',
            '',
            'Mail delivery failed for one or more recipients.=0D=0A',
            '',
            '--MB_BND',
            'Content-Type: message/delivery-status',
            'Content-Transfer-Encoding: quoted-printable',
            '',
            'Reporting-MTA: dns; relay.mailbaby.net',
            '',
            'Final-Recipient: rfc822; permfail@example.org',
            'Action: failed',
            'Status: 5.1.1',
            'Diagnostic-Code: smtp; 550 5.1.1 Recipient address rejected:',
            ' User unknown in virtual mailbox table',
            '',
            'Final-Recipient: rfc822; tempfail@example.org',
            'Action: failed',
            'Status: 4.2.2',
            'Diagnostic-Code: smtp; 452 4.2.2 Mailbox full',
            '',
            '--MB_BND',
            'Content-Type: message/rfc822',
            'Content-Transfer-Encoding: base64',
            '',
            chunk_split(base64_encode(implode("\r\n", [
                'From: NubiBill <info@nubibillerp.nubivagant.in>',
                'Message-ID:',
                ' <nb-01jmailbaby001@nubibillerp.nubivagant.in>',
                'X-NubiBill-Tracking-Id:',
                ' nb-01jmailbaby001',
                '',
                'Body omitted',
            ]))),
            '--MB_BND--',
        ]);

        $parsed = (new MimeDsnParser)->parse($raw);
        $this->assertTrue($parsed['is_dsn']);
        $this->assertSame('DSN_PERMANENT', $parsed['classification']);
        $this->assertSame('nb-01jmailbaby001@nubibillerp.nubivagant.in', $parsed['original_message_id']);
        $this->assertSame('nb-01jmailbaby001', $parsed['tracking_id']);
        $this->assertCount(2, $parsed['reports']);
        $this->assertSame('permfail@example.org', $parsed['reports'][0]['final_recipient']);
        $this->assertSame('PERMANENT', $parsed['reports'][0]['severity']);
        $this->assertStringContainsString('User unknown', (string) $parsed['reports'][0]['diagnostic_code']);
        $this->assertSame('tempfail@example.org', $parsed['reports'][1]['final_recipient']);
        $this->assertSame('TEMPORARY', $parsed['reports'][1]['severity']);
    }

    public function test_evaluates_only_topmost_trusted_authentication_results_header(): void
    {
        config(['mail.monitoring.imap.trusted_authserv_ids' => ['mx.milesweb.test']]);

        $parser = new MimeDsnParser;
        $baseBody = implode("\r\n", [
            'From: MAILER-DAEMON@mx.example',
            'Subject: Delivery Status Notification (Failure)',
            'Content-Type: multipart/report; report-type=delivery-status; boundary="T1"',
            '',
            '--T1',
            'Content-Type: message/delivery-status',
            '',
            'Final-Recipient: rfc822; victim@example.com',
            'Action: failed',
            'Status: 5.1.1',
            '',
            '--T1--',
        ]);

        // 1. Fabricated header from untrusted authserv-id -> UNVERIFIED
        $untrusted = "Authentication-Results: evil.attacker.test; dmarc=pass; spf=pass\r\n".$baseBody;
        $this->assertSame(MimeDsnParser::AUTH_UNVERIFIED, $parser->parse($untrusted)['auth_status']);

        // 2. Fabricated trusted pass header placed BELOW an untrusted edge header -> UNVERIFIED
        $injectedBelow = "Authentication-Results: other-relay.test; spf=none\r\n"
            ."Authentication-Results: mx.milesweb.test; dmarc=pass; spf=pass\r\n"
            .$baseBody;
        $this->assertSame(MimeDsnParser::AUTH_UNVERIFIED, $parser->parse($injectedBelow)['auth_status']);

        // 3. Topmost header from trusted MX reporting failure (even with spoofed pass below) -> TRUSTED_FAIL
        $trustedFail = "Authentication-Results: mx.milesweb.test; dmarc=fail; spf=fail\r\n"
            ."Authentication-Results: mx.milesweb.test; dmarc=pass; spf=pass\r\n"
            .$baseBody;
        $this->assertSame(MimeDsnParser::AUTH_TRUSTED_FAIL, $parser->parse($trustedFail)['auth_status']);

        // 4. Topmost header from trusted MX reporting pass -> TRUSTED_PASS
        $trustedPass = "Authentication-Results: mx.milesweb.test; dmarc=pass; spf=pass\r\n".$baseBody;
        $res = $parser->parse($trustedPass);
        $this->assertSame(MimeDsnParser::AUTH_TRUSTED_PASS, $res['auth_status']);
        $this->assertSame('mx.milesweb.test', $res['authserv_id']);
        $this->assertTrue($res['is_structured_dsn']);
    }

    public function test_rejects_contradictory_action_and_status_and_distinguishes_relayed_and_expanded(): void
    {
        $parser = new MimeDsnParser;
        $make = static fn (string $action, string $status): string => implode("\r\n", [
            'From: MAILER-DAEMON@mx.example',
            'Subject: Delivery Status Notification',
            'Content-Type: multipart/report; report-type=delivery-status; boundary="C1"',
            '',
            '--C1',
            'Content-Type: message/delivery-status',
            '',
            'Final-Recipient: rfc822; u@example.com',
            "Action: {$action}",
            "Status: {$status}",
            '',
            '--C1--',
        ]);

        // Contradictory pairs -> CONTRADICTORY / UNPARSEABLE
        $this->assertSame('CONTRADICTORY', $parser->parse($make('delivered', '5.1.1'))['reports'][0]['severity']);
        $this->assertSame('CONTRADICTORY', $parser->parse($make('failed', '2.0.0'))['reports'][0]['severity']);
        $this->assertSame('CONTRADICTORY', $parser->parse($make('delayed', '5.1.1'))['reports'][0]['severity']);
        $this->assertSame('UNPARSEABLE', $parser->parse($make('delivered', '5.1.1'))['classification']);

        // Distinct RFC 3464 outcomes
        $this->assertSame('RELAYED', $parser->parse($make('relayed', '2.0.0'))['reports'][0]['severity']);
        $this->assertSame('EXPANDED', $parser->parse($make('expanded', '2.0.0'))['reports'][0]['severity']);
        $this->assertSame('DELIVERED', $parser->parse($make('delivered', '2.0.0'))['reports'][0]['severity']);
    }

    public function test_plain_text_fallback_ndr_is_flagged_unstructured(): void
    {
        $plain = implode("\r\n", [
            'From: MAILER-DAEMON@mx.example',
            'Subject: Undelivered Mail Returned to Sender',
            'Content-Type: text/plain; charset=utf-8',
            '',
            'To: bad@example.com',
            '5.1.1 User unknown',
        ]);

        $parsed = (new MimeDsnParser)->parse($plain);
        $this->assertTrue($parsed['is_dsn']);
        $this->assertFalse($parsed['is_structured_dsn']);
    }
}
