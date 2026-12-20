<?php

namespace Iquesters\SmartMessenger\Jobs\MessageJobs;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Iquesters\Foundation\Jobs\BaseJob;
use Iquesters\Integration\Models\Integration;
use Iquesters\SmartMessenger\Constants\Constants;
use Iquesters\SmartMessenger\Models\Channel;
use Iquesters\SmartMessenger\Services\ChatbotIntegrationResolverService;

// | Scenario                 | Result                |
// | ------------------------ | --------------------- |
// | No workflow_ids          | → Chatbot job runs    |
// | workflow_ids empty array | → Chatbot job runs    |
// | Workflow inactive        | → Ignored             |
// | Meta inactive            | → Ignored             |
// | Jobs missing             | → Chatbot job runs    |
// | Jobs valid               | → All run dynamically |

class NewMessageJob extends BaseJob
{
    protected Channel $channel;
    protected array $message;
    protected array $rawPayload;
    protected ?array $metadata;
    protected array $contacts;
    protected string $platform;

    /**
     * Namespace where workflow jobs live
     */
    protected string $jobNamespace = 'Iquesters\\SmartMessenger\\Jobs\\MessageJobs\\';

    /**
     * Default fallback job (only hardcoded place allowed)
     */
    protected string $defaultJob = 'ForwardToChatbotJob';

    protected function initialize(...$arguments): void
    {
        $this->channel = $arguments[0];
        $this->message = $arguments[1];
        $this->rawPayload = $arguments[2];
        $this->metadata = $arguments[3] ?? null;
        $this->contacts = $arguments[4] ?? [];
        $this->platform = $this->detectPlatform();
    }

    /**
     * Main orchestrator
     */
    public function process(): void
    {
        $this->logMethodStart($this->ctx([
            'channel_id' => $this->channel->id,
            'message_id' => $this->getInboundMessageIdentifier(),
            'platform' => $this->platform,
        ]));

        try {
            $this->logInfo('Processing new message orchestration' . $this->ctx([
                'channel_id' => $this->channel->id,
                'message_id' => $this->getInboundMessageIdentifier(),
                'platform' => $this->platform,
            ]));

            /**
             * Step 1 — Save message
             */
            $saveMessageJob = new SaveMessageHelper(
                $this->channel,
                $this->message,
                $this->rawPayload,
                $this->metadata,
                $this->contacts
            );

            $result = $saveMessageJob->process();

            $savedMessage = $result['message'];
            $contact = $result['contact'];
            $isDuplicate = (bool) ($result['is_duplicate'] ?? false);

            if ($isDuplicate) {
                $this->logInfo('Duplicate inbound message detected, skipping downstream dispatch' . $this->ctx([
                    'channel_id' => $this->channel->id,
                    'message_id' => $this->getInboundMessageIdentifier(),
                    'saved_message_id' => $savedMessage->id ?? null,
                    'platform' => $this->platform,
                ]));
                return;
            }

            // Agents no longer reply from WhatsApp by quoting a forwarded
            // message; they reply from the KnorAI app (OperatorReplyJob).
            // Every inbound message therefore goes through the workflow.

            if (!$savedMessage) {
                $this->logWarning('Message could not be saved, stopping processing' . $this->ctx([
                    'channel_id' => $this->channel->id,
                    'message_id' => $this->getInboundMessageIdentifier(),
                    'platform' => $this->platform,
                ]));
                return;
            }

            /**
             * Step 2 — Dispatch workflow jobs
             */
            $this->dispatchForwardingJobs($savedMessage, $contact);

        } catch (\Throwable $e) {

            $this->logError('NewMessageJob failed' . $this->ctx([
                'error' => $e->getMessage(),
                'channel_id' => $this->channel->id,
                'message_id' => $this->getInboundMessageIdentifier(),
                'platform' => $this->platform,
            ]));

            throw $e;
        } finally {
            $this->logMethodEnd($this->ctx([
                'channel_id' => $this->channel->id,
                'message_id' => $this->getInboundMessageIdentifier(),
                'platform' => $this->platform,
            ]));
        }
    }

    /**
     * Dispatch jobs
     */
    protected function dispatchForwardingJobs($savedMessage, $contact): void
    {
        $jobsToRun = $this->resolveWorkflowJobs();
        $defaultClass = $this->resolveJobClass($this->defaultJob);

        /**
         * If nothing resolved → fallback default job
         */
        if (empty($jobsToRun)) {

            if ($defaultClass) {
                $this->logInfo('Using fallback default workflow job' . $this->ctx([
                    'job' => $defaultClass
                ]));

                $jobsToRun = [$defaultClass];
            }
        }

        foreach ($jobsToRun as $jobClass) {
            if ($jobClass === $defaultClass && !$this->shouldDispatchChatbotJob()) {
                $this->logInfo('Skipping chatbot dispatch for this inbound message' . $this->ctx([
                    'job' => $jobClass,
                    'channel_id' => $this->channel->id,
                    'message_id' => $this->getInboundMessageIdentifier(),
                ]));
                continue;
            }

            $jobClass::dispatch(
                $savedMessage,
                $this->rawPayload,
                $contact
            );
        }
    }

    /**
     * Resolve workflow jobs from channel → active workflows → active metas
     */
    protected function resolveWorkflowJobs(): array
    {
        $workflowIds = $this->channel->getMeta('workflow_ids');

        /**
         * If channel has no workflows configured → fallback later
         */
        if (!$workflowIds) {
            return [];
        }

        if (!is_array($workflowIds)) {
            $workflowIds = json_decode($workflowIds, true) ?? [];
        }

        if (empty($workflowIds)) {
            return [];
        }

        /**
         * Only ACTIVE workflows allowed
         */
        $activeWorkflowIds = DB::table('workflows')
            ->whereIn('id', $workflowIds)
            ->where('status', 'active')
            ->pluck('id');

        if ($activeWorkflowIds->isEmpty()) {
            return [];
        }

        /**
         * Fetch ACTIVE workflow metas
         */
        $metas = DB::table('workflow_metas')
            ->whereIn('ref_parent', $activeWorkflowIds)
            ->where('meta_key', 'workflow_jobs')
            ->where('status', 'active')
            ->pluck('meta_value');

        $jobClasses = [];

        foreach ($metas as $metaJson) {

            $jobs = json_decode($metaJson, true);

            if (!is_array($jobs)) {
                continue;
            }

            foreach ($jobs as $job) {

                if (empty($job['name'])) {
                    continue;
                }

                $class = $this->resolveJobClass($job['name']);

                if ($class) {
                    $jobClasses[] = $class;
                }
            }
        }

        return array_unique($jobClasses);
    }

    protected function shouldDispatchChatbotJob(): bool
    {
        $integration = $this->resolveActiveChatbotIntegration();

        if (!$integration) {
            return true;
        }

        $isEnabled = filter_var(
            (string) $integration->getMeta(Constants::ALLOW_INTERNAL_TESTING, 'false'),
            FILTER_VALIDATE_BOOLEAN
        );

        if (!$isEnabled) {
            return true;
        }

        return $this->shouldAllowInternalTestingRoute($integration);
    }

    protected function shouldAllowInternalTestingRoute(?Integration $integration = null): bool
    {
        $organisation = $this->channel->organisations()->first();

        if (!$organisation) {
            return false;
        }

        $integration ??= $this->resolveActiveChatbotIntegration();

        if (!$integration) {
            return false;
        }

        $incomingPhone = $this->normalizePhoneNumber($this->message['from'] ?? null);

        if ($incomingPhone === '') {
            $this->logInfo('Internal testing skipped because inbound phone is missing' . $this->ctx([
                'channel_id' => $this->channel->id,
                'message_id' => $this->getInboundMessageIdentifier(),
            ]));
            return false;
        }

        $matchedUser = User::query()
            ->whereNotNull('phone')
            ->whereHas('organisations', function ($query) use ($organisation) {
                $query->where('organisations.id', $organisation->id);
            })
            ->get(['id', 'phone'])
            ->first(function (User $user) use ($incomingPhone) {
                return $this->normalizePhoneNumber((string) $user->phone) === $incomingPhone;
            });

        if (!$matchedUser) {
            $this->logInfo('Inbound phone did not match any organisation user for internal testing' . $this->ctx([
                'channel_id' => $this->channel->id,
                'organisation_id' => $organisation->id,
                'integration_id' => $integration->id,
            ]));
            return false;
        }

        $this->logInfo('Inbound phone matched organisation user for internal testing' . $this->ctx([
            'channel_id' => $this->channel->id,
            'organisation_id' => $organisation->id,
            'integration_id' => $integration->id,
            'matched_user_id' => $matchedUser->id,
        ]));

        return true;
    }

    protected function resolveActiveChatbotIntegration(): ?Integration
    {
        $integrationId = app(ChatbotIntegrationResolverService::class)
            ->resolveIdFromChannel($this->channel);

        if (!$integrationId) {
            return null;
        }

        return Integration::query()
            ->with('metas')
            ->find($integrationId);
    }

    /**
     * Reflection-based job resolver
     */
    protected function resolveJobClass(string $jobName): ?string
    {
        $class = $this->jobNamespace . $jobName;

        if (!class_exists($class)) {
            $this->logWarning('Workflow job class not found' . $this->ctx([
                'job_class' => $class,
            ]));
            return null;
        }

        if (!is_subclass_of($class, BaseJob::class)) {
            $this->logWarning('Workflow job is not a valid BaseJob' . $this->ctx([
                'job_class' => $class,
            ]));
            return null;
        }

        return $class;
    }

    protected function detectPlatform(): string
    {
        return isset($this->message['message_id']) ? 'telegram' : 'whatsapp';
    }

    protected function getInboundMessageIdentifier(): string
    {
        return (string) ($this->message['id'] ?? $this->message['message_id'] ?? 'unknown');
    }

    protected function normalizePhoneNumber(?string $phone): string
    {
        return preg_replace('/\D+/', '', (string) $phone) ?? '';
    }

}
