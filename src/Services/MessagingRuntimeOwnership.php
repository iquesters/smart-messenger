<?php

namespace Iquesters\SmartMessenger\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Iquesters\SmartMessenger\Models\Channel;

/**
 * Which runtime owns a channel's WhatsApp messaging: this one, or Python.
 *
 * The WhatsApp message-processing lifecycle is moving to chatbot-util
 * (Util #157/#158). The move is per channel, and the failure it must not
 * produce is two authoritative writers on one channel - which is a duplicate
 * message to a customer, or two answers to one question.
 *
 * An environment variable on either side cannot prevent that: it is one
 * side's intent, two containers can disagree about it, and neither service
 * can read the other's. This row can be read by both, so it is the one fact
 * they can agree on:
 *
 *     channel_metas.messaging_runtime_owner = 'laravel' | 'python'
 *
 * ABSENT MEANS LARAVEL. That is deliberate and is the whole safety property
 * of this class: every channel in production today has no such row, so
 * deploying this changes nothing until an operator sets one. There is no
 * flag day and no behaviour that depends on a deploy ordering.
 *
 * NOTHING WRITES THIS. An operator sets it with one UPDATE during the
 * cutover, and the rollback is the same UPDATE reversed. Code that could
 * write it would be code that can take a channel from this runtime without a
 * human, which is exactly the decision a human is meant to be making.
 *
 * An unrecognised value is NEITHER owner, and both runtimes refuse. A channel
 * nobody owns is a stopped conversation; a channel both own is a duplicate
 * send to a customer. Only one of those is recoverable.
 */
class MessagingRuntimeOwnership
{
    public const META_KEY = 'messaging_runtime_owner';
    public const LARAVEL = 'laravel';
    public const PYTHON = 'python';

    /**
     * Whether this Laravel runtime may process messages for this channel.
     *
     * Fails CLOSED on an unreadable or ambiguous marker. A refused channel is
     * a conversation that stops, which an operator sees and can fix; a
     * wrongly-allowed one is a customer receiving the same answer twice from
     * two services, which cannot be taken back.
     */
    public function laravelMayProcess(?Channel $channel): bool
    {
        if (!$channel) {
            return false;
        }

        $owner = $this->ownerOf($channel);

        if ($owner === self::PYTHON) {
            Log::info('WhatsApp channel is owned by the Python messaging runtime; Laravel is standing down', [
                'channel_id' => $channel->id,
                'channel_uid' => $channel->uid,
                'owner' => $owner,
            ]);
            return false;
        }

        if ($owner !== self::LARAVEL) {
            Log::error('WhatsApp channel ownership could not be established; refusing to process', [
                'channel_id' => $channel->id,
                'channel_uid' => $channel->uid,
            ]);
            return false;
        }

        return true;
    }

    /**
     * Resolve ownership for a channel id, for callers that have no model.
     *
     * `ProcessChatbotResponseJob` and `SendWhatsAppReplyJob` both reach the
     * channel through the inbound message, so they have the model; this exists
     * for a caller that has only `messages.channel_id`.
     */
    public function laravelMayProcessChannelId(?int $channelId): bool
    {
        if (!$channelId) {
            return false;
        }

        return $this->laravelMayProcess(Channel::find($channelId));
    }

    /**
     * The raw owner, or `unknown` when the marker cannot be read as one value.
     *
     * Read with a direct query rather than `$channel->getMeta()`:
     * `getMeta` takes `->first()`, so two rows under this key would silently
     * resolve to whichever the database returned first. For a key that decides
     * which service may talk to a customer, "whichever came first" is not an
     * answer - two rows is an answer nobody has given yet.
     */
    public function ownerOf(Channel $channel): string
    {
        try {
            $values = DB::table('channel_metas')
                ->where('ref_parent', $channel->id)
                ->where('meta_key', self::META_KEY)
                ->pluck('meta_value');
        } catch (\Throwable $e) {
            Log::error('Could not read messaging runtime ownership', [
                'channel_id' => $channel->id,
                'error_type' => get_class($e),
            ]);
            return 'unknown';
        }

        if ($values->isEmpty()) {
            // The state of every channel before anybody touches anything.
            return self::LARAVEL;
        }

        if ($values->count() > 1) {
            Log::error('Ambiguous messaging runtime ownership: more than one marker', [
                'channel_id' => $channel->id,
                'marker_count' => $values->count(),
            ]);
            return 'unknown';
        }

        $owner = strtolower(trim((string) $values->first()));

        if (!in_array($owner, [self::LARAVEL, self::PYTHON], true)) {
            Log::error('Unrecognised messaging runtime owner', [
                'channel_id' => $channel->id,
                // The VALUE is logged because it is an operator-entered
                // configuration string, not customer data, and the operator
                // who mistyped it needs to see what they typed.
                'owner' => $owner,
            ]);
            return 'unknown';
        }

        return $owner;
    }
}
