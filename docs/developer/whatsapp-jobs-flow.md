# WhatsApp Jobs Flow

## Operator Inbox release compatibility

Human takeover, Return to AI, human reply, and reply dispatch are mandatory
capabilities for authorized operators. No new feature flags are required.
Util #123 persists the command and `OperatorReplyJob` queue row atomically;
the job reads the command by UID and uses the existing `SendWhatsAppReplyJob`.
The sender checks the conversation organisation, channel, customer, owner,
inbound anchor and reply window again before sending. An operator reply never
falls back to credentials on another channel. A command lock and persisted
command/message linkage prevent retries from sending a recorded reply twice.

Missing credentials or an invalid request payload terminate the operator
command as `failed` with `channel_credentials_unavailable` or
`reply_payload_invalid`, while retaining Laravel's failed-message record.
A successful Meta response without a usable message ID, or a connection
failure during the send, terminates the command with
`error_code=meta_delivery_uncertain`. Meta may have accepted such a request;
this code means delivery is unknown, not confirmed rejection. The sender and
parent job skip that terminal command on replay. Check the actual delivery
before initiating a new manual reply; the ambiguous command is never
automatically resent. Non-operator connection failures retain Laravel's
existing exception/retry handling.

AI replies, including progress and older jobs without `kind`, use the same
sender. The AI sender shares Util's schema/organisation/channel/customer
handover lock and reads the existing Laravel/CCX session handover payload.
Human ownership suppresses a queued AI reply. A release after its triggering
inbound also suppresses it; a new inbound after release may return to AI.
Core #141 preserves concurrent transitions and operator metadata, and removes
suppressed AI transcript entries before persisting conversation history.
Unknown `kind` remains unclassified for answer credit; `progress` never counts
as an answer. Handover acknowledgements retain their explicit metadata.

PR #87's classification and progress propagation are covered by main's shared
`aiPayload()` helper and V3 queue hop. The remaining missing-kind attribution
case is covered here. Contact lookup remains organisation scoped and session
lookup uses the chatbot integration UID, preserving tenant isolation.

Local regression checks use the isolated metadata contract fixture because
the older package test runner runs the integration-id ALTER before CREATE
messages. Run `vendor/bin/phpunit
tests/Feature/Jobs/OperatorInboxHandoverMetadataContractTest.php` and Util's
`tests/integration/test_operator_reply_pipeline.py`. The pipeline uses a
disposable SQLite database and Laravel HTTP fakes; it verifies persisted human
reply delivery, projection credit and status updates without contacting Meta.
Real MariaDB lock contention and controlled device delivery remain release
validation tasks.

## Human agents work only in the KnorAI app

Laravel no longer forwards customer messages or chatbot handover summaries to
agents' personal WhatsApp numbers, and no longer sends the Telegram
"No active agent found" fallback. `ForwardToAgentJob` is kept, with its
original arguments, so jobs already queued, channel workflows that list it and
existing callers keep working, but it only logs that the forward was skipped.
Agents read and answer handed-over conversations in the KnorAI app (Operator
Inbox, replies through `OperatorReplyJob`) or the Laravel chat panel.

An agent's WhatsApp reply that quotes a previously forwarded message is no
longer relayed to the customer; it is treated as an ordinary inbound message.

Unchanged: while a human owns the conversation, `ForwardToChatbotJob` still
skips chatbot-core and `SendWhatsAppReplyJob` still suppresses queued AI
replies. Keep the `queues` row named `ForwardToAgentJob`:
`ProcessChatbotResponseJob` uses it to recognise a chatbot handover action.

## Scope

- This document describes the current WhatsApp async flow from webhook receipt to outbound reply persistence.
- It includes the current chatbot v3 callback flow and chatbot handover behavior.

## End-to-End Flow

1. `BaseWHController::handle()` receives the webhook request.
2. For WhatsApp POST requests, `WhatsAppWHController` uses async processing and dispatches `WhatsAppWHJob`.
3. `WhatsAppWHJob` classifies the payload:
   - `status_update` -> dispatch `StatusUpdateJob`
   - `new_message` -> validate channel and dispatch `NewMessageJob` for each inbound message
4. `NewMessageJob` runs:
   - saves the inbound message through `SaveMessageHelper`
   - creates or updates the contact
   - resolves workflow jobs from channel workflow metadata
   - if nothing is configured, falls back to `ForwardToChatbotJob`
5. `ForwardToChatbotJob` prepares the chatbot v3 request and calls:
   - `https://api-chatbot.iquesters.com/api/chat/v3`
   - before that HTTP call, it now checks `chat_sessions` using `contact_uid + chatbot integration UID`
   - if the latest session state shows active human handover, it does not call chatbot-core
   - instead it writes durable `message_metas` handover markers and dispatches `ForwardToAgentJob`
6. If the chatbot API accepts the request, `ForwardToChatbotJob` does not dispatch `ProcessChatbotResponseJob` directly anymore.
   - chatbot outbound processing is now handled asynchronously outside this request path
   - Laravel receives that follow-up work later through `ChatbotV3OutboundJob`
7. `ChatbotV3OutboundJob` runs when chatbot-core/chatbot-util sends the outbound callback payload into Laravel.
   - it loads the original inbound `messages` row by `message_id`
   - it resolves the active chatbot integration from the inbound message's channel organisation
   - it dispatches `ProcessChatbotResponseJob`
8. `ProcessChatbotResponseJob` processes chatbot output:
   - converts chatbot `messages[]` into `SendWhatsAppReplyJob` instances
   - supports text replies
   - supports product replies, including media download and storage before send
   - extracts supported tool payload charts and turns them into outbound image replies
   - dispatches reply jobs as a `Bus::chain(...)` so message order is preserved
   - processes chatbot `actions[]` for handover
9. For chatbot handover actions, `ProcessChatbotResponseJob`:
   - resolves the target queue from `queues.uid = actions[].id`
   - reads `queues.name` as the job class suffix
   - currently allows only `ForwardToAgentJob`
   - extracts chatbot summary data from action payload
   - resolves the contact from the inbound message context
   - stores handover metadata on the inbound message:
     - `chatbot_handover_action_id`
     - `chatbot_handover_summary`
   - dispatches `ForwardToAgentJob`
10. `ForwardToAgentJob` only logs that the forward to human agents was skipped.
    - it sends nothing to agents' WhatsApp numbers and no Telegram fallback
    - agents handle the conversation in the KnorAI app
11. `SendWhatsAppReplyJob` sends the final outbound reply to Meta Graph API and then stores the outbound `messages` row.
    - it saves `integration_id`
    - it supports text and image payloads
    - it stores forward linkage meta when applicable
    - for image replies, it uploads stored local media to WhatsApp first and then sends the media message

## Current Chatbot Boundary

The important process change is this:

- `ForwardToChatbotJob` only submits the inbound message to chatbot v3.
- It no longer dispatches `ProcessChatbotResponseJob` directly.
- Reply delivery resumes later through `ChatbotV3OutboundJob`.

So the chatbot path is now split into two stages:

1. submit inbound message to chatbot
2. later receive chatbot outbound callback and continue local reply processing

## New Message Path

### Webhook classification

`WhatsAppWHJob` determines the payload type by reading:

- `entry.0.changes.0.value.statuses`
- `entry.0.changes.0.value.messages`

### Channel validation

For new messages it validates:

- `channel.uid`
- channel `status = active`
- channel meta `whatsapp_phone_number_id`

Only then does it dispatch `NewMessageJob`.

### Inbound save and workflow dispatch

`NewMessageJob` uses `SaveMessageHelper` to:

- prevent duplicate message insertion
- persist the inbound message
- download and store supported media
- create or update the contact

Then it dispatches workflow jobs.

## Chatbot Reply Path

### `ForwardToChatbotJob`

This job:

- resolves the chatbot integration UID for the inbound channel
- resolves the inbound contact UID
- looks up the latest non-expired `chat_sessions` row for that `contact_uid + integration_id`
- parses `context_json` for the latest effective `human_handover` state
- builds the chatbot payload from the saved inbound `messages` row
- includes text content when the message is text
- includes media URL and metadata when the message has stored media
- resolves chatbot auth token from supported integration metadata
- posts to chatbot v3

If session handover is active, it does not post to chatbot v3.

Instead it:

- writes inbound `message_metas`:
  - `human_pending`
  - `human_route_decision`
  - `human_handover_time`
  - `human_handover_source`
  - `chat_session_id`
  - `human_handover_reason`
- dispatches `ForwardToAgentJob`
- logs `route_decision=human_agent`

After a successful API response it only logs acceptance.

It intentionally does not:

- poll for reply
- sleep for sequencing
- dispatch `ProcessChatbotResponseJob` inline

### `ChatbotV3OutboundJob`

This job is now the bridge back into Laravel reply processing.

It requires:

- `message_id`
- `chatbot_response`

It then:

- loads the original inbound message by `message_id`
- resolves the chatbot integration from the inbound message's organisation context
- dispatches `ProcessChatbotResponseJob`

### `ProcessChatbotResponseJob`

This job:

- iterates chatbot `messages[]`
- routes each message by type
- creates `SendWhatsAppReplyJob` instances for supported output
- chains those jobs with `Bus::chain(...)`
- processes handover actions separately in the same parent job

Supported output currently includes:

- text
- product
- chart-like tool payload images

## Handover Path

There are now two handover paths and both remain active:

1. session-based handover enforcement before chatbot-core is called
2. chatbot `actions[]` handover after chatbot-core returns a handover decision

The original `actions[]` path is still required for the first escalation event when chatbot-core decides to hand over the conversation.

When chatbot returns `actions[]`, `ProcessChatbotResponseJob`:

- resolves the queue by `actions[].id`
- maps `queues.name` to a job class
- only accepts `ForwardToAgentJob` right now

For handover it also:

- extracts chatbot summary data
- persists summary metadata on the inbound message
- resolves the contact for the inbound message
- dispatches `ForwardToAgentJob` with handover context

`ForwardToAgentJob` then only logs that the forward was skipped. It sends
nothing to agents' WhatsApp numbers and no Telegram fallback; agents handle
the conversation in the KnorAI app.

## Return To Bot Path

When an agent returns control to the chatbot, Laravel now appends a new session-state entry instead of overwriting `context_json`.

- API endpoint: `POST /api/smart-messenger/chat-sessions/handover/return-to-bot`
- controller: `ChatSessionHandoverController`
- service: `ChatSessionHandoverService`

The service:

- finds the latest active chat session by `contact_uid + chatbot integration UID`
- opens a DB transaction
- acquires `lockForUpdate()` on the session row
- decodes the existing append-only `context_json`
- preserves the original `since_utc` when available
- appends a new `ccx_state_snapshot.payload.human_handover` entry with:
  - `active = false`
  - `status = closed`
  - `ended_by = agent`
  - `reason = agent_returned_control_to_bot`

This prevents Laravel from overwriting concurrent chatbot-core session updates.

## Reply Ordering Notes

- Ordered chatbot replies are enforced by Laravel job chaining.
- `ProcessChatbotResponseJob` creates all reply jobs first and dispatches them as a chain.
- Chatbot `actions[]` are processed in the same parent job after the reply chain is dispatched.
- Because of that, handover processing is not blocked until the reply chain finishes.

## Queue Resolution Notes

- `BaseJob` queue naming uses the short class name.
- For chatbot handover:
  - action id maps to `queues.uid`
  - queue name maps to the job class short name
  - currently expected handover job is `ForwardToAgentJob`

## Logging Notes

The main jobs in this flow use the shared logging style from foundation traits and base job helpers:

- `logMethodStart()`
- `logMethodEnd()`
- `logInfo()`
- `logDebug()`
- `logWarning()`
- `logError()`

Structured context is appended in log messages using the local `ctx(...)` helper pattern.

## Key Files

- `src/Http/Controllers/Webhook/BaseWHController.php`
- `src/Http/Controllers/Webhook/WhatsAppWHController.php`
- `src/Jobs/WhatsAppWHJob.php`
- `src/Jobs/MessageJobs/NewMessageJob.php`
- `src/Jobs/MessageJobs/SaveMessageHelper.php`
- `src/Jobs/MessageJobs/ForwardToChatbotJob.php`
- `src/Jobs/MessageJobs/ChatbotV3OutboundJob.php`
- `src/Jobs/MessageJobs/ProcessChatbotResponseJob.php`
- `src/Jobs/MessageJobs/ForwardToAgentJob.php`
- `src/Jobs/MessageJobs/SendWhatsAppReplyJob.php`
- `src/Jobs/MessageJobs/StatusUpdateJob.php`


### Shared conversation audience (database 0007)
The Laravel customer `Message` and `ChatSession` Eloquent models apply a mandatory LEGACY/CUSTOMER global scope, including the queue restoration path. Staff history belongs to Util, not these customer models. Deploy only after the externally owned Util migration 0007 has been verified; do not add another Laravel migration or enable staff writes until the coordinated release gates are green.
