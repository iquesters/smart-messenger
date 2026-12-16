<?php

namespace Iquesters\SmartMessenger\Tests\Feature\Jobs;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Iquesters\Integration\Models\Integration;
use Iquesters\SmartMessenger\Jobs\MessageJobs\ForwardToAgentJob;
use Iquesters\SmartMessenger\Jobs\MessageJobs\SendTelegramReplyJob;
use Iquesters\SmartMessenger\Jobs\MessageJobs\SendWhatsAppReplyJob;
use Iquesters\SmartMessenger\Models\Channel;
use Iquesters\SmartMessenger\Models\Message;
use Iquesters\SmartMessenger\Services\AgentResolverService;
use Iquesters\SmartMessenger\SmartMessengerServiceProvider;
use Mockery;
use Orchestra\Testbench\TestCase;

/**
 * Human agents work only in the KnorAI app, so ForwardToAgentJob must never
 * message an agent's WhatsApp number or the Telegram "no active agent"
 * fallback, whatever triggered it: a channel workflow, an active session
 * handover, or a chatbot handover action.
 *
 * The agent resolver is faked to report exactly the situations in which the
 * previous implementation sent those messages, so these tests fail against it.
 * Isolated from the package's misordered migration runner, like
 * OperatorInboxHandoverMetadataContractTest.
 */
class ForwardToAgentJobDisabledTest extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [SmartMessengerServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Job telemetry writes completed_jobs, which is unrelated to this contract.
        Event::forget(\Illuminate\Queue\Events\JobProcessed::class);

        foreach ([
            '2025_12_11_000000_create_provider_channels_table.php',
            '2024_12_11_000003_create_contacts_table.php',
            '2025_12_11_000001_create_channels_table.php',
            '2025_12_11_000002_create_messages_table.php',
            '2025_02_04_000006_add_integration_id_to_messages_table.php',
            '2025_12_11_000004_create_message_metas_table.php',
        ] as $file) {
            (require __DIR__ . '/../../../database/migrations/' . $file)->up();
        }
        Schema::create('organisations', function (Blueprint $table) {
            $table->id();
        });
        Schema::create('model_has_organisations', function (Blueprint $table) {
            $table->unsignedBigInteger('organisation_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
    }

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_workflow_forward_is_not_sent_to_an_active_agent_whatsapp(): void
    {
        Bus::fake([SendWhatsAppReplyJob::class, SendTelegramReplyJob::class]);
        Http::fake();
        $this->fakeAgentResolver(activeAgentPhones: ['919000000001']);

        (new ForwardToAgentJob($this->inbound('workflow'), [], null))->handle();

        Bus::assertNotDispatched(SendWhatsAppReplyJob::class);
        Bus::assertNotDispatched(SendTelegramReplyJob::class);
        Http::assertNothingSent();
    }

    public function test_chatbot_handover_is_not_sent_to_an_active_agent_whatsapp(): void
    {
        Bus::fake([SendWhatsAppReplyJob::class, SendTelegramReplyJob::class]);
        Http::fake();
        $this->fakeAgentResolver(activeAgentPhones: ['919000000001']);

        (new ForwardToAgentJob($this->inbound('handover'), [], null, $this->handoverContext()))->handle();

        Bus::assertNotDispatched(SendWhatsAppReplyJob::class);
        Bus::assertNotDispatched(SendTelegramReplyJob::class);
        Http::assertNothingSent();
    }

    public function test_no_telegram_fallback_is_sent_when_no_agent_is_active(): void
    {
        Bus::fake([SendWhatsAppReplyJob::class, SendTelegramReplyJob::class]);
        Http::fake();
        $this->fakeAgentResolver(activeAgentPhones: [], telegramChatId: 'team-chat-1');

        (new ForwardToAgentJob($this->inbound('no-agent'), [], null, $this->handoverContext()))->handle();

        Bus::assertNotDispatched(SendWhatsAppReplyJob::class);
        Bus::assertNotDispatched(SendTelegramReplyJob::class);
        Http::assertNothingSent();
    }

    /**
     * Binds an AgentResolverService that reports the given active agent
     * phones and, when no agent is active, an integration carrying a
     * Telegram fallback chat id.
     *
     * @param list<string> $activeAgentPhones WhatsApp numbers without "+".
     */
    private function fakeAgentResolver(array $activeAgentPhones, ?string $telegramChatId = null): void
    {
        $resolver = Mockery::mock(AgentResolverService::class);
        $resolver->shouldReceive('resolvePhones')
            ->andReturn(['all' => $activeAgentPhones, 'active' => $activeAgentPhones]);

        $integration = null;
        if ($telegramChatId !== null) {
            $integration = Mockery::mock(Integration::class)->makePartial();
            $integration->uid = 'woo-integration-uid';
            $integration->shouldReceive('getMeta')->with('telegram_chat_id')->andReturn($telegramChatId);
        }
        $resolver->shouldReceive('resolveActiveIntegrationFromChannel')->andReturn($integration);

        $this->app->instance(AgentResolverService::class, $resolver);
    }

    /** @return array<string, mixed> Context shaped as ProcessChatbotResponseJob builds it. */
    private function handoverContext(): array
    {
        return [
            'source' => 'chatbot_action',
            'action_id' => 'handover-queue',
            'queue_name' => 'ForwardToAgentJob',
            'summary' => [
                'turns' => [['user_message' => 'I need a human', 'chatbot_answer' => 'Connecting you now.']],
                'ai_summary' => ['handover_trigger' => 'explicit_human_agent_request'],
            ],
        ];
    }

    private function inbound(string $suffix): Message
    {
        $providerId = DB::table('channel_providers')->insertGetId([
            'uid' => (string) Str::ulid(), 'name' => 'WhatsApp',
            'small_name' => 'whatsapp', 'nature' => 'messaging',
        ]);
        $channel = Channel::create([
            'uid' => (string) Str::ulid(), 'user_id' => 1,
            'channel_provider_id' => $providerId, 'name' => 'Test WhatsApp',
        ]);
        $channel->setMeta('whatsapp_phone_number_id', 'phone-id');
        $channel->setMeta('system_user_token', 'test-token');

        return Message::create([
            'channel_id' => $channel->id,
            'message_id' => 'wa-inbound-' . $suffix,
            'from' => '919999999999', 'to' => '911234567890',
            'message_type' => 'text', 'content' => 'I need a human',
            'timestamp' => now(), 'status' => 'received',
            'created_by' => 0,
        ]);
    }
}
