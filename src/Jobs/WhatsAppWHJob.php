<?php

namespace Iquesters\SmartMessenger\Jobs;

use Iquesters\SmartMessenger\Constants\Constants;
use Iquesters\SmartMessenger\Models\Channel;
use Iquesters\SmartMessenger\Jobs\MessageJobs\NewMessageJob;
use Iquesters\SmartMessenger\Jobs\MessageJobs\StatusUpdateJob;
use Iquesters\SmartMessenger\Services\MessagingRuntimeOwnership;

class WhatsAppWHJob extends WHJob
{
    /**
     * Process WhatsApp webhook
     */
    protected function process(): void
    {
        $this->logMethodStart($this->ctx([
            'channel_uid' => $this->channelUid,
        ]));

        // Determine webhook type and dispatch appropriate job
        $webhookType = $this->determineWebhookType();

        $this->logInfo('Processing WhatsApp webhook' . $this->ctx([
            'channel_uid' => $this->channelUid,
            'type' => $webhookType
        ]));
        
        match ($webhookType) {
            'status_update' => $this->handleStatusUpdate(),
            'new_message' => $this->handleNewMessage(),
            'unknown' => $this->logInfo('Unknown webhook type, ignoring' . $this->ctx([
                'channel_uid' => $this->channelUid,
            ])),
            default => $this->logWarning('Unhandled webhook type' . $this->ctx([
                'channel_uid' => $this->channelUid,
                'type' => $webhookType,
            ]))
        };

        $this->logMethodEnd($this->ctx([
            'channel_uid' => $this->channelUid,
            'type' => $webhookType,
        ]));
    }

    /**
     * Determine the type of webhook
     */
    private function determineWebhookType(): string
    {
        // Check for status updates
        $statuses = data_get($this->payload, 'entry.0.changes.0.value.statuses', []);
        if (!empty($statuses)) {
            return 'status_update';
        }

        // Check for messages
        $messages = data_get($this->payload, 'entry.0.changes.0.value.messages', []);
        if (!empty($messages)) {
            return 'new_message';
        }

        return 'unknown';
    }

    /**
     * Handle status update webhook
     */
    private function handleStatusUpdate(): void
    {
        $statuses = data_get($this->payload, 'entry.0.changes.0.value.statuses', []);

        if (empty($statuses)) {
            return;
        }

        // Fenced as well, and for a sharper reason than the inbound path:
        // StatusUpdateJob writes whatever status arrives with no monotonicity
        // check, so an unfenced late `sent` callback would overwrite a `read`
        // the Python path had already recorded - a delivery state going
        // backwards in the Operator Inbox.
        $channel = Channel::where('uid', $this->channelUid)
            ->where('status', Constants::ACTIVE)
            ->with(['metas', 'provider'])
            ->first();

        if (!app(MessagingRuntimeOwnership::class)->laravelMayProcess($channel)) {
            $this->logInfo('Skipping WhatsApp status update: this channel is not owned by the Laravel messaging runtime' . $this->ctx([
                'channel_uid' => $this->channelUid,
                'status_count' => count($statuses),
            ]));
            return;
        }

        // Dispatch StatusUpdateJob
        StatusUpdateJob::dispatch($statuses);

        $this->logInfo('StatusUpdateJob dispatched' . $this->ctx([
            'status_count' => count($statuses)
        ]));
    }

    /**
     * Handle new message webhook
     */
    private function handleNewMessage(): void
    {
        $phoneNumberId = data_get($this->payload, 'entry.0.changes.0.value.metadata.phone_number_id');

        if (!$phoneNumberId) {
            $this->logInfo('No phone_number_id in message webhook' . $this->ctx([
                'channel_uid' => $this->channelUid,
            ]));
            return;
        }

        $waUserNumber = data_get($this->payload, 'entry.0.changes.0.value.messages.0.from');

        if (!$waUserNumber) {
            $this->logInfo('No sender number in webhook' . $this->ctx([
                'channel_uid' => $this->channelUid,
            ]));
            return;
        }

        // Resolve and validate channel
        $channel = Channel::where('uid', $this->channelUid)
            ->where('status', Constants::ACTIVE)
            ->with(['metas', 'provider'])
            ->first();

        if (!$channel) {
            $this->logWarning('Channel not found or inactive' . $this->ctx([
                'channel_uid' => $this->channelUid,
            ]));
            return;
        }

        // The single-writer fence. A channel handed to the Python messaging
        // runtime must not be processed here as well: the result would be two
        // answers to one customer question, which cannot be taken back.
        //
        // Checked AFTER the channel is resolved and BEFORE anything is saved,
        // because the marker is per channel and the channel is what the
        // webhook URL named.
        if (!app(MessagingRuntimeOwnership::class)->laravelMayProcess($channel)) {
            $this->logInfo('Skipping WhatsApp webhook: this channel is not owned by the Laravel messaging runtime' . $this->ctx([
                'channel_uid' => $this->channelUid,
                'channel_id' => $channel->id,
            ]));
            return;
        }

        // Validate phone number ID
        $phoneNumberIdMeta = $channel->getMeta('whatsapp_phone_number_id');

        if ($phoneNumberIdMeta !== $phoneNumberId) {
            $this->logWarning('Phone number ID mismatch' . $this->ctx([
                'channel_uid' => $this->channelUid,
                'expected_phone_id' => $phoneNumberIdMeta,
                'received_phone_id' => $phoneNumberId
            ]));
            return;
        }

        $this->logInfo('Channel validated, dispatching message processing' . $this->ctx([
            'channel_uid' => $this->channelUid,
            'channel_id' => $channel->id,
            'phone_number_id' => $phoneNumberId
        ]));

        // Dispatch NewMessageJob for each message
        $messages = data_get($this->payload, 'entry.0.changes.0.value.messages', []);
        $metadata = data_get($this->payload, 'entry.0.changes.0.value.metadata');
        $contacts = data_get($this->payload, 'entry.0.changes.0.value.contacts', []);

        foreach ($messages as $message) {
            NewMessageJob::dispatch(
                $channel,
                $message,
                $this->payload,
                $metadata,
                $contacts
            );

            $this->logInfo('NewMessageJob dispatched' . $this->ctx([
                'channel_id' => $channel->id,
                'message_id' => $message['id'] ?? 'unknown'
            ]));
        }
    }
}