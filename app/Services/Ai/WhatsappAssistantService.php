<?php

namespace App\Services\Ai;

use App\Models\WhatsappActionLog;
use App\Models\WhatsappMessage;

/**
 * The WhatsApp-specific extension of Mqawel+'s AI assistant (SOW section 6-9):
 * classifies an inbound WhatsApp update, extracts structured facts, scores
 * confidence, and decides whether one of the 5 approved actions applies.
 *
 * Deliberately a single forced tool call (submit_whatsapp_analysis) rather than
 * AssistantService's multi-round-trip chat loop — this isn't a conversation, it's
 * one message in, one structured decision out, which is far easier to reason about,
 * log, and test than an open-ended agent loop. It reuses the same AnthropicClient
 * (one AI provider, per SOW section 13) rather than duplicating an API client.
 *
 * Confidence gating: below CONFIDENCE_THRESHOLD, or when the AI proposes a sensitive
 * action (SENSITIVE_ACTIONS — changes project status or money), the result is queued
 * for human review instead of being applied automatically (SOW section 7 & 9).
 */
class WhatsappAssistantService
{
    private const CONFIDENCE_THRESHOLD = 60;

    private const SENSITIVE_ACTIONS = ['update_status', 'log_expense'];

    /** How a reply must look on WhatsApp: it is read on a phone, and markdown is not rendered there. */
    private const WHATSAPP_STYLE = 'You are replying on WhatsApp: plain text only (no markdown tables, headings or **bold**), short lines, '
        .'at most about 8 lines, in the language the question was asked in. If a project is meant but not named, use the current project given in the question.';

    public function __construct(
        protected AnthropicClient $client,
        protected WhatsappActionExecutor $executor,
        protected AssistantService $assistant,
    ) {}

    /**
     * @param  array<string, mixed>  $context  {company_name, project_name, project_number, sender_name}
     * @param  array{mime_type: string, base64: string}|null  $image  The attached photo, when the message type is 'image'
     *                                                                — enables real vision analysis (SOW section 6, الصور)
     *                                                                instead of only reading the caption.
     * @return array<string, mixed> the same shape processMessage() documents in the controller
     */
    public function analyze(WhatsappMessage $message, string $text, array $context, ?array $image = null): array
    {
        $response = $this->client->send(
            messages: [['role' => 'user', 'content' => $this->userContent($text, $context, $image)]],
            system: $this->systemPrompt(),
            tools: [$this->tool()],
            toolChoice: ['type' => 'tool', 'name' => 'submit_whatsapp_analysis'],
            maxTokens: 1024,
        );

        $analysis = $this->client->toolInputFrom($response, 'submit_whatsapp_analysis');

        if (! $analysis) {
            throw new AiRequestException('Anthropic did not return the expected submit_whatsapp_analysis tool call.');
        }

        $confidence = max(0, min(100, (int) ($analysis['confidence'] ?? 0)));
        $action = $analysis['action'] ?? null;
        $actionResult = null;

        // A message needs review either because the model itself is unsure, or
        // because it wants to take a sensitive action — never silently auto-apply
        // a status change or an expense.
        $needsReview = $confidence < self::CONFIDENCE_THRESHOLD
            || ($action && in_array($action['key'] ?? null, self::SENSITIVE_ACTIONS, true));

        $classification = $analysis['classification'] ?? null;
        $isQuestion = $classification === 'inquiry';

        // A question is never an update: it takes no action, and its reply comes from the company's real data.
        if (! $isQuestion && $action && is_array($action) && isset($action['key']) && array_key_exists($action['key'], WhatsappActionLog::ACTIONS)) {
            $actionResult = $this->handleAction($message, $action, autoRun: ! $needsReview);
        }

        $replyText = $needsReview ? null : ($analysis['reply_text'] ?? null);
        $extracted = $analysis['extracted_fields'] ?? [];

        if ($isQuestion && ! $needsReview) {
            $replyText = $this->answerQuestion($message, $text, $context);
            $extracted[__('backend.wa_answer_field')] = $replyText;
        }

        return [
            'classification' => $classification,
            'confidence' => $confidence,
            'confidence_factors' => $analysis['confidence_factors'] ?? [],
            'extracted_fields' => $extracted,
            'language_detected' => $analysis['language_detected'] ?? null,
            'translated_text' => $analysis['translated_text'] ?? null,
            'reply_text' => $replyText,
            'needs_review' => $needsReview,
            'action' => $actionResult,
        ];
    }

    /**
     * Answer a question the same way the website's chatbot does (same tools, same company data), but only with
     * what the sender's own role may read. It never throws: whatever goes wrong, the sender gets a short honest
     * line instead of a promise nobody will keep.
     *
     * @param  array<string, mixed>  $context
     */
    private function answerQuestion(WhatsappMessage $message, string $text, array $context): string
    {
        $user = $message->user;

        if (! $message->company_id || ! $user || (int) $user->company_id !== (int) $message->company_id) {
            return __('backend.wa_inquiry_unknown_user');
        }

        $prompt = $text."\n\n(Context: asked on WhatsApp by ".($context['sender_name'] ?? 'an employee')
            .'; their current project is '.($context['project_name'] ?? 'not selected').'.)';

        try {
            $answer = trim($this->assistant->respond((int) $message->company_id, [['role' => 'user', 'content' => $prompt]], $user, self::WHATSAPP_STYLE));
        } catch (AiRequestException $e) {
            report($e);

            return __('backend.wa_inquiry_unavailable');
        }

        // WhatsApp bold is *one asterisk*; strip headings the model may still add.
        $answer = preg_replace('/^#{1,6}\s*/m', '', str_replace('**', '*', $answer)) ?? $answer;

        return $answer !== '' ? $answer : __('backend.wa_inquiry_unavailable');
    }

    /**
     * @param  array{key: string, params?: array<string, mixed>}  $action
     */
    private function handleAction(WhatsappMessage $message, array $action, bool $autoRun): array
    {
        $key = $action['key'];
        $params = $action['params'] ?? [];

        if (! $autoRun) {
            $log = WhatsappActionLog::create([
                'whatsapp_message_id' => $message->id,
                'action_key' => $key,
                'action_name' => WhatsappActionLog::ACTIONS[$key],
                'payload' => $params,
                'status' => 'pending_approval',
                'requires_approval' => true,
            ]);

            return ['action_key' => $key, 'status' => 'pending_approval', 'log_id' => $log->id];
        }

        $outcome = $this->executor->execute($key, $message, $params);

        $log = WhatsappActionLog::create([
            'whatsapp_message_id' => $message->id,
            'action_key' => $key,
            'action_name' => WhatsappActionLog::ACTIONS[$key],
            'payload' => $params,
            'result' => $outcome['result'] ?? ($outcome['error'] ? ['error' => $outcome['error']] : null),
            'status' => $outcome['ok'] ? 'success' : 'failed',
            'requires_approval' => false,
            'executed_at' => now(),
        ]);

        return ['action_key' => $key, 'status' => $log->status, 'log_id' => $log->id];
    }

    private function systemPrompt(): string
    {
        return "You are the WhatsApp update-processing assistant for Mqawel+, a construction-company management platform.\n"
            .'A field employee sent a WhatsApp message about one of their projects. Your job: classify it, extract any '
            ."concrete facts, judge your own confidence, and — only when clearly warranted — propose ONE operational action.\n\n"
            ."Classification (pick exactly one): update, warning, action_required, inquiry, complaint, note, report.\n"
            .'Use "inquiry" whenever the sender ASKS something about the company\'s own data (their projects, how many workers, '
            ."documents about to expire, a project's status or budget...). For an inquiry, do NOT answer and do NOT promise anything "
            ."(never \"we will send you...\", never invent numbers): the system answers it from the real data, so propose no action "
            ."and write just \"ok\" in reply_text.\n\n"
            .'Extracted fields: only concrete facts explicitly stated in the message (e.g. work type, percentage, location, '
            ."amount). Use short Arabic keys matching the message's own language. Never invent data that isn't in the message.\n\n"
            .'If a photo is attached: look at it directly. Describe in one extracted field what it shows (e.g. concrete work, '
            .'a receipt, a delivery, a safety issue), and if it contains readable text (a receipt, a sign, a label), transcribe '
            .'that text into its own extracted field via OCR. Do not attempt precise engineering measurements, structural-defect '
            ."detection, or comparison against drawings — general content understanding and OCR only.\n\n"
            .'language_detected: the language the message itself was written in (e.g. "Arabic", "English"). Always set this, '
            ."even for an image with no caption (use \"none\" if there is no text to detect a language from).\n\n"
            ."translated_text: ONLY when a target company language is given below AND the message's own language is clearly "
            .'different from it, provide a full, natural translation of the message into that target language. Otherwise omit '
            ."this field entirely (or send null) — never translate a message that is already in the target language.\n\n"
            .'Confidence (0-100): how clearly the message maps to your classification and extracted fields. List 2-4 short '
            ."named factors (e.g. \"clarity\", \"completeness\") each with their own 0-100 score.\n\n"
            ."Available actions — propose AT MOST ONE, and only when the message unambiguously calls for it:\n"
            ."- update_progress {percentage: 0-100}: message states a new completion percentage for the whole project.\n"
            .'- update_status {status: pending|processing|completed|cancelled}: message clearly states the project should '
            ."change to this exact status.\n"
            ."- log_expense {title, amount, currency?}: message reports a specific purchase/cost with a clear amount.\n"
            ."- notify_project_manager {note}: message needs the project's manager alerted (e.g. a safety issue, a delay).\n"
            .'- attach_file {}: an image was attached and should be kept as a project document (use whenever the message '
            ."type is an image with no other action indicated).\n"
            ."If nothing clearly applies, omit \"action\" entirely (or send null) rather than guessing.\n\n"
            .'reply_text: a short Arabic confirmation to send back to the sender, acknowledging what you understood. '
            .'Respond in the same language the message was written in.';
    }

    /**
     * @param  array<string, mixed>  $context
     * @return string|array<int, array<string, mixed>> a plain prompt string, or Claude's multimodal
     *                                                 content-block array when an image is attached
     */
    private function userContent(string $text, array $context, ?array $image): string|array
    {
        $prompt = $this->userPrompt($text, $context);

        if (! $image) {
            return $prompt;
        }

        return [
            ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $image['mime_type'], 'data' => $image['base64']]],
            ['type' => 'text', 'text' => $prompt],
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function userPrompt(string $text, array $context): string
    {
        $lines = [
            'Company: '.($context['company_name'] ?? '—'),
            'Project: '.($context['project_name'] ?? 'not yet identified'),
        ];

        if (! empty($context['project_number'])) {
            $lines[] = 'Project number: '.$context['project_number'];
        }

        $lines[] = 'Sender: '.($context['sender_name'] ?? 'unknown');

        if (! empty($context['target_language'])) {
            $lines[] = 'Company target language for translation: '.$context['target_language'];
        }

        $lines[] = '';
        $lines[] = 'Message:';
        $lines[] = $text;

        return implode("\n", $lines);
    }

    /**
     * @return array<string, mixed>
     */
    private function tool(): array
    {
        return [
            'name' => 'submit_whatsapp_analysis',
            'description' => 'Submit the structured classification, extracted data, confidence, reply, and (optionally) one proposed action for this WhatsApp message.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'classification' => [
                        'type' => 'string',
                        'enum' => array_keys(\App\Models\WhatsappMessage::CLASSIFICATIONS),
                    ],
                    'confidence' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100],
                    'confidence_factors' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'name' => ['type' => 'string'],
                                'score' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100],
                            ],
                            'required' => ['name', 'score'],
                        ],
                    ],
                    'extracted_fields' => ['type' => 'object', 'description' => 'Flexible key-value map of concrete facts found in the message.'],
                    'language_detected' => ['type' => 'string'],
                    'translated_text' => ['type' => 'string', 'description' => 'Omit entirely unless a target company language was given and differs from the message language.'],
                    'reply_text' => ['type' => 'string'],
                    'action' => [
                        'type' => 'object',
                        'description' => 'Omit this property entirely when no action clearly applies.',
                        'properties' => [
                            'key' => ['type' => 'string', 'enum' => array_keys(WhatsappActionLog::ACTIONS)],
                            'params' => ['type' => 'object'],
                        ],
                        'required' => ['key'],
                    ],
                ],
                'required' => ['classification', 'confidence', 'extracted_fields', 'language_detected', 'reply_text'],
            ],
        ];
    }
}
