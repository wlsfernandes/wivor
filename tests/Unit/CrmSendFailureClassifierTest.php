<?php

namespace Tests\Unit;

use App\Services\CrmSendFailure;
use App\Services\CrmSendFailureClassifier;
use Aws\Exception\CredentialsException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\FakeSesTransport;

class CrmSendFailureClassifierTest extends TestCase
{
    private const CURL_COULDNT_RESOLVE_HOST = 6;
    private const CURL_COULDNT_CONNECT = 7;
    private const CURL_OPERATION_TIMEDOUT = 28;
    private const CURL_RECV_ERROR = 56;

    public function test_rate_throttling_is_retried(): void
    {
        $this->assertClassifiedAs(CrmSendFailure::Retry, FakeSesTransport::awsFailure('Throttling', 'Maximum sending rate exceeded.'));
    }

    public function test_daily_quota_throttling_pauses_sending(): void
    {
        $this->assertClassifiedAs(CrmSendFailure::PauseSending, FakeSesTransport::awsFailure('Throttling', 'Daily message quota exceeded.'));
    }

    public function test_server_errors_are_retried(): void
    {
        $this->assertClassifiedAs(CrmSendFailure::Retry, FakeSesTransport::awsFailure('ServiceUnavailable', 'Service unavailable', 503));
    }

    public function test_connection_failures_before_sending_are_retried(): void
    {
        $this->assertClassifiedAs(CrmSendFailure::Retry, FakeSesTransport::connectionFailure(self::CURL_COULDNT_CONNECT));
        $this->assertClassifiedAs(CrmSendFailure::Retry, FakeSesTransport::connectionFailure(self::CURL_COULDNT_RESOLVE_HOST));
    }

    public function test_timeouts_and_lost_connections_are_ambiguous(): void
    {
        $this->assertClassifiedAs(CrmSendFailure::Ambiguous, FakeSesTransport::connectionFailure(self::CURL_OPERATION_TIMEDOUT));
        $this->assertClassifiedAs(CrmSendFailure::Ambiguous, FakeSesTransport::connectionFailure(self::CURL_RECV_ERROR));
    }

    public function test_rejected_messages_fail_without_retry(): void
    {
        $this->assertClassifiedAs(CrmSendFailure::Reject, FakeSesTransport::awsFailure('MessageRejected'));
        $this->assertClassifiedAs(CrmSendFailure::Reject, FakeSesTransport::awsFailure('InvalidParameterValue', 'Illegal address'));
    }

    public function test_account_and_credential_errors_pause_sending(): void
    {
        foreach (['AccessDenied', 'InvalidClientTokenId', 'SignatureDoesNotMatch', 'AccountSendingPausedException', 'MailFromDomainNotVerifiedException', 'ConfigurationSetDoesNotExist'] as $awsErrorCode) {
            $this->assertClassifiedAs(CrmSendFailure::PauseSending, FakeSesTransport::awsFailure($awsErrorCode), $awsErrorCode);
        }
    }

    public function test_unverified_identity_rejection_pauses_sending(): void
    {
        $this->assertClassifiedAs(CrmSendFailure::PauseSending, FakeSesTransport::awsFailure(
            'MessageRejected',
            'Email address is not verified. The following identities failed the check in region US-EAST-1: person@example.com'
        ));
    }

    public function test_missing_aws_credentials_pause_sending(): void
    {
        $this->assertClassifiedAs(CrmSendFailure::PauseSending, new CredentialsException('Error retrieving credentials from the instance profile metadata service.'));
    }

    public function test_other_errors_are_unexpected(): void
    {
        $this->assertClassifiedAs(CrmSendFailure::Unexpected, FakeSesTransport::awsFailure('SomethingNew'));
        $this->assertClassifiedAs(CrmSendFailure::Unexpected, new RuntimeException('View failed to render.'));
    }

    public function test_aws_error_code_is_read_from_the_wrapped_exception(): void
    {
        $classifier = new CrmSendFailureClassifier();

        $this->assertSame('MessageRejected', $classifier->awsErrorCode(FakeSesTransport::awsFailure('MessageRejected')));
        $this->assertNull($classifier->awsErrorCode(new RuntimeException('No AWS involved.')));
    }

    private function assertClassifiedAs(CrmSendFailure $expected, \Throwable $failure, string $message = ''): void
    {
        $this->assertSame($expected, (new CrmSendFailureClassifier())->classify($failure), $message);
    }
}
