<?php

namespace Tests\Support;

use Aws\Sns\Message;
use Aws\Sns\MessageValidator;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use OpenSSLAsymmetricKey;

/** Signs SNS messages with a throwaway certificate that the app's MessageValidator is told to trust. */
trait SignsSnsMessages
{
    private const SNS_TOPIC_ARN = 'arn:aws:sns:us-east-1:123456789012:wivor-crm-ses-events';
    private const SNS_CERT_URL = 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-test.pem';

    private OpenSSLAsymmetricKey $snsPrivateKey;

    protected function trustTestSnsCertificate(): void
    {
        $this->snsPrivateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'sns.amazonaws.com'], $this->snsPrivateKey), null, $this->snsPrivateKey, 1);
        openssl_x509_export($certificate, $certificatePem);

        $this->app->instance(MessageValidator::class, new MessageValidator(
            fn (string $certUrl): string|false => $certUrl === self::SNS_CERT_URL ? $certificatePem : false
        ));
        config(['crm.ses.sns_topic_arn' => self::SNS_TOPIC_ARN]);
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, string>
     */
    protected function signedSnsMessage(array $fields): array
    {
        $message = array_merge([
            'MessageId' => (string) Str::uuid(),
            'Timestamp' => now()->toIso8601ZuluString(),
            'TopicArn' => self::SNS_TOPIC_ARN,
            // Version 2 (SHA-256); some OpenSSL builds refuse SHA-1 signatures.
            'SignatureVersion' => '2',
            'SigningCertURL' => self::SNS_CERT_URL,
            'Signature' => '',
        ], $fields);

        $stringToSign = (new MessageValidator())->getStringToSign(new Message($message));
        openssl_sign($stringToSign, $signature, $this->snsPrivateKey, OPENSSL_ALGO_SHA256);
        $message['Signature'] = base64_encode($signature);

        return $message;
    }

    /**
     * @param array<string, mixed> $sesEvent
     * @return array<string, string>
     */
    protected function sesNotification(array $sesEvent, array $overrides = []): array
    {
        return $this->signedSnsMessage(array_merge(['Type' => 'Notification', 'Message' => json_encode($sesEvent)], $overrides));
    }

    /** SNS posts raw JSON with a text/plain content type. */
    protected function postSnsMessage(array $message): TestResponse
    {
        return $this->call('POST', route('crm.ses.notifications'), [], [], [], ['CONTENT_TYPE' => 'text/plain; charset=UTF-8'], json_encode($message));
    }
}
