<?php

namespace App\Services;

use Aws\Exception\AwsException;
use Aws\Exception\CredentialsException;
use GuzzleHttp\Exception\ConnectException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * Map an exception from Laravel's SES transport to what the send job should do.
 * The transport wraps the SDK's AwsException in a Symfony TransportException.
 */
class CrmSendFailureClassifier
{
    private const THROTTLING_ERROR_CODE = 'Throttling';

    /** SES reports the daily quota with the same code as the rate limit; only the message differs. */
    private const DAILY_QUOTA_MESSAGE = 'Daily message quota exceeded';

    private const MESSAGE_REJECTED_ERROR_CODE = 'MessageRejected';

    /**
     * SES rejects with MessageRejected when the sender is unverified or, in the sandbox, the recipient is.
     * That blocks the whole campaign, not one address.
     */
    private const UNVERIFIED_IDENTITY_MESSAGE = 'Email address is not verified';

    private const REJECT_ERROR_CODES = [self::MESSAGE_REJECTED_ERROR_CODE, 'InvalidParameterValue'];

    private const PAUSE_ERROR_CODES = [
        'AccessDenied',
        'AccessDeniedException',
        'InvalidClientTokenId',
        'SignatureDoesNotMatch',
        'AccountSendingPausedException',
        'MailFromDomainNotVerified',
        'MailFromDomainNotVerifiedException',
        'ConfigurationSetDoesNotExist',
    ];

    private const FIRST_SERVER_ERROR_STATUS = 500;

    /** cURL errors raised before any request bytes left: DNS lookup (6), TCP connect (7), TLS handshake (35). */
    private const NOT_SENT_CURL_ERRORS = [6, 7, 35];

    public function classify(Throwable $failure): CrmSendFailure
    {
        // Laravel's transport wraps only AwsException; missing credentials surface unwrapped and affect every email.
        if ($failure instanceof CredentialsException) {
            return CrmSendFailure::PauseSending;
        }

        $awsException = $this->awsException($failure);

        if ($awsException === null) {
            return CrmSendFailure::Unexpected;
        }

        if ($awsException->isConnectionError()) {
            return $this->classifyConnectionFailure($awsException);
        }

        $awsErrorCode = (string) $awsException->getAwsErrorCode();

        if ($awsErrorCode === self::THROTTLING_ERROR_CODE) {
            return str_contains((string) $awsException->getAwsErrorMessage(), self::DAILY_QUOTA_MESSAGE)
                ? CrmSendFailure::PauseSending
                : CrmSendFailure::Retry;
        }

        if (in_array($awsErrorCode, self::PAUSE_ERROR_CODES, true)) {
            return CrmSendFailure::PauseSending;
        }

        if ($awsErrorCode === self::MESSAGE_REJECTED_ERROR_CODE
            && str_contains((string) $awsException->getAwsErrorMessage(), self::UNVERIFIED_IDENTITY_MESSAGE)) {
            return CrmSendFailure::PauseSending;
        }

        if (in_array($awsErrorCode, self::REJECT_ERROR_CODES, true)) {
            return CrmSendFailure::Reject;
        }

        if (($awsException->getStatusCode() ?? 0) >= self::FIRST_SERVER_ERROR_STATUS) {
            return CrmSendFailure::Retry;
        }

        return CrmSendFailure::Unexpected;
    }

    public function awsErrorCode(Throwable $failure): ?string
    {
        return $this->awsException($failure)?->getAwsErrorCode();
    }

    private function awsException(Throwable $failure): ?AwsException
    {
        $previous = $failure instanceof TransportExceptionInterface ? $failure->getPrevious() : null;

        return $previous instanceof AwsException ? $previous : null;
    }

    private function classifyConnectionFailure(AwsException $awsException): CrmSendFailure
    {
        $connectException = $awsException->getPrevious();
        $curlErrorNumber = $connectException instanceof ConnectException
            ? ($connectException->getHandlerContext()['errno'] ?? null)
            : null;

        return in_array($curlErrorNumber, self::NOT_SENT_CURL_ERRORS, true)
            ? CrmSendFailure::Retry
            : CrmSendFailure::Ambiguous;
    }
}
