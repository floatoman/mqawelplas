<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Services\Ai\AnthropicClient;
use App\Services\Ai\AssistantService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The website chatbot and the mobile /api/ai/chat call the assistant without a user: they must keep every
 * tool and the full company overview. (The WhatsApp path restricts by role; see WhatsappInternalApiTest.)
 */
class AssistantServiceToolsTest extends TestCase
{
    public function test_without_a_user_the_assistant_keeps_all_its_tools_and_the_full_overview(): void
    {
        DB::beginTransaction();

        try {
            $company = Company::create(['name' => 'Assistant Tools Test '.uniqid()]);
            $calls = 0;
            $offered = [];
            $toolResult = null;

            $this->mock(AnthropicClient::class, function ($mock) use (&$calls, &$offered, &$toolResult) {
                $mock->shouldReceive('send')->andReturnUsing(function (array $messages, ?string $system = null, ?array $tools = null) use (&$calls, &$offered, &$toolResult) {
                    $calls++;

                    if ($calls === 1) {
                        $offered = array_column($tools ?? [], 'name');

                        return ['content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'get_company_overview', 'input' => []]]];
                    }

                    $toolResult = json_decode(end($messages)['content'][0]['content'], true);

                    return ['content' => [['type' => 'text', 'text' => 'done']]];
                });
                $mock->shouldReceive('toolUsesFrom')->andReturnUsing(fn (array $r) => array_values(array_filter($r['content'], fn ($b) => $b['type'] === 'tool_use')));
                $mock->shouldReceive('textFrom')->andReturnUsing(fn (array $r) => $r['content'][0]['text'] ?? null);
            });

            $reply = app(AssistantService::class)->respond($company->id, [['role' => 'user', 'content' => 'how many workers?']]);

            $this->assertSame('done', $reply);
            $this->assertSame(
                ['get_company_overview', 'get_projects_summary', 'get_project_details', 'get_worker_alerts', 'get_expiring_documents'],
                $offered,
            );
            $this->assertSame(['workers', 'users', 'storages', 'items', 'contractors'], array_keys($toolResult));
        } finally {
            DB::rollBack();
        }
    }
}
