<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessSesNotification;
use Aws\Sns\Message;
use Aws\Sns\MessageValidator;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Receives SES bounce and complaint events through SNS. The AWS signature and the topic are
 * verified before anything is queued or any URL is visited.
 */
class CrmSesNotificationController extends Controller
{
    private const TYPE_SUBSCRIPTION_CONFIRMATION = 'SubscriptionConfirmation';
    private const TYPE_NOTIFICATION = 'Notification';

    /** The signed SubscribeURL must still point at SNS itself. */
    private const SNS_HOST_PATTERN = '/^sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/';

    private const SUBSCRIBE_TIMEOUT_SECONDS = 10;

    private const LOGGED_TYPE_MAX_LENGTH = 40;

    public function __invoke(Request $request, MessageValidator $validator): Response
    {
        try {
            $message = Message::fromJsonString($request->getContent());
        } catch (RuntimeException|InvalidArgumentException) {
            Log::warning('Rejected malformed SES notification.', ['event' => 'crm.ses.rejected', 'reason' => 'malformed']);
            abort(400);
        }

        $this->assertFromConfiguredTopic($message, $validator);

        match ($message['Type']) {
            self::TYPE_SUBSCRIPTION_CONFIRMATION => $this->confirmSubscription((string) $message['SubscribeURL']),
            self::TYPE_NOTIFICATION => ProcessSesNotification::dispatch($this->minimalSesEvent(json_decode((string) $message['Message'], true) ?: [])),
            default => null,
        };

        return response()->noContent();
    }

    /**
     * Keep only what CrmSesNotificationHandler reads, so recipient lists, headers (with the signed
     * unsubscribe URL) and feedback text never reach the queue payload.
     *
     * @param array<string, mixed> $sesEvent
     * @return array<string, mixed>
     */
    private function minimalSesEvent(array $sesEvent): array
    {
        $minimalEvent = array_filter([
            'eventType' => $sesEvent['eventType'] ?? null,
            'notificationType' => $sesEvent['notificationType'] ?? null,
            'mail' => array_filter(['messageId' => $sesEvent['mail']['messageId'] ?? null]),
        ]);

        if (isset($sesEvent['bounce'])) {
            $minimalEvent['bounce'] = array_filter([
                'bounceType' => $sesEvent['bounce']['bounceType'] ?? null,
                'bouncedRecipients' => $this->emailAddressesOnly($sesEvent['bounce']['bouncedRecipients'] ?? []),
            ]);
        }

        if (isset($sesEvent['complaint'])) {
            $minimalEvent['complaint'] = ['complainedRecipients' => $this->emailAddressesOnly($sesEvent['complaint']['complainedRecipients'] ?? [])];
        }

        return $minimalEvent;
    }

    /**
     * @param array<int, array<string, mixed>> $affectedRecipients
     * @return list<array{emailAddress: mixed}>
     */
    private function emailAddressesOnly(array $affectedRecipients): array
    {
        return array_values(array_map(
            fn (array $affectedRecipient): array => ['emailAddress' => $affectedRecipient['emailAddress'] ?? null],
            array_filter($affectedRecipients, 'is_array')
        ));
    }

    private function assertFromConfiguredTopic(Message $message, MessageValidator $validator): void
    {
        $expectedTopicArn = (string) config('crm.ses.sns_topic_arn');

        if ($expectedTopicArn === '' || $message['TopicArn'] !== $expectedTopicArn || ! $validator->isValid($message)) {
            Log::warning('Rejected SES notification.', ['event' => 'crm.ses.rejected', 'reason' => 'signature_or_topic', 'sns_type' => Str::limit((string) $message['Type'], self::LOGGED_TYPE_MAX_LENGTH)]);
            abort(403);
        }
    }

    private function confirmSubscription(string $subscribeUrl): void
    {
        $parsedUrl = parse_url($subscribeUrl);

        if (($parsedUrl['scheme'] ?? null) !== 'https' || ! preg_match(self::SNS_HOST_PATTERN, $parsedUrl['host'] ?? '')) {
            Log::warning('Rejected SNS subscribe URL outside SNS.', ['event' => 'crm.ses.rejected', 'reason' => 'subscribe_url']);
            abort(403);
        }

        Http::timeout(self::SUBSCRIBE_TIMEOUT_SECONDS)->get($subscribeUrl)->throw();

        Log::info('SNS subscription confirmed.', ['event' => 'crm.ses.subscription_confirmed']);
    }
}
