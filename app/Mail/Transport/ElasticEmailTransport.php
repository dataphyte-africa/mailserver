<?php

namespace App\Mail\Transport;

use App\Services\Mail\FirstPartyClickTrackingService;
use ElasticEmail\Api\EmailsApi;
use ElasticEmail\Configuration;
use ElasticEmail\Model\EmailContent;
use ElasticEmail\Model\EmailMessageData;
use ElasticEmail\Model\EmailRecipient;
use ElasticEmail\Model\BodyPart;
use ElasticEmail\Model\MessageAttachment;
use ElasticEmail\Model\Options;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\MessageConverter;

class ElasticEmailTransport extends AbstractTransport
{
    private EmailsApi $api;

    public function __construct(string $apiKey, ?ClientInterface $client = null)
    {
        parent::__construct();

        $config = Configuration::getDefaultConfiguration()
            ->setApiKey('X-ElasticEmail-ApiKey', $apiKey);

        $this->api = new EmailsApi($client ?? new Client(), $config);
    }

    protected function doSend(SentMessage $message): void
    {
        $email = MessageConverter::toEmail($message->getOriginalMessage());

        // Read the campaign send ID set by NewsletterMailable::headers().
        // Passed as a recipient custom field so Elastic Email echoes it back
        // in every webhook notification payload — allows direct CampaignSend
        // lookup without relying on Elastic Email's own TransactionID.
        $campaignSendId = $email->getHeaders()->get('X-Campaign-Send-Id')
            ?->getBodyAsString();
        $formSubmissionId = $email->getHeaders()->get('X-Form-Submission-Id')
            ?->getBodyAsString();
        $formHandle = $email->getHeaders()->get('X-Form-Handle')
            ?->getBodyAsString();
        $submissionMode = $email->getHeaders()->get('X-Submission-Mode')
            ?->getBodyAsString();
        $subscriberId = $email->getHeaders()->get('X-Subscriber-Id')
            ?->getBodyAsString();
        $lifecycleEmail = $email->getHeaders()->get('X-Lifecycle-Email')
            ?->getBodyAsString();
        $subscriptionStatus = $email->getHeaders()->get('X-Subscription-Status')
            ?->getBodyAsString();
        $focalPointApplicationId = $email->getHeaders()->get('X-Focal-Point-Application-Id')
            ?->getBodyAsString();
        $torInvitationId = $email->getHeaders()->get('X-TOR-Invitation-ID')
            ?->getBodyAsString();

        // Build recipients
        $recipients = [];
        foreach ($email->getTo() as $address) {
            $recipient = new EmailRecipient();
            $recipient->setEmail($address->getAddress());
            $fields = [];
            if ($campaignSendId) {
                $fields['send_id'] = $campaignSendId;
            }
            if ($formSubmissionId) {
                $fields['submission_id'] = $formSubmissionId;
            }
            if ($formHandle) {
                $fields['form_handle'] = $formHandle;
            }
            if ($submissionMode) {
                $fields['submission_mode'] = $submissionMode;
            }
            if ($subscriberId) {
                $fields['subscriber_id'] = $subscriberId;
            }
            if ($lifecycleEmail) {
                $fields['lifecycle_email'] = $lifecycleEmail;
            }
            if ($subscriptionStatus) {
                $fields['subscription_status'] = $subscriptionStatus;
            }
            if ($focalPointApplicationId) {
                $fields['focal_point_application_id'] = $focalPointApplicationId;
            }
            if ($fields !== []) {
                $recipient->setFields($fields);
            }
            $recipients[] = $recipient;
        }

        $clickContext = array_filter([
            'campaign_send_id' => $campaignSendId,
            'tor_invitation_id' => $torInvitationId,
        ], fn ($value) => filled($value));

        // Build body parts
        $bodyParts = [];

        if ($email->getHtmlBody()) {
            $htmlPart = new BodyPart();
            $htmlPart->setContentType('HTML');
            $htmlPart->setContent(app(FirstPartyClickTrackingService::class)->rewriteHtml($email->getHtmlBody(), $clickContext));
            $htmlPart->setCharset('UTF-8');
            $bodyParts[] = $htmlPart;
        }

        if ($email->getTextBody()) {
            $textPart = new BodyPart();
            $textPart->setContentType('PlainText');
            $textPart->setContent($email->getTextBody());
            $textPart->setCharset('UTF-8');
            $bodyParts[] = $textPart;
        }

        // Build content
        $content = new EmailContent();
        $content->setSubject($email->getSubject());
        $content->setBody($bodyParts);

        $attachments = [];
        foreach ($email->getAttachments() as $part) {
            if ($part->getDisposition() !== 'attachment') {
                continue;
            }
            $attachments[] = new MessageAttachment([
                'binary_content' => base64_encode($part->getBody()),
                'name' => $part->getFilename() ?? 'attachment',
                'content_type' => $part->getMediaType().'/'.$part->getMediaSubtype(),
            ]);
        }
        if ($attachments !== []) {
            $content->setAttachments($attachments);
        }

        // From address
        $fromAddresses = $email->getFrom();
        if (! empty($fromAddresses)) {
            $from = array_values($fromAddresses)[0];
            $fromString = $from->getName()
                ? "\"{$from->getName()}\" <{$from->getAddress()}>"
                : $from->getAddress();
            $content->setFrom($fromString);
        }

        // Reply-To
        $replyToAddresses = $email->getReplyTo();
        if (! empty($replyToAddresses)) {
            $replyTo = array_values($replyToAddresses)[0];
            $content->setReplyTo($replyTo->getAddress());
        }

        // Custom headers (pass through List-Unsubscribe etc.)
        $headers = [];
        foreach ($email->getHeaders()->all() as $header) {
            $name = $header->getName();
            if (in_array(strtolower($name), ['list-unsubscribe', 'list-unsubscribe-post'])) {
                $headers[$name] = $header->getBodyAsString();
            }
        }
        if (! empty($headers)) {
            $content->setHeaders($headers);
        }

        // Application links must remain direct HTTPS links. Elastic Email rewrites
        // tracked clicks through the account tracking domain, which may not have a
        // valid certificate yet. Individual mailables can opt in once that host is fixed.
        $options = new Options();
        $options->setTrackOpens($this->trackingOption($email, 'X-ElasticEmail-Track-Opens', true));
        $options->setTrackClicks($this->trackingOption($email, 'X-ElasticEmail-Track-Clicks', false));

        // Build and send
        $messageData = new EmailMessageData();
        $messageData->setRecipients($recipients);
        $messageData->setContent($content);
        $messageData->setOptions($options);

        $result = $this->api->emailsPost($messageData);

        // Store the Elastic Email transaction ID on the message for webhook correlation
        if ($result && $result->getTransactionId()) {
            $message->getOriginalMessage()
                ->getHeaders()
                ->addTextHeader('X-ElasticEmail-TransactionId', $result->getTransactionId());
        }
    }

    public function __toString(): string
    {
        return 'elasticemail';
    }

    private function trackingOption(\Symfony\Component\Mime\Email $email, string $headerName, bool $default): bool
    {
        $header = $email->getHeaders()->get($headerName);

        if (! $header) {
            return $default;
        }

        return filter_var($header->getBodyAsString(), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default;
    }
}
