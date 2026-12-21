<?php

namespace App\Services\Ai;

use App\Models\User;
use App\Services\CompanyInsights;

class AssistantService
{
    protected int $maxToolRoundTrips = 4;

    public function __construct(protected AnthropicClient $client, protected CompanyInsights $insights)
    {
    }

    /**
     * @param  array<int, array{role: string, content: mixed}>  $conversation
     * @param  User|null  $asUser  When given (WhatsApp), only the tools this person's role may read are offered
     *                             and the answers are trimmed to what that role may see. The website passes
     *                             nothing and keeps the whole toolbox, as before.
     * @param  string|null  $extraInstructions  Appended to the system prompt (e.g. how to format a WhatsApp reply).
     */
    public function respond(int $companyId, array $conversation, ?User $asUser = null, ?string $extraInstructions = null): string
    {
        $messages = $conversation;
        $tools = $this->toolsFor($asUser);

        if ($asUser !== null && $tools === []) {
            return __('backend.ai_assistant_no_access');
        }

        for ($i = 0; $i < $this->maxToolRoundTrips; $i++) {
            $response = $this->client->send(
                messages: $messages,
                system: $this->systemPrompt().($extraInstructions ? ' '.$extraInstructions : ''),
                tools: $tools,
                maxTokens: 1024,
            );

            $toolUses = $this->client->toolUsesFrom($response);

            if (empty($toolUses)) {
                return $this->client->textFrom($response) ?? '';
            }

            $assistantContent = array_map(function (array $block) {
                if (($block['type'] ?? null) === 'tool_use' && is_array($block['input'] ?? null) && empty($block['input'])) {
                    $block['input'] = new \stdClass;
                }

                return $block;
            }, $response['content']);

            $messages[] = ['role' => 'assistant', 'content' => $assistantContent];

            $messages[] = [
                'role' => 'user',
                'content' => array_map(fn (array $toolUse) => [
                    'type' => 'tool_result',
                    'tool_use_id' => $toolUse['id'],
                    'content' => json_encode($this->runTool($companyId, $toolUse['name'], $toolUse['input'] ?? [], $asUser)),
                ], $toolUses),
            ];
        }

        return __('backend.ai_assistant_max_steps');
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function runTool(int $companyId, string $name, array $input, ?User $asUser = null): array
    {
        // A model can ask for a tool that was never offered; the permission check is enforced here too.
        if (! $this->mayUse($asUser, $name)) {
            return ['error' => 'not_allowed'];
        }

        return match ($name) {
            'get_company_overview' => $this->visibleOverview($this->insights->companyOverview($companyId), $asUser),
            'get_projects_summary' => $this->insights->projectsSummary($companyId),
            'get_project_details' => $this->insights->projectDetails($companyId, $input['query'] ?? '') ?? ['error' => 'not_found'],
            'get_worker_alerts' => $this->insights->alertCounts($companyId),
            'get_expiring_documents' => ['documents' => $this->insights->expiringDocuments($companyId, (int) ($input['days'] ?? 30))],
            default => ['error' => 'unknown_tool'],
        };
    }

    /** What each part of the company overview needs permission to read. */
    private const OVERVIEW_PERMISSIONS = [
        'workers' => 'can_read_workers',
        'users' => 'can_read_users',
        'storages' => 'can_read_storages',
        'items' => 'can_read_items',
        'contractors' => 'can_read_contractors',
    ];

    /**
     * May this person use this tool? No user (the website) means yes: that path is unchanged.
     */
    protected function mayUse(?User $user, string $tool): bool
    {
        if ($user === null) {
            return true;
        }

        $role = $user->role;

        if (! $role) {
            return false;
        }

        return match ($tool) {
            'get_company_overview' => collect(self::OVERVIEW_PERMISSIONS)->contains(fn (string $column): bool => (bool) $role->{$column}),
            'get_projects_summary', 'get_project_details' => (bool) $role->can_read_projects,
            'get_worker_alerts', 'get_expiring_documents' => (bool) ($role->can_read_workers || $role->can_read_expired_files_report),
            default => false,
        };
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function toolsFor(?User $user): array
    {
        return array_values(array_filter($this->tools(), fn (array $tool): bool => $this->mayUse($user, $tool['name'])));
    }

    /**
     * @param  array<string, mixed>  $overview
     * @return array<string, mixed>
     */
    protected function visibleOverview(array $overview, ?User $user): array
    {
        if ($user === null) {
            return $overview;
        }

        return array_filter(
            $overview,
            fn (string $part): bool => isset(self::OVERVIEW_PERMISSIONS[$part]) && (bool) $user->role?->{self::OVERVIEW_PERMISSIONS[$part]},
            ARRAY_FILTER_USE_KEY,
        );
    }

    protected function systemPrompt(): string
    {
        return 'You are the in-app assistant for Mqawel+, a construction-company management platform. '
            .'Answer only using data returned by the provided tools — never invent numbers or project details. '
            .'For general headcount/inventory questions (how many workers, users, storages, items, or contractors the company has), always use get_company_overview instead of declining — it is the general-purpose tool for exactly those questions. '
            .'Respond in the same language the user writes in (Arabic or English). Be concise and actionable.';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function tools(): array
    {
        return [
            [
                'name' => 'get_company_overview',
                'description' => 'Get a general headcount/inventory snapshot of the company: total and active counts of workers, users (company accounts), storages, items, and contractors. Use this for any general "how many X does the company have" question.',
                'input_schema' => ['type' => 'object', 'properties' => new \stdClass, 'required' => []],
            ],
            [
                'name' => 'get_projects_summary',
                'description' => 'Get a summary of the company\'s projects: total count, counts grouped by status, and the names of currently active (pending/processing) projects.',
                'input_schema' => ['type' => 'object', 'properties' => new \stdClass, 'required' => []],
            ],
            [
                'name' => 'get_project_details',
                'description' => 'Look up a specific project by name or ID: its status, address, budget, and completion percentage.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'The project name (or part of it) or numeric ID to look up.'],
                    ],
                    'required' => ['query'],
                ],
            ],
            [
                'name' => 'get_worker_alerts',
                'description' => 'Get counts of items needing attention: expired documents, documents about to expire, incomplete document records, and workers with incomplete profiles.',
                'input_schema' => ['type' => 'object', 'properties' => new \stdClass, 'required' => []],
            ],
            [
                'name' => 'get_expiring_documents',
                'description' => 'List the company\'s documents expiring soon (files attached to workers, projects, etc.), soonest first.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'days' => ['type' => 'integer', 'description' => 'How many days ahead to check. Defaults to 30.'],
                    ],
                    'required' => [],
                ],
            ],
        ];
    }
}
