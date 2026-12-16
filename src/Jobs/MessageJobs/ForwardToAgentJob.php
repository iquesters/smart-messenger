<?php

namespace Iquesters\SmartMessenger\Jobs\MessageJobs;

use Iquesters\Foundation\Jobs\BaseJob;
use Iquesters\SmartMessenger\Models\Message;

/**
 * Former WhatsApp agent-forwarding job. It now intentionally sends nothing.
 *
 * Human agents no longer receive customer messages or chatbot handover
 * summaries on their personal WhatsApp numbers (and no Telegram
 * "no active agent" fallback is sent). Agents handle conversations only in
 * the KnorAI app (Operator Inbox), which reads the handover state and sends
 * replies through OperatorReplyJob.
 *
 * The class is kept, with its original constructor arguments, so that:
 * - jobs already serialized in the queue still deserialize and finish cleanly;
 * - existing callers (channel workflows, ForwardToChatbotJob session handover,
 *   ProcessChatbotResponseJob handover actions) keep working without changes;
 * - the `queues` row named `ForwardToAgentJob` still identifies a chatbot
 *   handover action for the Operator Inbox metadata.
 *
 * Bot suppression while a human owns the conversation is unaffected: it lives
 * in ForwardToChatbotJob and SendWhatsAppReplyJob, not here.
 */
class ForwardToAgentJob extends BaseJob
{
    protected Message $inboundMessage;
    protected array $rawPayload;
    protected $contact;
    protected ?array $handoverContext = null;

    /**
     * @param mixed ...$arguments [0] inbound Message, [1] raw webhook payload,
     *                            [2] ?Contact, [3] ?array chatbot handover context.
     */
    protected function initialize(...$arguments): void
    {
        $this->inboundMessage = $arguments[0];
        $this->rawPayload = $arguments[1] ?? [];
        $this->contact = $arguments[2] ?? null;
        $this->handoverContext = $arguments[3] ?? null;
    }

    /**
     * Records that a forward to human agents was requested and skipped.
     *
     * No outbound WhatsApp or Telegram message is sent and nothing is
     * persisted. Never throws, so the queue does not retry it.
     */
    public function process(): void
    {
        $context = $this->ctx([
            'message_id' => $this->inboundMessage->id,
            'channel_id' => $this->inboundMessage->channel_id,
            'is_handover' => !empty($this->handoverContext),
            'handover_source' => $this->handoverContext['source'] ?? null,
            'handover_action_id' => $this->handoverContext['action_id'] ?? null,
        ]);

        $this->logMethodStart($context);

        $this->logInfo('WhatsApp forwarding to human agents is disabled; agents handle this conversation in the KnorAI app' . $context);

        $this->logMethodEnd($context);
    }
}
