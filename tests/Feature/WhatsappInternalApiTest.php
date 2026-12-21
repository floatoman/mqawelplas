<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyRole;
use App\Models\Project;
use App\Models\User;
use App\Models\WhatsappActionLog;
use App\Models\WhatsappContact;
use App\Models\WhatsappMessage;
use App\Services\Ai\AiRequestException;
use App\Services\Ai\AnthropicClient;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The internal API the WhatsApp service talks to (auth, contact resolution, message storage and
 * the AI step). Claude is faked; runs against the dev database inside a rolled-back transaction.
 */
class WhatsappInternalApiTest extends TestCase
{
    private const TOKEN = 'test-internal-token';

    private Company $company;

    private Project $project;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();

        config(['services.whatsapp_internal.token' => self::TOKEN]);

        $this->company = Company::create(['name' => 'Internal API Test Co '.uniqid()]);
        $this->project = Project::create(['company_id' => $this->company->id, 'name' => 'مشروع الاختبار', 'completion_percentage' => 10, 'status' => 'processing']);
        $this->user = User::factory()->create(['company_id' => $this->company->id]);
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $data */
    private function api(string $method, string $uri, array $data = [])
    {
        return $this->withHeaders(['X-Internal-Token' => self::TOKEN])->json($method, "/internal/whatsapp/$uri", $data);
    }

    private function message(string $type = 'text'): WhatsappMessage
    {
        $contact = WhatsappContact::create(['phone_number' => '96855512'.random_int(100, 999), 'first_seen_at' => now(), 'is_linked' => false]);

        return WhatsappMessage::create([
            'wa_message_id' => 'wamid.test.'.uniqid(),
            'whatsapp_contact_id' => $contact->id,
            'user_id' => $this->user->id,
            'company_id' => $this->company->id,
            'project_id' => $this->project->id,
            'type' => $type,
            'original_text' => 'نص',
            'status' => 'received',
            'received_at' => now(),
        ]);
    }

    /** @param  array<string, mixed>  $analysis */
    private function fakeClaude(array $analysis, int $times = 1): void
    {
        $this->mock(AnthropicClient::class, function ($mock) use ($analysis, $times) {
            $mock->shouldReceive('send')->times($times)->andReturn([]);
            $mock->shouldReceive('toolInputFrom')->times($times)->andReturn($analysis);
        });
    }

    /** @param  array<string, mixed>  $overrides */
    private function analysis(array $overrides = []): array
    {
        return [...[
            'classification' => 'update',
            'confidence' => 90,
            'confidence_factors' => [['name' => 'clarity', 'score' => 90]],
            'extracted_fields' => ['نسبة' => '60'],
            'language_detected' => 'Arabic',
            'reply_text' => 'تم تسجيل التحديث',
        ], ...$overrides];
    }

    private function process(WhatsappMessage $message)
    {
        return $this->api('POST', 'process-message', [
            'whatsapp_message_id' => $message->id, 'company_id' => $this->company->id,
            'project_id' => $this->project->id, 'user_id' => $this->user->id, 'text' => 'خلصنا 60 بالمية',
        ]);
    }

    public function test_every_route_needs_the_internal_token(): void
    {
        $this->postJson('/internal/whatsapp/resolve-contact', ['phone_number' => '96855500001'])->assertUnauthorized();
        $this->withHeaders(['X-Internal-Token' => 'wrong'])->postJson('/internal/whatsapp/resolve-contact', ['phone_number' => '96855500001'])->assertUnauthorized();
    }

    public function test_with_no_token_configured_nothing_gets_in_even_with_an_empty_header(): void
    {
        config(['services.whatsapp_internal.token' => '']);

        $this->withHeaders(['X-Internal-Token' => ''])->postJson('/internal/whatsapp/resolve-contact', ['phone_number' => '96855500001'])->assertUnauthorized();
        $this->postJson('/internal/whatsapp/resolve-contact', ['phone_number' => '96855500001'])->assertUnauthorized();
    }

    public function test_an_unknown_number_becomes_one_unlinked_contact(): void
    {
        $first = $this->api('POST', 'resolve-contact', ['phone_number' => '96855500777'])->assertOk()
            ->assertJsonPath('data.is_linked', false)->assertJsonPath('data.user', null)->assertJsonPath('data.projects', []);

        $second = $this->api('POST', 'resolve-contact', ['phone_number' => '96855500777'])->assertOk();

        $this->assertSame($first->json('data.contact_id'), $second->json('data.contact_id'));
    }

    public function test_a_number_matching_exactly_one_user_is_linked_with_their_company(): void
    {
        $this->user->update(['phone' => '55500888']);

        $this->api('POST', 'resolve-contact', ['phone_number' => '96855500888'])->assertOk()
            ->assertJsonPath('data.is_linked', true)
            ->assertJsonPath('data.user.id', $this->user->id)
            ->assertJsonPath('data.company.id', $this->company->id);
    }

    public function test_storing_the_same_whatsapp_message_twice_is_harmless(): void
    {
        $payload = ['wa_message_id' => 'wamid.dup.'.uniqid(), 'phone_number' => '96855500999', 'type' => 'text', 'original_text' => 'مرحبا'];

        $first = $this->api('POST', 'messages', $payload)->assertCreated();
        $second = $this->api('POST', 'messages', $payload)->assertOk();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, WhatsappMessage::where('wa_message_id', $payload['wa_message_id'])->count());
    }

    public function test_a_clear_progress_update_is_applied_and_answered(): void
    {
        $this->fakeClaude($this->analysis(['action' => ['key' => 'update_progress', 'params' => ['percentage' => 60]]]));
        $message = $this->message();

        $this->process($message)->assertOk()
            ->assertJsonPath('data.needs_review', false)
            ->assertJsonPath('data.reply_text', 'تم تسجيل التحديث')
            ->assertJsonPath('data.action.status', 'success');

        $this->assertSame(60, (int) $this->project->fresh()->completion_percentage);
        $this->assertSame('completed', $message->fresh()->status);
        $this->assertNotNull($message->fresh()->processed_at);
    }

    public function test_a_status_change_waits_for_approval_and_sends_no_reply(): void
    {
        $this->fakeClaude($this->analysis(['action' => ['key' => 'update_status', 'params' => ['status' => 'completed']]]));
        $message = $this->message();

        $this->process($message)->assertOk()
            ->assertJsonPath('data.needs_review', true)
            ->assertJsonPath('data.reply_text', null)
            ->assertJsonPath('data.action.status', 'pending_approval');

        $this->assertSame('processing', $this->project->fresh()->status);   // not touched
        $this->assertSame('needs_review', $message->fresh()->status);
    }

    public function test_an_expense_waits_for_approval_and_nothing_is_recorded(): void
    {
        $this->fakeClaude($this->analysis(['action' => ['key' => 'log_expense', 'params' => ['title' => 'اسمنت', 'amount' => 500]]]));
        $message = $this->message();

        $this->process($message)->assertOk()->assertJsonPath('data.action.status', 'pending_approval');

        $this->assertSame('pending_approval', WhatsappActionLog::where('whatsapp_message_id', $message->id)->value('status'));
        $this->assertSame(0, DB::table('project_expenses')->where('project_id', $this->project->id)->count());
    }

    public function test_low_confidence_goes_to_review_and_changes_nothing(): void
    {
        $this->fakeClaude($this->analysis(['confidence' => 40, 'action' => ['key' => 'update_progress', 'params' => ['percentage' => 99]]]));
        $message = $this->message();

        $this->process($message)->assertOk()
            ->assertJsonPath('data.needs_review', true)
            ->assertJsonPath('data.reply_text', null);

        $this->assertSame(10, (int) $this->project->fresh()->completion_percentage);
    }

    public function test_an_out_of_range_percentage_is_refused_by_the_executor(): void
    {
        $this->fakeClaude($this->analysis(['action' => ['key' => 'update_progress', 'params' => ['percentage' => 150]]]));
        $message = $this->message();

        $this->process($message)->assertOk()->assertJsonPath('data.action.status', 'failed');

        $this->assertSame(10, (int) $this->project->fresh()->completion_percentage);
    }

    public function test_retrying_a_processed_message_does_not_run_the_ai_or_reply_twice(): void
    {
        $this->fakeClaude($this->analysis(['action' => ['key' => 'update_progress', 'params' => ['percentage' => 60]]]), times: 1);
        $message = $this->message();

        $this->process($message)->assertOk();
        $this->process($message)->assertOk()->assertJsonPath('data.reply_text', null);   // the mock allows only ONE Claude call

        $this->assertSame(1, WhatsappActionLog::where('whatsapp_message_id', $message->id)->count());
    }

    /**
     * Fake Claude for a question: call 1 is the WhatsApp analysis (a question), then the website assistant's
     * loop runs: it asks for $toolToCall, and answers with $answer. Returns what was offered and what came back.
     *
     * @param  array<string, mixed>  $overrides  merged into the analysis
     * @return object{tools: array<int, string>, toolResult: ?array<string, mixed>, calls: int}
     */
    private function fakeQuestion(string $answer, ?string $toolToCall = 'get_company_overview', array $overrides = [], bool $assistantFails = false): object
    {
        $seen = (object) ['tools' => [], 'toolResult' => null, 'calls' => 0];
        $analysis = $this->analysis(['classification' => 'inquiry', 'reply_text' => 'ok', ...$overrides]);

        $this->mock(AnthropicClient::class, function ($mock) use ($seen, $analysis, $answer, $toolToCall, $assistantFails) {
            $mock->shouldReceive('send')->andReturnUsing(function (array $messages, ?string $system = null, ?array $tools = null) use ($seen, $answer, $toolToCall, $assistantFails) {
                $seen->calls++;

                if ($seen->calls === 1) {
                    return ['kind' => 'analysis'];
                }

                if ($assistantFails) {
                    throw new AiRequestException('Anthropic is down');
                }

                if ($seen->calls === 2) {
                    $seen->tools = array_column($tools ?? [], 'name');

                    return ['content' => $toolToCall ? [['type' => 'tool_use', 'id' => 't1', 'name' => $toolToCall, 'input' => []]] : [['type' => 'text', 'text' => $answer]]];
                }

                $seen->toolResult = json_decode(end($messages)['content'][0]['content'], true);

                return ['content' => [['type' => 'text', 'text' => $answer]]];
            });
            $mock->shouldReceive('toolInputFrom')->andReturnUsing(fn (array $response) => ($response['kind'] ?? null) === 'analysis' ? $analysis : null);
            $mock->shouldReceive('toolUsesFrom')->andReturnUsing(fn (array $response) => array_values(array_filter($response['content'] ?? [], fn ($b) => $b['type'] === 'tool_use')));
            $mock->shouldReceive('textFrom')->andReturnUsing(fn (array $response) => collect($response['content'] ?? [])->firstWhere('type', 'text')['text'] ?? null);
        });

        return $seen;
    }

    private function giveRole(array $permissions): void
    {
        $role = CompanyRole::create(['company_id' => $this->company->id, 'name' => 'wa-question-'.uniqid(), ...$permissions]);
        $this->user->update(['role_id' => $role->id]);
    }

    public function test_a_question_is_answered_from_company_data_like_the_website_chatbot(): void
    {
        $this->giveRole(['can_read_workers' => true, 'can_read_projects' => true]);
        $seen = $this->fakeQuestion('عندك 0 عمال حالياً');
        $message = $this->message();

        $this->process($message)->assertOk()
            ->assertJsonPath('data.classification', 'inquiry')
            ->assertJsonPath('data.reply_text', 'عندك 0 عمال حالياً')
            ->assertJsonPath('data.action', null);

        $this->assertContains('get_company_overview', $seen->tools);
        $this->assertArrayHasKey('workers', $seen->toolResult);
        $this->assertSame('عندك 0 عمال حالياً', $message->fresh()->extracted_fields[__('backend.wa_answer_field')]);
        $this->assertSame('completed', $message->fresh()->status);
    }

    public function test_a_question_never_runs_an_action_even_if_the_model_proposes_one(): void
    {
        $this->giveRole(['can_read_projects' => true]);
        $this->fakeQuestion('المشروع جارٍ', 'get_projects_summary', ['action' => ['key' => 'update_progress', 'params' => ['percentage' => 99]]]);

        $message = $this->message();

        $this->process($message)->assertOk()->assertJsonPath('data.action', null);

        $this->assertSame(10, (int) $this->project->fresh()->completion_percentage);
        $this->assertSame(0, WhatsappActionLog::where('whatsapp_message_id', $message->id)->count());
    }

    public function test_a_person_is_only_offered_and_given_what_their_role_may_read(): void
    {
        $this->giveRole(['can_read_workers' => true]);   // may see workers, not projects, users or items
        $seen = $this->fakeQuestion('عندك 0 عمال', 'get_company_overview');

        $this->process($this->message())->assertOk();

        $this->assertSame(['get_company_overview', 'get_worker_alerts', 'get_expiring_documents'], $seen->tools);
        $this->assertSame(['workers'], array_keys($seen->toolResult));
    }

    public function test_a_tool_the_role_may_not_use_is_refused_even_if_the_model_asks_for_it(): void
    {
        $this->giveRole(['can_read_workers' => true]);
        $seen = $this->fakeQuestion('لا أملك هذه المعلومة', 'get_project_details');

        $this->process($this->message())->assertOk();

        $this->assertNotContains('get_project_details', $seen->tools);
        $this->assertSame(['error' => 'not_allowed'], $seen->toolResult);
    }

    public function test_a_person_with_no_role_gets_a_no_access_reply_without_calling_the_assistant(): void
    {
        $seen = $this->fakeQuestion('should never be used', 'get_company_overview');

        $this->process($this->message())->assertOk()->assertJsonPath('data.reply_text', __('backend.ai_assistant_no_access'));

        $this->assertSame(1, $seen->calls);   // only the WhatsApp analysis ran
    }

    public function test_when_the_assistant_fails_the_sender_gets_an_honest_line_and_nothing_is_retried(): void
    {
        $this->giveRole(['can_read_projects' => true]);
        $this->fakeQuestion('unused', assistantFails: true);
        $message = $this->message();

        $this->process($message)->assertOk()->assertJsonPath('data.reply_text', __('backend.wa_inquiry_unavailable'));

        $this->assertNotNull($message->fresh()->processed_at);   // a retry would otherwise answer twice or not at all
    }

    public function test_a_low_confidence_question_is_left_for_review_and_not_answered(): void
    {
        $this->giveRole(['can_read_projects' => true]);
        $seen = $this->fakeQuestion('should never be used', 'get_projects_summary', ['confidence' => 40]);

        $this->process($this->message())->assertOk()
            ->assertJsonPath('data.needs_review', true)
            ->assertJsonPath('data.reply_text', null);

        $this->assertSame(1, $seen->calls);
    }

    public function test_a_failing_ai_call_returns_502_so_the_service_can_retry(): void
    {
        $this->mock(AnthropicClient::class, function ($mock) {
            $mock->shouldReceive('send')->andThrow(new AiRequestException('Anthropic is down'));
        });
        $message = $this->message();

        $this->process($message)->assertStatus(502);

        $this->assertNull($message->fresh()->processed_at);   // still retryable
    }
}
