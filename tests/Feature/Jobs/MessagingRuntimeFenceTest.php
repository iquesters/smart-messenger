<?php

namespace Iquesters\SmartMessenger\Tests\Feature\Jobs;

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Iquesters\SmartMessenger\Jobs\MessageJobs\ChatbotV3OutboundJob;
use Iquesters\SmartMessenger\Jobs\MessageJobs\NewMessageJob;
use Iquesters\SmartMessenger\Jobs\MessageJobs\ProcessChatbotResponseJob;
use Iquesters\SmartMessenger\Jobs\MessageJobs\SendWhatsAppReplyJob;
use Iquesters\SmartMessenger\Jobs\MessageJobs\StatusUpdateJob;
use Iquesters\SmartMessenger\Jobs\WhatsAppWHJob;
use Iquesters\SmartMessenger\Models\Channel;
use Iquesters\SmartMessenger\Models\Message;
use Iquesters\SmartMessenger\Services\MessagingRuntimeOwnership;
use Iquesters\SmartMessenger\SmartMessengerServiceProvider;
use Iquesters\SmartMessenger\Tests\Concerns\CreatesMessagingTables;
use Orchestra\Testbench\TestCase;

/**
 * The single-writer fence between this runtime and the Python one.
 *
 * Two properties are tested, and the first matters more: deploying this
 * changes nothing. Every channel in production has no ownership marker, so
 * every test below that omits the marker asserts the CURRENT behaviour is
 * untouched.
 */
class MessagingRuntimeFenceTest extends TestCase
{
    use CreatesMessagingTables;

    /**
     * Extends Testbench directly, NOT `Tests\TestCase`.
     *
     * The shared base calls `loadMigrationsFrom(database/migrations)`, and
     * those migrations cannot run in order on `main`: a February-dated ALTER
     * on `messages` sorts before the December-dated CREATE, so every test
     * using that base dies with "no such table: messages" (36 errors across
     * 91 tests, pre-existing). See CreatesMessagingTables for why renaming
     * the migration is not a safe fix.
     *
     * A test that cannot run is not evidence, so this one builds its schema.
     */
    protected function getPackageProviders($app)
    {
        return [SmartMessengerServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createMessagingTables();
    }

    // -- the default: nothing changes ------------------------------------

    /** @test */
    public function a_channel_with_no_marker_is_still_laravels(): void
    {
        $channel = $this->createChannel();

        $this->assertSame(
            MessagingRuntimeOwnership::LARAVEL,
            app(MessagingRuntimeOwnership::class)->ownerOf($channel)
        );
        $this->assertTrue(
            app(MessagingRuntimeOwnership::class)->laravelMayProcess($channel)
        );
    }

    /** @test */
    public function an_unmarked_channel_still_dispatches_the_inbound_chain(): void
    {
        Bus::fake([NewMessageJob::class]);
        $channel = $this->createChannel();
        $channel->setMeta('whatsapp_phone_number_id', '123456');

        Bus::dispatchSync(new WhatsAppWHJob($this->webhook(), $channel->uid));

        Bus::assertDispatched(NewMessageJob::class);
    }

    /** @test */
    public function an_explicit_laravel_marker_behaves_like_no_marker(): void
    {
        Bus::fake([NewMessageJob::class]);
        $channel = $this->createChannel();
        $channel->setMeta('whatsapp_phone_number_id', '123456');
        $channel->setMeta(MessagingRuntimeOwnership::META_KEY, 'laravel');

        Bus::dispatchSync(new WhatsAppWHJob($this->webhook(), $channel->uid));

        Bus::assertDispatched(NewMessageJob::class);
    }

    // -- a migrated channel ----------------------------------------------

    /** @test */
    public function a_python_owned_channel_does_not_process_an_inbound_message(): void
    {
        Bus::fake([NewMessageJob::class]);
        $channel = $this->createChannel();
        $channel->setMeta('whatsapp_phone_number_id', '123456');
        $channel->setMeta(MessagingRuntimeOwnership::META_KEY, 'python');

        Bus::dispatchSync(new WhatsAppWHJob($this->webhook(), $channel->uid));

        Bus::assertNotDispatched(NewMessageJob::class);
        // Nothing is saved either: the fence is checked before any write.
        $this->assertSame(0, Message::count());
    }

    /** @test */
    public function a_python_owned_channel_does_not_process_a_status_update(): void
    {
        // Sharper than the inbound case: StatusUpdateJob writes whatever
        // status arrives with no monotonicity check, so an unfenced late
        // `sent` would overwrite a `read` the Python path already recorded.
        Bus::fake([StatusUpdateJob::class]);
        $channel = $this->createChannel();
        $channel->setMeta(MessagingRuntimeOwnership::META_KEY, 'python');

        Bus::dispatchSync(new WhatsAppWHJob([
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '123456'],
                        'statuses' => [[
                            'id' => 'wamid.out',
                            'status' => 'sent',
                            'recipient_id' => '919999990001',
                        ]],
                    ],
                ]],
            ]],
        ], $channel->uid));

        Bus::assertNotDispatched(StatusUpdateJob::class);
    }

    /** @test */
    public function an_unmarked_channel_still_processes_a_status_update(): void
    {
        Bus::fake([StatusUpdateJob::class]);
        $channel = $this->createChannel();

        Bus::dispatchSync(new WhatsAppWHJob([
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '123456'],
                        'statuses' => [[
                            'id' => 'wamid.out',
                            'status' => 'sent',
                            'recipient_id' => '919999990001',
                        ]],
                    ],
                ]],
            ]],
        ], $channel->uid));

        Bus::assertDispatched(StatusUpdateJob::class);
    }

    /** @test */
    public function a_python_owned_channel_does_not_process_a_core_callback(): void
    {
        Bus::fake([ProcessChatbotResponseJob::class]);
        $message = $this->createInboundMessage('python');
        $message->channel->setMeta(MessagingRuntimeOwnership::META_KEY, 'python');

        Bus::dispatchSync(new ChatbotV3OutboundJob([
            'message_id' => $message->message_id,
            'kind' => 'final',
            'chatbot_response' => [
                'messages' => [['type' => 'text', 'content' => ['text' => 'hi']]],
            ],
        ]));

        Bus::assertNotDispatched(ProcessChatbotResponseJob::class);
    }

    /** @test */
    public function a_python_owned_channel_does_not_send_to_meta(): void
    {
        // The realistic case. The cutover drains the Laravel queue, and a
        // drain is never instantaneous: this is a job that was ALREADY queued
        // when the channel was migrated.
        Http::fake();
        $message = $this->createInboundMessage('send');
        $message->channel->setMeta(MessagingRuntimeOwnership::META_KEY, 'python');

        Bus::dispatchSync(new SendWhatsAppReplyJob($message, [
            'type' => 'text',
            'text' => 'This must not reach the customer twice',
        ]));

        Http::assertNothingSent();
        // No `failed` row either: the Python runtime owns this reply now, and
        // a failed row would show the operator an error for a reply that is
        // about to be sent by the other runtime.
        $this->assertSame(1, Message::count());
    }

    /** @test */
    public function a_queued_operator_reply_for_a_migrated_channel_stays_dispatched(): void
    {
        // Deliberately NOT failed. chatbot-util re-validates the command and
        // sends it; failing it here would surface an error for a reply that
        // is about to go, and would also let a retry here and a send there
        // both happen.
        Http::fake();
        $this->createOperatorCommandsTable();
        $message = $this->createInboundMessage('operator');
        $message->channel->setMeta(MessagingRuntimeOwnership::META_KEY, 'python');
        $uid = (string) Str::ulid();
        DB::table('operator_outbound_commands')->insert([
            'uid' => $uid,
            'organisation_id' => 1,
            'conversation_id' => 1,
            'user_id' => 7,
            'client_message_id' => 'client-1',
            'anchor_inbound_message_id' => $message->id,
            'message_type' => 'text',
            'body' => 'We are on it',
            'state' => 'dispatched',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Bus::dispatchSync(new SendWhatsAppReplyJob($message, [
            'type' => 'text',
            'text' => 'We are on it',
            '_actor' => 'operator',
            '_operator_command_uid' => $uid,
        ]));

        Http::assertNothingSent();
        $this->assertSame('dispatched', DB::table('operator_outbound_commands')
            ->where('uid', $uid)->value('state'));
    }

    // -- failing closed ---------------------------------------------------

    /** @test */
    public function an_unrecognised_owner_is_neither_runtime(): void
    {
        Bus::fake([NewMessageJob::class]);
        $channel = $this->createChannel();
        $channel->setMeta('whatsapp_phone_number_id', '123456');
        $channel->setMeta(MessagingRuntimeOwnership::META_KEY, 'maybe');

        $this->assertSame('unknown',
            app(MessagingRuntimeOwnership::class)->ownerOf($channel));

        Bus::dispatchSync(new WhatsAppWHJob($this->webhook(), $channel->uid));

        // A channel nobody owns is a stopped conversation, which an operator
        // sees. A channel both own is a duplicate send, which cannot be taken
        // back. Only one of those is recoverable.
        Bus::assertNotDispatched(NewMessageJob::class);
    }

    /** @test */
    public function two_markers_are_ambiguous_rather_than_first_wins(): void
    {
        // `Channel::getMeta()` takes ->first(), so two rows under this key
        // would silently resolve to whichever the database returned first.
        // For a key that decides which service may talk to a customer,
        // "whichever came first" is not an answer.
        $channel = $this->createChannel();
        foreach (['laravel', 'python'] as $value) {
            DB::table('channel_metas')->insert([
                'uid' => (string) Str::ulid(),
                'ref_parent' => $channel->id,
                'meta_key' => MessagingRuntimeOwnership::META_KEY,
                'meta_value' => $value,
                'status' => 'active',
                'created_by' => 1,
                'updated_by' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->assertSame('unknown',
            app(MessagingRuntimeOwnership::class)->ownerOf($channel));
        $this->assertFalse(
            app(MessagingRuntimeOwnership::class)->laravelMayProcess($channel));
    }

    /** @test */
    public function a_missing_channel_is_never_processable(): void
    {
        $this->assertFalse(
            app(MessagingRuntimeOwnership::class)->laravelMayProcess(null));
        $this->assertFalse(
            app(MessagingRuntimeOwnership::class)->laravelMayProcessChannelId(null));
        $this->assertFalse(
            app(MessagingRuntimeOwnership::class)->laravelMayProcessChannelId(999999));
    }

    // -- fixtures ---------------------------------------------------------

    private function webhook(): array
    {
        return [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => ['phone_number_id' => '123456'],
                        'contacts' => [[
                            'wa_id' => '919999990001',
                            'profile' => ['name' => 'Customer'],
                        ]],
                        'messages' => [[
                            'id' => 'wamid.inbound',
                            'from' => '919999990001',
                            'type' => 'text',
                            'text' => ['body' => 'Hello'],
                            'timestamp' => (string) now()->timestamp,
                        ]],
                    ],
                ]],
            ]],
        ];
    }

    private function createChannel(): Channel
    {
        $provider = DB::table('channel_providers')->insertGetId([
            'uid' => (string) Str::ulid(),
            'name' => 'WhatsApp',
            'small_name' => 'whatsapp',
            'nature' => 'messaging',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Channel::create([
            'uid' => (string) Str::ulid(),
            'name' => 'Fence Channel',
            'status' => 'active',
            'user_id' => 1,
            'channel_provider_id' => $provider,
            'created_by' => 1,
            'updated_by' => 1,
        ]);
    }

    private function createInboundMessage(string $suffix): Message
    {
        $channel = $this->createChannel();
        $channel->setMeta('whatsapp_phone_number_id', '123456');
        $channel->setMeta('system_user_token', 'fixture-token');

        return Message::create([
            'channel_id' => $channel->id,
            'integration_id' => 999,
            'message_id' => "wamid-{$suffix}",
            'from' => '919999990001',
            'to' => '911234567890',
            'message_type' => 'text',
            'content' => 'Hello',
            'timestamp' => now(),
            'status' => 'received',
            'raw_payload' => [],
            'raw_response' => [],
            'created_by' => 1,
            'updated_by' => 1,
        ]);
    }

    private function createOperatorCommandsTable(): void
    {
        // Owned by chatbot-util (`db/9.sql`), so this package has no migration
        // for it. Created here with the columns the sender reads.
        DB::statement('CREATE TABLE IF NOT EXISTS operator_outbound_commands (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            uid VARCHAR(26) NOT NULL UNIQUE,
            organisation_id INTEGER NOT NULL,
            conversation_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            client_message_id VARCHAR(64) NOT NULL,
            anchor_inbound_message_id INTEGER NOT NULL,
            message_type VARCHAR(20) NOT NULL DEFAULT "text",
            body TEXT NOT NULL,
            state VARCHAR(20) NOT NULL DEFAULT "dispatched",
            error_code VARCHAR(64) NULL,
            message_id INTEGER NULL,
            laravel_job_id INTEGER NULL,
            created_at DATETIME NULL,
            updated_at DATETIME NULL
        )');
    }
}
