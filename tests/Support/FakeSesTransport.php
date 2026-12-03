<?php

namespace Tests\Support;

use Aws\Command;
use Aws\Exception\AwsException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Stands in for Laravel's SES transport: adds the X-SES-Message-ID header the real transport adds,
 * or throws the same TransportException-wrapping-AwsException shape the real transport throws.
 */
final class FakeSesTransport extends AbstractTransport
{
    /** @var list<Email> */
    public array $sentEmails = [];

    private ?Throwable $nextFailure = null;

    private int $messageNumber = 0;

    public function failNextSendWith(Throwable $failure): void
    {
        $this->nextFailure = $failure;
    }

    public static function awsFailure(string $awsErrorCode, string $message = 'AWS error', int $statusCode = 400): TransportException
    {
        $awsException = new AwsException($message, new Command('SendRawEmail'), [
            'code' => $awsErrorCode,
            'message' => $message,
            'response' => new Response($statusCode),
        ]);

        return new TransportException("Request to AWS SES API failed. Reason: {$message}.", 0, $awsException);
    }

    public static function connectionFailure(int $curlErrorNumber): TransportException
    {
        $connectException = new ConnectException(
            "cURL error {$curlErrorNumber}",
            new Request('POST', 'https://email.us-east-1.amazonaws.com'),
            null,
            ['errno' => $curlErrorNumber]
        );
        $awsException = new AwsException('Error executing "SendRawEmail"', new Command('SendRawEmail'), [
            'connection_error' => true,
            'exception' => $connectException,
        ], $connectException);

        return new TransportException('Request to AWS SES API failed.', 0, $awsException);
    }

    protected function doSend(SentMessage $message): void
    {
        if ($this->nextFailure !== null) {
            $failure = $this->nextFailure;
            $this->nextFailure = null;

            throw $failure;
        }

        $this->messageNumber++;
        $original = $message->getOriginalMessage();
        $original->getHeaders()->addTextHeader('X-SES-Message-ID', sprintf('fake-ses-%04d', $this->messageNumber));
        $this->sentEmails[] = $original;
    }

    public function __toString(): string
    {
        return 'fake-ses';
    }
}
