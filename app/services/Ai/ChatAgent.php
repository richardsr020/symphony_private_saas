<?php

namespace App\Services\Ai;

use App\Core\AppLogger;
use App\Core\RolePermissions;
use App\Models\ChatConversation;
use App\Models\Dashboard;
use App\Models\AiResource;
use App\Models\AiUserNote;
use App\Models\Invoice;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;

class ChatAgent
{
    private ChatConversation $conversationModel;
    private Dashboard $dashboardModel;
    private Transaction $transactionModel;
    private Product $productModel;
    private Invoice $invoiceModel;
    private GeminiProvider $geminiProvider;
    private AiResource $aiResourceModel;
    private User $userModel;
    private AiUserNote $noteModel;
    private ?array $lastAssistantWarning = null;

    public function __construct()
    {
        $this->conversationModel = new ChatConversation();
        $this->dashboardModel = new Dashboard();
        $this->transactionModel = new Transaction();
        $this->productModel = new Product();
        $this->invoiceModel = new Invoice();
        $this->geminiProvider = new GeminiProvider();
        $this->aiResourceModel = new AiResource();
        $this->userModel = new User();
        $this->noteModel = new AiUserNote();
    }

    public function handleMessage(int $companyId, int $userId, array $payload): array
    {
        $this->lastAssistantWarning = null;
        $message = trim((string) ($payload['message'] ?? ''));
        $conversationId = (int) ($payload['conversation_id'] ?? 0);
        $confirm = (bool) ($payload['confirm'] ?? false);
        $toolName = trim((string) ($payload['tool_name'] ?? ''));
        $toolArgs = is_array($payload['tool_args'] ?? null) ? $payload['tool_args'] : [];

        $conversation = $conversationId > 0
            ? $this->conversationModel->getByIdForUser($companyId, $userId, $conversationId)
            : null;
        if (!is_array($conversation) || $conversation === []) {
            $conversation = $this->conversationModel->getOrCreateLatest($companyId, $userId);
        }
        $conversationId = (int) ($conversation['id'] ?? 0);

        if ($message !== '') {
            $this->conversationModel->appendMessage($companyId, $userId, $conversationId, 'user', [
                'text' => $message,
                'blocks' => [['type' => 'text', 'text' => $message]],
            ]);
        }

        $currentUser = $this->userModel->findById($userId);
        $userDisplayName = $this->buildUserDisplayName($currentUser);
        $userRole = RolePermissions::normalizeRole((string) ($currentUser['role'] ?? ''));

        $memorySummary = is_array($conversation) ? (string) ($conversation['memory_summary'] ?? '') : '';
        $assistant = $this->buildAssistantMessageWithAiLoop(
            $companyId,
            $userId,
            $userRole,
            $message,
            $toolName,
            $toolArgs,
            $confirm,
            $userDisplayName,
            $memorySummary,
            $conversationId
        );

        $this->conversationModel->appendMessage(
            $companyId,
            $userId,
            $conversationId,
            'assistant',
            [
                'text' => (string) ($assistant['text'] ?? ''),
                'blocks' => $assistant['blocks'] ?? [],
                'protocol' => 'mcp.v1',
            ],
            $assistant['tool_trace'] ?? []
        );

        $summary = $this->buildMemorySummary($companyId, $userId, $conversationId);
        $this->conversationModel->updateMemorySummary($conversationId, $summary);

        return [
            'conversation_id' => $conversationId,
            'protocol' => 'mcp.v1',
            'assistant' => [
                'text' => (string) ($assistant['text'] ?? ''),
                'blocks' => $assistant['blocks'] ?? [],
            ],
            'warnings' => $this->lastAssistantWarning !== null ? [$this->lastAssistantWarning] : [],
            'tool_trace' => $assistant['tool_trace'] ?? [],
            'memory_summary' => $summary,
            'system_prompt' => $this->getPrompt($companyId, 'accountant_agent', (string) (\Config::AI_SYSTEM_PROMPTS['accountant_agent'] ?? '')),
            'provider' => \Config::AI_DEFAULT_PROVIDER ?? 'internal',
        ];
    }

    public function listConversations(int $companyId, int $userId): array
    {
        $rows = $this->conversationModel->listForUser($companyId, $userId, 20);
        $result = [];
        foreach ($rows as $row) {
            $preview = '';
            $lastJson = json_decode((string) ($row['last_message_json'] ?? ''), true);
            if (is_array($lastJson)) {
                $preview = substr(trim((string) ($lastJson['text'] ?? '')), 0, 160);
            }
            $result[] = [
                'id' => (int) ($row['id'] ?? 0),
                'title' => (string) ($row['title'] ?? 'Conversation'),
                'updated_at' => (string) ($row['last_message_at'] ?? ''),
                'preview' => $preview,
                'provider' => (string) ($row['provider'] ?? 'internal'),
                'model' => (string) ($row['model'] ?? 'symphony-accountant-v1'),
            ];
        }
        return $result;
    }

    public function getConversationHistory(int $companyId, int $userId, int $conversationId): array
    {
        $conversation = $this->conversationModel->getByIdForUser($companyId, $userId, $conversationId);
        if (!is_array($conversation)) {
            return [
                'conversation' => null,
                'messages' => [],
            ];
        }

        $rows = $this->conversationModel->getMessages($companyId, $userId, $conversationId, 200);
        $messages = [];
        foreach ($rows as $row) {
            $content = json_decode((string) ($row['content_json'] ?? ''), true);
            $toolCalls = json_decode((string) ($row['tool_calls_json'] ?? ''), true);
            $messages[] = [
                'id' => (int) ($row['id'] ?? 0),
                'role' => (string) ($row['role'] ?? 'assistant'),
                'content' => is_array($content) ? $content : ['text' => '', 'blocks' => []],
                'tool_calls' => is_array($toolCalls) ? $toolCalls : [],
                'created_at' => (string) ($row['created_at'] ?? ''),
            ];
        }

        return [
            'conversation' => [
                'id' => (int) ($conversation['id'] ?? 0),
                'title' => (string) ($conversation['title'] ?? 'Conversation'),
                'memory_summary' => (string) ($conversation['memory_summary'] ?? ''),
                'provider' => (string) ($conversation['provider'] ?? 'internal'),
                'model' => (string) ($conversation['model'] ?? 'symphony-accountant-v1'),
            ],
            'messages' => $messages,
        ];
    }

    private function buildAssistantMessageWithAiLoop(
        int $companyId,
        int $userId,
        string $userRole,
        string $message,
        string $toolName,
        array $toolArgs,
        bool $confirm,
        string $userDisplayName,
        string $memorySummary,
        int $conversationId
    ): array {
        $message = trim($message);
        $toolName = trim($toolName);

        if ($message === '' && $toolName === '') {
            return [
                'text' => $this->buildDefaultAssistantMessage($userDisplayName),
                'blocks' => [],
                'tool_trace' => [],
            ];
        }

        $toolCatalog = $this->getToolCatalog($userRole);
        $toolNameSet = array_fill_keys(array_map(static fn(array $t): string => (string) ($t['name'] ?? ''), $toolCatalog), true);

        $loopTrace = [];
        $toolResultsForModel = [];

        if ($toolName !== '') {
            if (!isset($toolNameSet[$toolName])) {
                return [
                    'text' => "Tool inconnu: {$toolName}.",
                    'blocks' => [],
                    'tool_trace' => [[
                        'name' => $toolName,
                        'status' => 'error',
                        'input' => $toolArgs,
                        'output' => ['error' => 'unknown_tool'],
                    ]],
                ];
            }

            $toolExecution = $this->executeTool($companyId, $userId, $userRole, $toolName, $toolArgs, $confirm, true);
            $trace = is_array($toolExecution['tool_trace'] ?? null) ? $toolExecution['tool_trace'] : [];
            $loopTrace = array_merge($loopTrace, $trace);

            $status = (string) (($trace[0]['status'] ?? '') ?: '');
            if (in_array($status, ['confirmation_required', 'forbidden', 'error'], true)) {
                return [
                    'text' => (string) ($toolExecution['text'] ?? ''),
                    'blocks' => $toolExecution['blocks'] ?? [],
                    'tool_trace' => $loopTrace,
                ];
            }

            $toolResultsForModel[] = $this->buildToolResultForModel($toolExecution);
        }

        $maxIterations = 4;
        $iterations = 0;
        $finalText = '';
        $finalBlocks = [];
        $lastToolSignature = '';

        while ($iterations < $maxIterations) {
            $iterations++;

            $decision = $this->decideNextActionWithGemini(
                $companyId,
                $userId,
                $userRole,
                $userDisplayName,
                $message,
                $memorySummary,
                $conversationId,
                $toolCatalog,
                $toolResultsForModel
            );

            if (!is_array($decision)) {
                break;
            }

            AppLogger::debug('AI loop decision', [
                'company_id' => $companyId,
                'user_id' => $userId,
                'iteration' => $iterations,
                'type' => (string) ($decision['type'] ?? ''),
                'tool' => (string) ($decision['tool_name'] ?? ''),
            ]);

            if (($decision['type'] ?? '') === 'final') {
                $finalText = (string) ($decision['assistant_text'] ?? '');
                $finalBlocks = is_array($decision['assistant_blocks'] ?? null) ? $decision['assistant_blocks'] : [];
                if ($finalText === '') {
                    $finalText = $this->buildDefaultAssistantMessage($userDisplayName);
                }
                return [
                    'text' => $finalText,
                    'blocks' => $finalBlocks,
                    'tool_trace' => $loopTrace,
                ];
            }

            if (($decision['type'] ?? '') !== 'tool_call') {
                break;
            }

            $nextTool = trim((string) ($decision['tool_name'] ?? ''));
            $nextArgs = is_array($decision['tool_args'] ?? null) ? $decision['tool_args'] : [];
            $decisionText = trim((string) ($decision['assistant_text'] ?? ''));

            $signature = $nextTool . ':' . (string) json_encode($nextArgs, JSON_UNESCAPED_UNICODE);
            if ($signature !== '' && $signature === $lastToolSignature) {
                AppLogger::warning('AI loop stopped due to repeated tool call', [
                    'company_id' => $companyId,
                    'user_id' => $userId,
                    'tool' => $nextTool,
                ]);
                break;
            }

            if ($nextTool === '' || !isset($toolNameSet[$nextTool])) {
                AppLogger::warning('AI proposed unknown tool', [
                    'tool' => $nextTool,
                    'user_id' => $userId,
                    'company_id' => $companyId,
                ]);
                break;
            }

            $toolExecution = $this->executeTool($companyId, $userId, $userRole, $nextTool, $nextArgs, $confirm, true);
            $trace = is_array($toolExecution['tool_trace'] ?? null) ? $toolExecution['tool_trace'] : [];
            $loopTrace = array_merge($loopTrace, $trace);

            $status = (string) (($trace[0]['status'] ?? '') ?: '');
            if (in_array($status, ['confirmation_required', 'forbidden', 'error'], true)) {
                if ($status === 'confirmation_required' && $decisionText !== '') {
                    $toolExecution['text'] = $decisionText;
                }
                return [
                    'text' => (string) ($toolExecution['text'] ?? ''),
                    'blocks' => $toolExecution['blocks'] ?? [],
                    'tool_trace' => $loopTrace,
                ];
            }

            $toolResultsForModel[] = $this->buildToolResultForModel($toolExecution);
            $lastToolSignature = $signature;
        }

        $fallback = $this->buildAssistantMessage($companyId, $userId, $userRole, $message, $toolName, $toolArgs, $confirm, $userDisplayName);
        $fallback['text'] = $this->rewriteTextWithGemini($companyId, (string) ($fallback['text'] ?? ''), $message, $memorySummary, $userDisplayName);
        $fallbackTrace = is_array($fallback['tool_trace'] ?? null) ? $fallback['tool_trace'] : [];

        return [
            'text' => (string) ($fallback['text'] ?? ''),
            'blocks' => $fallback['blocks'] ?? [],
            'tool_trace' => array_merge($loopTrace, $fallbackTrace),
        ];
    }

    private function getToolCatalog(string $userRole): array
    {
        $catalog = [
            [
                'name' => 'dashboard.stats',
                'description' => 'Récupère les KPI comptables (trésorerie, revenus, dépenses, TVA) + série cashflow.',
                'args' => [],
                'requires_confirmation' => false,
            ],
            [
                'name' => 'dashboard.cashflow',
                'description' => 'Récupère uniquement la série cashflow (labels + net) pour une période.',
                'args' => [
                    'cashflow_period' => ['type' => 'string', 'required' => false, 'description' => '7d|30d|year'],
                ],
                'requires_confirmation' => false,
            ],
            [
                'name' => 'dashboard.expenses_breakdown',
                'description' => 'Récupère la répartition des dépenses sur une période (top catégories).',
                'args' => [
                    'expenses_period' => ['type' => 'string', 'required' => false, 'description' => 'month|last_month|year'],
                ],
                'requires_confirmation' => false,
            ],
            [
                'name' => 'tva.estimate',
                'description' => 'Estime la TVA à payer sur la période courante.',
                'args' => [],
                'requires_confirmation' => false,
            ],
            [
                'name' => 'transactions.recent',
                'description' => 'Liste les dernières transactions (8 max).',
                'args' => [],
                'requires_confirmation' => false,
            ],
            [
                'name' => 'transactions.list',
                'description' => 'Liste paginée des transactions avec filtres.',
                'args' => [
                    'page' => ['type' => 'integer', 'required' => false],
                    'per_page' => ['type' => 'integer', 'required' => false],
                    'type' => ['type' => 'string', 'required' => false, 'description' => 'income|expense|transfer|journal|billing|debt_payment'],
                    'q' => ['type' => 'string', 'required' => false, 'description' => 'Recherche texte'],
                    'from_date' => ['type' => 'string', 'required' => false, 'description' => 'YYYY-MM-DD'],
                    'to_date' => ['type' => 'string', 'required' => false, 'description' => 'YYYY-MM-DD'],
                ],
                'requires_confirmation' => false,
            ],
            [
                'name' => 'transactions.latest_expense',
                'description' => 'Récupère la dernière dépense enregistrée.',
                'args' => [],
                'requires_confirmation' => false,
            ],
            [
                'name' => 'transactions.latest_income',
                'description' => 'Récupère le dernier revenu enregistré.',
                'args' => [],
                'requires_confirmation' => false,
            ],
            [
                'name' => 'transactions.summary',
                'description' => 'Calcule un résumé revenus/dépenses sur une période.',
                'args' => [
                    'from_date' => ['type' => 'string', 'required' => false, 'description' => 'YYYY-MM-DD'],
                    'to_date' => ['type' => 'string', 'required' => false, 'description' => 'YYYY-MM-DD'],
                ],
                'requires_confirmation' => false,
            ],
            [
                'name' => 'transactions.create',
                'description' => 'Crée une transaction manuelle (écriture en base).',
                'args' => [
                    'description' => ['type' => 'string', 'required' => true],
                    'amount' => ['type' => 'number', 'required' => true],
                    'type' => ['type' => 'string', 'required' => true, 'description' => 'income|expense|transfer|journal'],
                    'status' => ['type' => 'string', 'required' => false, 'description' => 'posted|draft|void'],
                    'transaction_date' => ['type' => 'string', 'required' => false, 'description' => 'YYYY-MM-DD'],
                ],
                'requires_confirmation' => true,
            ],
            [
                'name' => 'transactions.update',
                'description' => 'Met à jour une transaction manuelle (écriture en base).',
                'args' => [
                    'transaction_id' => ['type' => 'integer', 'required' => true],
                    'description' => ['type' => 'string', 'required' => false],
                    'amount' => ['type' => 'number', 'required' => false],
                    'status' => ['type' => 'string', 'required' => false, 'description' => 'posted|draft|void'],
                    'transaction_date' => ['type' => 'string', 'required' => false, 'description' => 'YYYY-MM-DD'],
                ],
                'requires_confirmation' => true,
            ],
            [
                'name' => 'transactions.delete',
                'description' => 'Supprime une transaction (écriture en base).',
                'args' => [
                    'transaction_id' => ['type' => 'integer', 'required' => true],
                ],
                'requires_confirmation' => true,
            ],
            [
                'name' => 'invoices.overview',
                'description' => 'Résumé factures (total facturé/encaissé/en attente/en retard).',
                'args' => [],
                'requires_confirmation' => false,
            ],
            [
                'name' => 'invoices.list',
                'description' => 'Liste paginée des factures avec filtres.',
                'args' => [
                    'page' => ['type' => 'integer', 'required' => false],
                    'per_page' => ['type' => 'integer', 'required' => false],
                    'status' => ['type' => 'string', 'required' => false, 'description' => 'draft|sent|paid|overdue|cancelled'],
                    'q' => ['type' => 'string', 'required' => false],
                ],
                'requires_confirmation' => false,
            ],
            [
                'name' => 'invoices.latest_unpaid',
                'description' => 'Récupère la dernière facture non payée (sent/overdue).',
                'args' => [],
                'requires_confirmation' => false,
            ],
            [
                'name' => 'invoices.total_due',
                'description' => 'Calcule le montant total dû (sent + overdue).',
                'args' => [],
                'requires_confirmation' => false,
            ],
            [
                'name' => 'invoices.register_payment',
                'description' => 'Enregistre un paiement sur une facture (écriture en base).',
                'args' => [
                    'invoice_id' => ['type' => 'integer', 'required' => true],
                    'amount' => ['type' => 'number', 'required' => true],
                    'payment_date' => ['type' => 'string', 'required' => false, 'description' => 'YYYY-MM-DD'],
                ],
                'requires_confirmation' => true,
            ],
            [
                'name' => 'invoices.cancel',
                'description' => 'Annule une facture brouillon (écriture en base).',
                'args' => [
                    'invoice_id' => ['type' => 'integer', 'required' => true],
                ],
                'requires_confirmation' => true,
            ],
            [
                'name' => 'stock.summary',
                'description' => 'Résumé stock (nb produits, valeur stock, low stock, expirés).',
                'args' => [],
                'requires_confirmation' => false,
            ],
            [
                'name' => 'stock.low',
                'description' => 'Liste des produits en stock bas ou rupture.',
                'args' => [
                    'stock_state' => ['type' => 'string', 'required' => false, 'description' => 'low|out'],
                    'limit' => ['type' => 'integer', 'required' => false],
                ],
                'requires_confirmation' => false,
            ],
            [
                'name' => 'stock.expiring',
                'description' => 'Liste des produits/lots qui expirent avant une date.',
                'args' => [
                    'expiration_date' => ['type' => 'string', 'required' => true, 'description' => 'YYYY-MM-DD'],
                    'limit' => ['type' => 'integer', 'required' => false],
                ],
                'requires_confirmation' => false,
            ],
            [
                'name' => 'stock.product.create',
                'description' => 'Crée un produit en stock (écriture en base).',
                'args' => [
                    'name' => ['type' => 'string', 'required' => true],
                    'quantity' => ['type' => 'number', 'required' => false],
                    'purchase_price' => ['type' => 'number', 'required' => false],
                    'sale_price' => ['type' => 'number', 'required' => false],
                    'unit' => ['type' => 'string', 'required' => false],
                    'min_stock' => ['type' => 'number', 'required' => false],
                ],
                'requires_confirmation' => true,
            ],
            [
                'name' => 'stock.adjust',
                'description' => 'Ajuste le stock d’un produit (écriture en base).',
                'args' => [
                    'product_id' => ['type' => 'integer', 'required' => true],
                    'movement_type' => ['type' => 'string', 'required' => true, 'description' => 'in|out'],
                    'quantity' => ['type' => 'number', 'required' => true],
                    'reason' => ['type' => 'string', 'required' => false],
                ],
                'requires_confirmation' => true,
            ],
            [
                'name' => 'notes.create',
                'description' => 'Crée une note personnelle liée à la conversation (écriture en base).',
                'args' => [
                    'title' => ['type' => 'string', 'required' => false],
                    'content' => ['type' => 'string', 'required' => true],
                ],
                'requires_confirmation' => true,
            ],
            [
                'name' => 'notes.list',
                'description' => 'Liste les notes personnelles.',
                'args' => [
                    'limit' => ['type' => 'integer', 'required' => false],
                ],
                'requires_confirmation' => false,
            ],
            [
                'name' => 'clients.search',
                'description' => 'Recherche un client (nom/téléphone) et retourne une liste.',
                'args' => [
                    'query' => ['type' => 'string', 'required' => true],
                    'limit' => ['type' => 'integer', 'required' => false],
                    'only_debtors' => ['type' => 'boolean', 'required' => false],
                ],
                'requires_confirmation' => false,
            ],
        ];

        return array_values(array_filter($catalog, static function (array $tool) use ($userRole): bool {
            $name = (string) ($tool['name'] ?? '');
            if ($name === '') {
                return false;
            }
            return RolePermissions::canUseAiTool($userRole, $name);
        }));
    }

    private function buildToolResultForModel(array $toolExecution): array
    {
        $trace = is_array($toolExecution['tool_trace'] ?? null) ? $toolExecution['tool_trace'] : [];
        $first = is_array($trace[0] ?? null) ? $trace[0] : [];

        return [
            'name' => (string) ($first['name'] ?? ''),
            'status' => (string) ($first['status'] ?? ''),
            'input' => $first['input'] ?? [],
            'output' => $first['output'] ?? [],
            'assistant_text' => (string) ($toolExecution['text'] ?? ''),
        ];
    }

    private function decideNextActionWithGemini(
        int $companyId,
        int $userId,
        string $userRole,
        string $userDisplayName,
        string $userMessage,
        string $memorySummary,
        int $conversationId,
        array $toolCatalog,
        array $toolResults
    ): ?array {
        $system = $this->getPrompt($companyId, 'accountant_agent', (string) (\Config::AI_SYSTEM_PROMPTS['accountant_agent'] ?? ''));
        $ux = $this->getPrompt($companyId, 'assistant_ux', (string) (\Config::AI_SYSTEM_PROMPTS['assistant_ux'] ?? ''));
        $protocol = $this->getPrompt($companyId, 'mcp_protocol', (string) (\Config::AI_SYSTEM_PROMPTS['mcp_protocol'] ?? ''));

        $history = $this->buildConversationExcerpt($companyId, $userId, $conversationId, 10);
        $toolCatalogJson = json_encode($toolCatalog, JSON_UNESCAPED_UNICODE);
        if ($toolCatalogJson === false) {
            $toolCatalogJson = '[]';
        }
        $toolResultsJson = json_encode($toolResults, JSON_UNESCAPED_UNICODE);
        if ($toolResultsJson === false) {
            $toolResultsJson = '[]';
        }

        $instruction = "Tu es un agent comptable autonome. Tu as accès à des tools MCP (CRUD/lecture base de données).\n"
            . "Tu dois choisir entre:\n"
            . "1) Répondre directement (type=final),\n"
            . "2) Proposer un appel tool (type=tool_call).\n\n"
            . "IMPORTANT:\n"
            . "- Tu ne dois JAMAIS inventer de chiffres.\n"
            . "- Si la question nécessite des données, utilise un tool.\n"
            . "- assistant_text doit être une phrase complète (pas de phrase coupée).\n"
            . "- Tu dois STRICTEMENT répondre en JSON valide (pas de markdown, pas de texte autour).\n"
            . "- Schéma JSON:\n"
            . "{\"type\":\"final\",\"assistant_text\":\"...\",\"assistant_blocks\":[]} OU {\"type\":\"tool_call\",\"tool_name\":\"...\",\"tool_args\":{...}}.\n"
            . "- Utilise uniquement un tool présent dans available_tools.\n"
            . "- Si un tool a requires_confirmation=true, propose l'appel tool quand même, mais explique brièvement dans assistant_text ce que tu vas écrire en base.\n";

        $payload = "user_display_name: " . ($userDisplayName !== '' ? $userDisplayName : 'Utilisateur') . "\n"
            . "user_role: " . $userRole . "\n"
            . "memory_summary: " . $memorySummary . "\n"
            . "recent_history: " . $history . "\n"
            . "available_tools: " . $toolCatalogJson . "\n"
            . "tool_results: " . $toolResultsJson . "\n"
            . "user_message: " . $userMessage . "\n";

        $raw = $this->geminiProvider->generateText($system . "\n" . $ux . "\n" . $protocol . "\n" . $instruction, $payload);
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $decoded = $this->extractJsonObject($raw);
        if (!is_array($decoded)) {
            AppLogger::warning('AI returned non-JSON decision', [
                'snippet' => substr((string) $raw, 0, 600),
            ]);
            return null;
        }

        $type = (string) ($decoded['type'] ?? '');
        if ($type === 'tool_call') {
            return [
                'type' => 'tool_call',
                'assistant_text' => (string) ($decoded['assistant_text'] ?? ''),
                'tool_name' => (string) ($decoded['tool_name'] ?? ''),
                'tool_args' => is_array($decoded['tool_args'] ?? null) ? $decoded['tool_args'] : [],
            ];
        }

        if ($type === 'final') {
            return [
                'type' => 'final',
                'assistant_text' => (string) ($decoded['assistant_text'] ?? ''),
                'assistant_blocks' => is_array($decoded['assistant_blocks'] ?? null) ? $decoded['assistant_blocks'] : [],
            ];
        }

        return null;
    }

    private function buildConversationExcerpt(int $companyId, int $userId, int $conversationId, int $limit): string
    {
        $rows = $this->conversationModel->getMessages($companyId, $userId, $conversationId, max(1, min(40, $limit)));
        if ($rows === []) {
            return '';
        }
        $parts = [];
        foreach (array_slice($rows, -$limit) as $row) {
            $role = (string) ($row['role'] ?? 'assistant');
            $content = json_decode((string) ($row['content_json'] ?? ''), true);
            $text = trim((string) (is_array($content) ? ($content['text'] ?? '') : ''));
            if ($text === '') {
                continue;
            }
            $parts[] = ($role === 'user' ? 'U: ' : 'A: ') . substr($text, 0, 280);
        }
        return implode(' | ', $parts);
    }

    private function extractJsonObject(string $raw): ?array
    {
        $text = trim($raw);
        if ($text === '') {
            return null;
        }

        if (str_starts_with($text, '```')) {
            $text = preg_replace('/^```[a-zA-Z0-9_-]*\\s*/', '', $text) ?? $text;
            $text = preg_replace('/\\s*```\\s*$/', '', $text) ?? $text;
            $text = trim($text);
        }

        $first = strpos($text, '{');
        $last = strrpos($text, '}');
        if ($first === false || $last === false || $last <= $first) {
            return null;
        }

        $candidate = substr($text, $first, $last - $first + 1);
        $decoded = json_decode($candidate, true);
        if (!is_array($decoded)) {
            return null;
        }
        return $decoded;
    }

    private function buildAssistantMessage(
        int $companyId,
        int $userId,
        string $userRole,
        string $message,
        string $toolName,
        array $toolArgs,
        bool $confirm,
        string $userDisplayName
    ): array {
        $messageLower = strtolower($message);
        $includeWidgets = $this->shouldIncludeWidgets($messageLower, $toolName);
        $includeWidgetsAuto = true;

        if ($toolName !== '') {
            return $this->executeTool($companyId, $userId, $userRole, $toolName, $toolArgs, $confirm, $includeWidgets);
        }

        if (
            strpos($messageLower, 'stat') !== false ||
            strpos($messageLower, 'dashboard') !== false ||
            strpos($messageLower, 'tresorerie') !== false ||
            strpos($messageLower, 'trésorerie') !== false ||
            strpos($messageLower, 'diagram') !== false
        ) {
            return $this->executeTool($companyId, $userId, $userRole, 'dashboard.stats', [], false, $includeWidgetsAuto);
        }

        if (strpos($messageLower, 'tva') !== false) {
            return $this->executeTool($companyId, $userId, $userRole, 'tva.estimate', [], false, $includeWidgetsAuto);
        }

        if (strpos($messageLower, 'facture') !== false && strpos($messageLower, 'payer') === false) {
            return $this->executeTool($companyId, $userId, $userRole, 'invoices.overview', [], false, $includeWidgetsAuto);
        }

        if (
            (strpos($messageLower, 'transaction') !== false || strpos($messageLower, 'transactions') !== false)
            && (strpos($messageLower, 'liste') !== false || strpos($messageLower, 'lister') !== false || strpos($messageLower, 'montre') !== false || strpos($messageLower, 'affiche') !== false || strpos($messageLower, 'voir') !== false)
        ) {
            return $this->executeTool($companyId, $userId, $userRole, 'transactions.recent', [], false, $includeWidgetsAuto);
        }

        if (
            (strpos($messageLower, 'depense') !== false || strpos($messageLower, 'dépense') !== false)
            && (strpos($messageLower, 'derni') !== false || strpos($messageLower, 'dernier') !== false || strpos($messageLower, 'derniere') !== false || strpos($messageLower, 'dernière') !== false)
        ) {
            return $this->executeTool($companyId, $userId, $userRole, 'transactions.latest_expense', [], false, $includeWidgetsAuto);
        }

        if (strpos($messageLower, 'creer transaction') !== false || strpos($messageLower, 'créer transaction') !== false) {
            $amount = $this->extractAmount($message);
            $type = strpos($messageLower, 'depense') !== false ? 'expense' : 'income';
            return $this->executeTool($companyId, $userId, $userRole, 'transactions.create', [
                'description' => $type === 'expense' ? 'Depense saisie via IA' : 'Revenu saisi via IA',
                'amount' => $amount > 0 ? $amount : 0,
                'type' => $type,
                'status' => 'posted',
                'transaction_date' => date('Y-m-d'),
            ], $confirm, $includeWidgetsAuto);
        }

        if ($this->isOffTopicMessage($messageLower)) {
            return [
                'text' => $this->buildFinanceBoundaryMessage($userDisplayName),
                'blocks' => [],
                'tool_trace' => [],
            ];
        }

        return [
            'text' => $this->buildDefaultAssistantMessage($userDisplayName),
            'blocks' => $includeWidgets ? [[
                'type' => 'actions',
                'title' => 'Actions IA',
                'actions' => array_values(array_filter([
                    ['label' => 'Voir stats dashboard', 'tool' => 'dashboard.stats'],
                    ['label' => 'TVA estimee', 'tool' => 'tva.estimate'],
                    ['label' => 'Transactions recentes', 'tool' => 'transactions.recent'],
                    ['label' => 'Vue factures', 'tool' => 'invoices.overview'],
                    ['label' => 'Creer transaction test', 'tool' => 'transactions.create', 'confirm' => true],
                ], static fn(array $action): bool => !isset($action['tool']) || RolePermissions::canUseAiTool($userRole, (string) $action['tool']))),
            ]] : [],
            'tool_trace' => [],
        ];
    }

    private function executeTool(int $companyId, int $userId, string $userRole, string $toolName, array $args, bool $confirm, bool $includeWidgets): array
    {
        if (!RolePermissions::canUseAiTool($userRole, $toolName)) {
            return [
                'text' => RolePermissions::aiToolDeniedMessage($userRole, $toolName),
                'blocks' => $includeWidgets ? [[
                    'type' => 'text',
                    'text' => 'Operation bloquee selon vos droits actuels.',
                ]] : [],
                'tool_trace' => [[
                    'name' => $toolName,
                    'status' => 'forbidden',
                    'input' => $args,
                ]],
            ];
        }

        AppLogger::debug('AI tool execute', [
            'company_id' => $companyId,
            'user_id' => $userId,
            'tool' => $toolName,
            'confirm' => $confirm,
            'args' => $args,
        ]);

        if ($toolName === 'dashboard.stats') {
            $payload = $this->dashboardModel->getDashboardPayloadCached($companyId, 60, true);
            $stats = $payload['stats'] ?? [];
            $cashflow = $payload['cashflow'] ?? ['labels' => [], 'net' => []];

            return [
                'text' => sprintf(
                    'Voici la situation actuelle: trésorerie %s, revenus %s, dépenses %s, TVA à payer %s.',
                    '$' . number_format((float) ($stats['cash'] ?? 0), 2),
                    '$' . number_format((float) ($stats['revenue'] ?? 0), 2),
                    '$' . number_format((float) ($stats['expenses'] ?? 0), 2),
                    '$' . number_format((float) ($stats['vat_due'] ?? 0), 2)
                ),
                'blocks' => $includeWidgets ? [
                    [
                        'type' => 'stats',
                        'title' => 'KPI comptables',
                        'items' => [
                            ['label' => 'Tresorerie', 'value' => '$' . number_format((float) ($stats['cash'] ?? 0), 2)],
                            ['label' => 'Revenus', 'value' => '$' . number_format((float) ($stats['revenue'] ?? 0), 2)],
                            ['label' => 'Depenses', 'value' => '$' . number_format((float) ($stats['expenses'] ?? 0), 2)],
                            ['label' => 'TVA a payer', 'value' => '$' . number_format((float) ($stats['vat_due'] ?? 0), 2)],
                        ],
                    ],
                    [
                        'type' => 'chart',
                        'title' => 'Evolution tresorerie nette',
                        'chart' => 'line',
                        'labels' => $cashflow['labels'] ?? [],
                        'series' => [[
                            'label' => 'Net',
                            'data' => $cashflow['net'] ?? [],
                        ]],
                    ],
                ] : [],
                'tool_trace' => [[
                    'name' => 'dashboard.stats',
                    'status' => 'success',
                    'input' => $args,
                    'output' => [
                        'cash' => (float) ($stats['cash'] ?? 0),
                        'revenue' => (float) ($stats['revenue'] ?? 0),
                        'expenses' => (float) ($stats['expenses'] ?? 0),
                        'vat_due' => (float) ($stats['vat_due'] ?? 0),
                        'cashflow_points' => is_array($cashflow['labels'] ?? null) ? count($cashflow['labels']) : 0,
                    ],
                ]],
            ];
        }

        if ($toolName === 'dashboard.cashflow') {
            $period = trim((string) ($args['cashflow_period'] ?? '30d'));
            if ($period === '') {
                $period = '30d';
            }
            $payload = $this->dashboardModel->getDashboardPayloadCached($companyId, 60, true, [
                'cashflow_period' => $period,
            ]);
            $cashflow = $payload['cashflow'] ?? ['labels' => [], 'net' => []];

            return [
                'text' => 'Voici la série de trésorerie nette (cashflow).',
                'blocks' => $includeWidgets ? [[
                    'type' => 'chart',
                    'title' => 'Cashflow net',
                    'chart' => 'line',
                    'labels' => $cashflow['labels'] ?? [],
                    'series' => [[
                        'label' => 'Net',
                        'data' => $cashflow['net'] ?? [],
                    ]],
                ]] : [],
                'tool_trace' => [[
                    'name' => 'dashboard.cashflow',
                    'status' => 'success',
                    'input' => ['cashflow_period' => $period],
                    'output' => [
                        'points' => is_array($cashflow['labels'] ?? null) ? count($cashflow['labels']) : 0,
                    ],
                ]],
            ];
        }

        if ($toolName === 'dashboard.expenses_breakdown') {
            $period = trim((string) ($args['expenses_period'] ?? 'month'));
            if ($period === '') {
                $period = 'month';
            }
            $payload = $this->dashboardModel->getDashboardPayloadCached($companyId, 60, true, [
                'expenses_period' => $period,
            ]);
            $breakdown = $payload['expenseBreakdown'] ?? ['labels' => [], 'values' => [], 'colors' => []];

            $items = [];
            $labels = is_array($breakdown['labels'] ?? null) ? $breakdown['labels'] : [];
            foreach ($labels as $idx => $label) {
                $value = (float) (($breakdown['values'][$idx] ?? 0));
                $items[] = ['label' => (string) $label, 'value' => '$' . number_format($value, 2)];
            }

            return [
                'text' => 'Voici la répartition des dépenses.',
                'blocks' => $includeWidgets ? array_values(array_filter([
                    $items !== [] ? [
                        'type' => 'list',
                        'title' => 'Dépenses par catégorie',
                        'items' => $items,
                    ] : null,
                    [
                        'type' => 'chart',
                        'title' => 'Dépenses (top catégories)',
                        'chart' => 'doughnut',
                        'labels' => $breakdown['labels'] ?? [],
                        'series' => [[
                            'label' => 'Dépenses',
                            'data' => $breakdown['values'] ?? [],
                            'colors' => $breakdown['colors'] ?? [],
                        ]],
                    ],
                ])) : [],
                'tool_trace' => [[
                    'name' => 'dashboard.expenses_breakdown',
                    'status' => 'success',
                    'input' => ['expenses_period' => $period],
                    'output' => [
                        'labels' => $breakdown['labels'] ?? [],
                        'values' => $breakdown['values'] ?? [],
                    ],
                ]],
            ];
        }

        if ($toolName === 'tva.estimate') {
            $stats = $this->dashboardModel->getStats($companyId);
            return [
                'text' => 'La TVA estimée à payer pour la période en cours est de $' . number_format((float) ($stats['vat_due'] ?? 0), 2) . '.',
                'blocks' => $includeWidgets ? [[
                    'type' => 'stats',
                    'title' => 'TVA',
                    'items' => [
                        ['label' => 'TVA a payer', 'value' => '$' . number_format((float) ($stats['vat_due'] ?? 0), 2)],
                        ['label' => 'Periode', 'value' => date('m/Y')],
                    ],
                ]] : [],
                'tool_trace' => [[
                    'name' => 'tva.estimate',
                    'status' => 'success',
                    'input' => $args,
                    'output' => ['vat_due' => (float) ($stats['vat_due'] ?? 0)],
                ]],
            ];
        }

        if ($toolName === 'invoices.overview') {
            $stats = $this->invoiceModel->getStatsByCompany($companyId);
            return [
                'text' => sprintf(
                    'Synthèse factures: total facturé %s, encaissé %s, en attente %s, en retard %s.',
                    '$' . number_format((float) ($stats['total_billed'] ?? 0), 2),
                    '$' . number_format((float) ($stats['total_paid'] ?? 0), 2),
                    '$' . number_format((float) ($stats['total_pending'] ?? 0), 2),
                    '$' . number_format((float) ($stats['total_overdue'] ?? 0), 2)
                ),
                'blocks' => $includeWidgets ? [
                    [
                        'type' => 'stats',
                        'title' => 'Etat facturation',
                        'items' => [
                            ['label' => 'Total facture', 'value' => '$' . number_format((float) ($stats['total_billed'] ?? 0), 2)],
                            ['label' => 'Total encaisse', 'value' => '$' . number_format((float) ($stats['total_paid'] ?? 0), 2)],
                            ['label' => 'En attente', 'value' => '$' . number_format((float) ($stats['total_pending'] ?? 0), 2)],
                            ['label' => 'En retard', 'value' => '$' . number_format((float) ($stats['total_overdue'] ?? 0), 2)],
                        ],
                    ],
                    [
                        'type' => 'actions',
                        'title' => 'Actions factures',
                        'actions' => [
                            ['label' => 'Voir factures', 'href' => '/invoices'],
                            ['label' => 'Creer facture', 'href' => '/invoices/create'],
                        ],
                    ],
                ] : [],
                'tool_trace' => [[
                    'name' => 'invoices.overview',
                    'status' => 'success',
                    'input' => $args,
                    'output' => $stats,
                ]],
            ];
        }

        if ($toolName === 'invoices.list') {
            $page = max(1, (int) ($args['page'] ?? 1));
            $perPage = max(1, min(20, (int) ($args['per_page'] ?? 10)));
            $filters = [];
            foreach (['status', 'q'] as $key) {
                if (isset($args[$key]) && trim((string) $args[$key]) !== '') {
                    $filters[$key] = (string) $args[$key];
                }
            }

            $rows = $this->invoiceModel->getByCompanyPaginated($companyId, $filters, $page, $perPage, 'invoice_date', 'desc');
            $items = [];
            foreach ($rows['rows'] ?? [] as $row) {
                $due = (float) ($row['total'] ?? 0) - (float) ($row['paid_amount'] ?? 0);
                $items[] = [
                    'label' => (string) ($row['invoice_number'] ?? '') . ' - ' . (string) ($row['customer_name'] ?? 'Client'),
                    'value' => '$' . number_format((float) ($row['total'] ?? 0), 2) . ($due > 0 ? ' (dû $' . number_format($due, 2) . ')' : ''),
                    'meta' => (string) ($row['status'] ?? ''),
                ];
            }

            return [
                'text' => $items === [] ? 'Aucune facture trouvée.' : 'Voici la liste des factures.',
                'blocks' => $includeWidgets ? [[
                    'type' => 'list',
                    'title' => 'Factures',
                    'items' => $items,
                ]] : [],
                'tool_trace' => [[
                    'name' => 'invoices.list',
                    'status' => 'success',
                    'input' => ['page' => $page, 'per_page' => $perPage, 'filters' => $filters],
                    'output' => ['count' => count($items), 'total' => (int) ($rows['total'] ?? 0)],
                ]],
            ];
        }

        if ($toolName === 'invoices.latest_unpaid') {
            $candidate = null;
            $sent = $this->invoiceModel->getByCompanyPaginated($companyId, ['status' => 'sent'], 1, 1, 'invoice_date', 'desc');
            if (is_array($sent['rows'] ?? null) && isset($sent['rows'][0]) && is_array($sent['rows'][0])) {
                $candidate = $sent['rows'][0];
            } else {
                $overdue = $this->invoiceModel->getByCompanyPaginated($companyId, ['status' => 'overdue'], 1, 1, 'invoice_date', 'desc');
                if (is_array($overdue['rows'] ?? null) && isset($overdue['rows'][0]) && is_array($overdue['rows'][0])) {
                    $candidate = $overdue['rows'][0];
                }
            }

            if (!is_array($candidate)) {
                return [
                    'text' => 'Je ne vois aucune facture impayée pour le moment.',
                    'blocks' => [],
                    'tool_trace' => [[
                        'name' => 'invoices.latest_unpaid',
                        'status' => 'success',
                        'input' => $args,
                        'output' => ['found' => false],
                    ]],
                ];
            }

            $due = (float) ($candidate['total'] ?? 0) - (float) ($candidate['paid_amount'] ?? 0);
            $due = max(0.0, $due);

            return [
                'text' => 'Voici la dernière facture impayée.',
                'blocks' => $includeWidgets ? [[
                    'type' => 'stats',
                    'title' => 'Facture impayée',
                    'items' => [
                        ['label' => 'ID', 'value' => (string) ($candidate['id'] ?? 0)],
                        ['label' => 'Numéro', 'value' => (string) ($candidate['invoice_number'] ?? '-')],
                        ['label' => 'Client', 'value' => (string) ($candidate['customer_name'] ?? '-')],
                        ['label' => 'Statut', 'value' => (string) ($candidate['status'] ?? '-')],
                        ['label' => 'Total', 'value' => '$' . number_format((float) ($candidate['total'] ?? 0), 2)],
                        ['label' => 'Dû', 'value' => '$' . number_format($due, 2)],
                    ],
                ]] : [],
                'tool_trace' => [[
                    'name' => 'invoices.latest_unpaid',
                    'status' => 'success',
                    'input' => $args,
                    'output' => ['found' => true, 'invoice_id' => (int) ($candidate['id'] ?? 0), 'due' => round($due, 2)],
                ]],
            ];
        }

        if ($toolName === 'invoices.total_due') {
            $sent = $this->invoiceModel->getByCompanyPaginated($companyId, ['status' => 'sent'], 1, 100, 'invoice_date', 'desc');
            $overdue = $this->invoiceModel->getByCompanyPaginated($companyId, ['status' => 'overdue'], 1, 100, 'invoice_date', 'desc');
            $totalDue = 0.0;
            foreach (array_merge($sent['rows'] ?? [], $overdue['rows'] ?? []) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $due = (float) ($row['total'] ?? 0) - (float) ($row['paid_amount'] ?? 0);
                if ($due > 0) {
                    $totalDue += $due;
                }
            }

            return [
                'text' => 'Montant total dû (factures envoyées/en retard): $' . number_format($totalDue, 2) . '.',
                'blocks' => $includeWidgets ? [[
                    'type' => 'stats',
                    'title' => 'Total dû',
                    'items' => [
                        ['label' => 'Total dû', 'value' => '$' . number_format($totalDue, 2)],
                    ],
                ]] : [],
                'tool_trace' => [[
                    'name' => 'invoices.total_due',
                    'status' => 'success',
                    'input' => $args,
                    'output' => ['total_due' => round($totalDue, 2)],
                ]],
            ];
        }

        if ($toolName === 'invoices.cancel') {
            if (!$confirm) {
                return [
                    'text' => 'Je peux annuler cette facture brouillon, mais je dois d’abord obtenir votre confirmation explicite.',
                    'blocks' => $includeWidgets ? [[
                        'type' => 'actions',
                        'title' => 'Confirmation',
                        'actions' => [[
                            'label' => 'Confirmer annulation',
                            'tool' => 'invoices.cancel',
                            'confirm' => true,
                            'tool_args' => $args,
                        ]],
                    ]] : [],
                    'tool_trace' => [[
                        'name' => 'invoices.cancel',
                        'status' => 'confirmation_required',
                        'input' => $args,
                    ]],
                ];
            }

            $invoiceId = (int) ($args['invoice_id'] ?? 0);
            if ($invoiceId <= 0) {
                return [
                    'text' => 'invoice_id invalide.',
                    'blocks' => [],
                    'tool_trace' => [[
                        'name' => 'invoices.cancel',
                        'status' => 'error',
                        'input' => $args,
                        'output' => ['error' => 'invalid_invoice_id'],
                    ]],
                ];
            }

            $ok = $this->invoiceModel->cancelDraft($companyId, $invoiceId, $userId);
            return [
                'text' => $ok ? 'Facture annulée.' : 'Échec annulation de la facture.',
                'blocks' => [],
                'tool_trace' => [[
                    'name' => 'invoices.cancel',
                    'status' => $ok ? 'success' : 'error',
                    'input' => $args,
                    'output' => ['cancelled' => $ok, 'invoice_id' => $invoiceId],
                ]],
            ];
        }

        if ($toolName === 'transactions.recent') {
            $rows = $this->transactionModel->getByCompanyPaginated($companyId, [], 1, 8, 'transaction_date', 'desc');
            $items = [];
            foreach ($rows['rows'] ?? [] as $row) {
                $items[] = [
                    'label' => (string) ($row['description'] ?? '-'),
                    'value' => '$' . number_format((float) max((float) ($row['debit_total'] ?? 0), (float) ($row['credit_total'] ?? 0)), 2),
                    'meta' => (string) ($row['transaction_date'] ?? ''),
                ];
            }
            return [
                'text' => $items === []
                    ? 'Je ne vois aucune transaction récente pour le moment.'
                    : 'Je viens de récupérer vos transactions récentes. Voulez-vous un détail par type (revenu/dépense) ?',
                'blocks' => $includeWidgets ? [[
                    'type' => 'list',
                    'title' => 'Dernieres transactions',
                    'items' => $items,
                ]] : [],
                'tool_trace' => [[
                    'name' => 'transactions.recent',
                    'status' => 'success',
                    'input' => $args,
                    'output' => ['count' => count($items)],
                ]],
            ];
        }

        if ($toolName === 'transactions.list') {
            $page = max(1, (int) ($args['page'] ?? 1));
            $perPage = max(1, min(20, (int) ($args['per_page'] ?? 10)));
            $filters = [];
            foreach (['type', 'q', 'from_date', 'to_date', 'status'] as $key) {
                if (isset($args[$key]) && trim((string) $args[$key]) !== '') {
                    $filters[$key] = $args[$key];
                }
            }

            $rows = $this->transactionModel->getByCompanyPaginated($companyId, $filters, $page, $perPage, 'transaction_date', 'desc');
            $items = [];
            foreach ($rows['rows'] ?? [] as $row) {
                $amount = (float) max((float) ($row['debit_total'] ?? 0), (float) ($row['credit_total'] ?? 0));
                $items[] = [
                    'label' => (string) ($row['transaction_date'] ?? '') . ' - ' . (string) ($row['description'] ?? '-'),
                    'value' => '$' . number_format($amount, 2),
                    'meta' => (string) ($row['type'] ?? ''),
                ];
            }

            return [
                'text' => $items === [] ? 'Aucune transaction trouvée pour ces filtres.' : 'Voici la liste des transactions.',
                'blocks' => $includeWidgets ? [[
                    'type' => 'list',
                    'title' => 'Transactions',
                    'items' => $items,
                ]] : [],
                'tool_trace' => [[
                    'name' => 'transactions.list',
                    'status' => 'success',
                    'input' => ['page' => $page, 'per_page' => $perPage, 'filters' => $filters],
                    'output' => [
                        'count' => count($items),
                        'total' => (int) ($rows['total'] ?? 0),
                        'page' => (int) ($rows['page'] ?? $page),
                    ],
                ]],
            ];
        }

        if ($toolName === 'transactions.latest_expense') {
            $rows = $this->transactionModel->getByCompanyPaginated($companyId, ['type' => 'expense'], 1, 1, 'transaction_date', 'desc');
            $row = is_array($rows['rows'] ?? null) && isset($rows['rows'][0]) && is_array($rows['rows'][0]) ? $rows['rows'][0] : null;
            if (!is_array($row)) {
                return [
                    'text' => 'Je ne vois aucune dépense enregistrée pour le moment.',
                    'blocks' => [],
                    'tool_trace' => [[
                        'name' => 'transactions.latest_expense',
                        'status' => 'success',
                        'input' => $args,
                        'output' => ['found' => false],
                    ]],
                ];
            }

            $amount = (float) max((float) ($row['debit_total'] ?? 0), (float) ($row['credit_total'] ?? 0));
            $date = (string) ($row['transaction_date'] ?? '');
            $description = (string) ($row['description'] ?? '-');
            $reference = (string) ($row['reference'] ?? '');
            $createdBy = (string) ($row['created_by_name'] ?? '');

            return [
                'text' => 'Voici la dernière dépense enregistrée.',
                'blocks' => $includeWidgets ? [[
                    'type' => 'stats',
                    'title' => 'Dernière dépense',
                    'items' => [
                        ['label' => 'Date', 'value' => $date !== '' ? $date : '-'],
                        ['label' => 'Description', 'value' => $description !== '' ? $description : '-'],
                        ['label' => 'Montant', 'value' => '$' . number_format($amount, 2)],
                        ['label' => 'Référence', 'value' => $reference !== '' ? $reference : '-'],
                        ['label' => 'Créée par', 'value' => $createdBy !== '' ? $createdBy : '-'],
                    ],
                ]] : [],
                'tool_trace' => [[
                    'name' => 'transactions.latest_expense',
                    'status' => 'success',
                    'input' => $args,
                    'output' => [
                        'found' => true,
                        'transaction_date' => $date,
                        'description' => $description,
                        'amount' => $amount,
                        'reference' => $reference,
                    ],
                ]],
            ];
        }

        if ($toolName === 'transactions.latest_income') {
            $rows = $this->transactionModel->getByCompanyPaginated($companyId, ['type' => 'income'], 1, 1, 'transaction_date', 'desc');
            $row = is_array($rows['rows'] ?? null) && isset($rows['rows'][0]) && is_array($rows['rows'][0]) ? $rows['rows'][0] : null;
            if (!is_array($row)) {
                return [
                    'text' => 'Je ne vois aucun revenu enregistré pour le moment.',
                    'blocks' => [],
                    'tool_trace' => [[
                        'name' => 'transactions.latest_income',
                        'status' => 'success',
                        'input' => $args,
                        'output' => ['found' => false],
                    ]],
                ];
            }

            $amount = (float) max((float) ($row['debit_total'] ?? 0), (float) ($row['credit_total'] ?? 0));
            $date = (string) ($row['transaction_date'] ?? '');
            $description = (string) ($row['description'] ?? '-');
            $reference = (string) ($row['reference'] ?? '');
            $createdBy = (string) ($row['created_by_name'] ?? '');

            return [
                'text' => 'Voici le dernier revenu enregistré.',
                'blocks' => $includeWidgets ? [[
                    'type' => 'stats',
                    'title' => 'Dernier revenu',
                    'items' => [
                        ['label' => 'Date', 'value' => $date !== '' ? $date : '-'],
                        ['label' => 'Description', 'value' => $description !== '' ? $description : '-'],
                        ['label' => 'Montant', 'value' => '$' . number_format($amount, 2)],
                        ['label' => 'Référence', 'value' => $reference !== '' ? $reference : '-'],
                        ['label' => 'Créé par', 'value' => $createdBy !== '' ? $createdBy : '-'],
                    ],
                ]] : [],
                'tool_trace' => [[
                    'name' => 'transactions.latest_income',
                    'status' => 'success',
                    'input' => $args,
                    'output' => [
                        'found' => true,
                        'transaction_date' => $date,
                        'description' => $description,
                        'amount' => $amount,
                        'reference' => $reference,
                    ],
                ]],
            ];
        }

        if ($toolName === 'transactions.summary') {
            $fromDate = trim((string) ($args['from_date'] ?? ''));
            $toDate = trim((string) ($args['to_date'] ?? ''));
            $filters = [];
            if ($fromDate !== '') {
                $filters['from_date'] = $fromDate;
            }
            if ($toDate !== '') {
                $filters['to_date'] = $toDate;
            }

            $incomeRows = $this->transactionModel->getByCompanyPaginated($companyId, array_merge($filters, ['type' => 'income']), 1, 100, 'transaction_date', 'desc');
            $expenseRows = $this->transactionModel->getByCompanyPaginated($companyId, array_merge($filters, ['type' => 'expense']), 1, 100, 'transaction_date', 'desc');
            $income = 0.0;
            foreach ($incomeRows['rows'] ?? [] as $row) {
                $income += (float) max((float) ($row['debit_total'] ?? 0), (float) ($row['credit_total'] ?? 0));
            }
            $expenses = 0.0;
            foreach ($expenseRows['rows'] ?? [] as $row) {
                $expenses += (float) max((float) ($row['debit_total'] ?? 0), (float) ($row['credit_total'] ?? 0));
            }
            $net = $income - $expenses;

            return [
                'text' => sprintf('Résumé: revenus %s, dépenses %s, net %s.', '$' . number_format($income, 2), '$' . number_format($expenses, 2), '$' . number_format($net, 2)),
                'blocks' => $includeWidgets ? [[
                    'type' => 'stats',
                    'title' => 'Résumé revenus/dépenses',
                    'items' => [
                        ['label' => 'Revenus', 'value' => '$' . number_format($income, 2)],
                        ['label' => 'Dépenses', 'value' => '$' . number_format($expenses, 2)],
                        ['label' => 'Net', 'value' => '$' . number_format($net, 2)],
                    ],
                ]] : [],
                'tool_trace' => [[
                    'name' => 'transactions.summary',
                    'status' => 'success',
                    'input' => $filters,
                    'output' => [
                        'income' => round($income, 2),
                        'expenses' => round($expenses, 2),
                        'net' => round($net, 2),
                    ],
                ]],
            ];
        }

        if ($toolName === 'transactions.update') {
            if (!$confirm) {
                return [
                    'text' => 'Je peux mettre à jour cette transaction, mais je dois d’abord obtenir votre confirmation explicite.',
                    'blocks' => $includeWidgets ? [[
                        'type' => 'actions',
                        'title' => 'Confirmation',
                        'actions' => [[
                            'label' => 'Confirmer mise à jour',
                            'tool' => 'transactions.update',
                            'confirm' => true,
                            'tool_args' => $args,
                        ]],
                    ]] : [],
                    'tool_trace' => [[
                        'name' => 'transactions.update',
                        'status' => 'confirmation_required',
                        'input' => $args,
                    ]],
                ];
            }

            $transactionId = (int) ($args['transaction_id'] ?? 0);
            if ($transactionId <= 0) {
                return [
                    'text' => 'transaction_id invalide.',
                    'blocks' => [],
                    'tool_trace' => [[
                        'name' => 'transactions.update',
                        'status' => 'error',
                        'input' => $args,
                        'output' => ['error' => 'invalid_transaction_id'],
                    ]],
                ];
            }

            $payload = [];
            foreach (['description', 'status', 'transaction_date'] as $key) {
                if (isset($args[$key]) && trim((string) $args[$key]) !== '') {
                    $payload[$key] = (string) $args[$key];
                }
            }
            if (isset($args['amount']) && (float) $args['amount'] > 0) {
                $payload['amount'] = (float) $args['amount'];
            }

            $ok = $this->transactionModel->updateManual($companyId, $transactionId, $payload);
            $updated = $this->transactionModel->findByIdForCompany($companyId, $transactionId);

            return [
                'text' => $ok ? 'Transaction mise à jour.' : 'Échec de mise à jour de la transaction.',
                'blocks' => $includeWidgets && is_array($updated) ? [[
                    'type' => 'stats',
                    'title' => 'Transaction',
                    'items' => [
                        ['label' => 'ID', 'value' => (string) $transactionId],
                        ['label' => 'Date', 'value' => (string) ($updated['transaction_date'] ?? '-')],
                        ['label' => 'Description', 'value' => (string) ($updated['description'] ?? '-')],
                        ['label' => 'Type', 'value' => (string) ($updated['type'] ?? '-')],
                        ['label' => 'Statut', 'value' => (string) ($updated['status'] ?? '-')],
                    ],
                ]] : [],
                'tool_trace' => [[
                    'name' => 'transactions.update',
                    'status' => $ok ? 'success' : 'error',
                    'input' => $args,
                    'output' => ['updated' => $ok, 'transaction_id' => $transactionId],
                ]],
            ];
        }

        if ($toolName === 'transactions.delete') {
            if (!$confirm) {
                return [
                    'text' => 'Je peux supprimer cette transaction, mais je dois d’abord obtenir votre confirmation explicite.',
                    'blocks' => $includeWidgets ? [[
                        'type' => 'actions',
                        'title' => 'Confirmation',
                        'actions' => [[
                            'label' => 'Confirmer suppression',
                            'tool' => 'transactions.delete',
                            'confirm' => true,
                            'tool_args' => $args,
                        ]],
                    ]] : [],
                    'tool_trace' => [[
                        'name' => 'transactions.delete',
                        'status' => 'confirmation_required',
                        'input' => $args,
                    ]],
                ];
            }

            $transactionId = (int) ($args['transaction_id'] ?? 0);
            if ($transactionId <= 0) {
                return [
                    'text' => 'transaction_id invalide.',
                    'blocks' => [],
                    'tool_trace' => [[
                        'name' => 'transactions.delete',
                        'status' => 'error',
                        'input' => $args,
                        'output' => ['error' => 'invalid_transaction_id'],
                    ]],
                ];
            }

            $ok = $this->transactionModel->deleteForCompany($companyId, $transactionId);
            return [
                'text' => $ok ? 'Transaction supprimée.' : 'Échec de suppression de la transaction.',
                'blocks' => [],
                'tool_trace' => [[
                    'name' => 'transactions.delete',
                    'status' => $ok ? 'success' : 'error',
                    'input' => $args,
                    'output' => ['deleted' => $ok, 'transaction_id' => $transactionId],
                ]],
            ];
        }

        if ($toolName === 'transactions.create') {
            if (!$confirm) {
                return [
                    'text' => 'Je peux créer cette transaction, mais je dois d’abord obtenir votre confirmation explicite.',
                    'blocks' => $includeWidgets ? [[
                        'type' => 'actions',
                        'title' => 'Confirmation',
                        'actions' => [[
                            'label' => 'Confirmer creation',
                            'tool' => 'transactions.create',
                            'confirm' => true,
                            'tool_args' => $args,
                        ]],
                    ]] : [],
                    'tool_trace' => [[
                        'name' => 'transactions.create',
                        'status' => 'confirmation_required',
                        'input' => $args,
                    ]],
                ];
            }

            $amount = round((float) ($args['amount'] ?? 0), 2);
            $type = (string) ($args['type'] ?? 'income');
            $description = trim((string) ($args['description'] ?? 'Transaction creee via IA'));
            if ($amount <= 0 || !in_array($type, ['income', 'expense', 'transfer', 'journal'], true)) {
                return [
                    'text' => 'Impossible de creer la transaction: montant/type invalides.',
                    'blocks' => [['type' => 'text', 'text' => 'Montant > 0 et type valide requis.']],
                    'tool_trace' => [[
                        'name' => 'transactions.create',
                        'status' => 'error',
                        'input' => $args,
                    ]],
                ];
            }

            $transactionId = $this->transactionModel->createManual($companyId, $userId, [
                'description' => $description,
                'type' => $type,
                'status' => (string) ($args['status'] ?? 'posted'),
                'transaction_date' => (string) ($args['transaction_date'] ?? date('Y-m-d')),
                'amount' => $amount,
            ]);

            $created = $this->transactionModel->findByIdForCompany($companyId, $transactionId);
            $reference = (string) ($created['reference'] ?? '');
            return [
                'text' => 'Transaction creee avec succes.',
                'blocks' => $includeWidgets ? [
                    [
                        'type' => 'stats',
                        'title' => 'Transaction validee',
                        'items' => [
                            ['label' => 'ID', 'value' => (string) $transactionId],
                            ['label' => 'Reference', 'value' => $reference !== '' ? $reference : '-'],
                            ['label' => 'Montant', 'value' => '$' . number_format($amount, 2)],
                            ['label' => 'Type', 'value' => $type],
                        ],
                    ],
                    [
                        'type' => 'actions',
                        'title' => 'Actions suivantes',
                        'actions' => [
                            ['label' => 'Voir transactions', 'href' => '/transactions?view=' . $transactionId],
                            ['label' => 'Afficher dashboard', 'href' => '/dashboard'],
                        ],
                    ],
                ] : [],
                'tool_trace' => [[
                    'name' => 'transactions.create',
                    'status' => 'success',
                    'input' => $args,
                    'output' => ['transaction_id' => $transactionId, 'reference' => $reference],
                ]],
            ];
        }

        if ($toolName === 'stock.product.create') {
            if (!$confirm) {
                return [
                    'text' => 'Je peux créer ce produit, mais je dois d’abord avoir votre confirmation.',
                    'blocks' => $includeWidgets ? [[
                        'type' => 'actions',
                        'title' => 'Confirmation',
                        'actions' => [[
                            'label' => 'Confirmer creation produit',
                            'tool' => 'stock.product.create',
                            'confirm' => true,
                            'tool_args' => $args,
                        ]],
                    ]] : [],
                    'tool_trace' => [[
                        'name' => 'stock.product.create',
                        'status' => 'confirmation_required',
                        'input' => $args,
                    ]],
                ];
            }

            $name = trim((string) ($args['name'] ?? 'Produit IA'));
            $quantity = round((float) ($args['quantity'] ?? 0), 2);
            $purchase = round((float) ($args['purchase_price'] ?? 0), 2);
            $sale = round((float) ($args['sale_price'] ?? 0), 2);
            if ($name === '') {
                return [
                    'text' => 'Nom produit obligatoire.',
                    'blocks' => [['type' => 'text', 'text' => 'Precisez le nom du produit.']],
                    'tool_trace' => [[
                        'name' => 'stock.product.create',
                        'status' => 'error',
                        'input' => $args,
                    ]],
                ];
            }

            $productId = $this->productModel->createFromPayload($companyId, $userId, [
                'name' => $name,
                'quantity' => $quantity,
                'purchase_price' => $purchase,
                'sale_price' => $sale,
                'unit' => (string) ($args['unit'] ?? 'unite'),
                'min_stock' => (float) ($args['min_stock'] ?? 0),
            ]);
            $product = $this->productModel->findByIdForCompany($companyId, $productId);
            return [
                'text' => 'Produit cree en stock.',
                'blocks' => $includeWidgets ? [[
                    'type' => 'stats',
                    'title' => 'Produit cree',
                    'items' => [
                        ['label' => 'Produit', 'value' => (string) ($product['name'] ?? $name)],
                        ['label' => 'SKU', 'value' => (string) ($product['sku'] ?? '-')],
                        ['label' => 'Stock', 'value' => number_format((float) ($product['quantity'] ?? $quantity), 2)],
                    ],
                ]] : [],
                'tool_trace' => [[
                    'name' => 'stock.product.create',
                    'status' => 'success',
                    'input' => $args,
                    'output' => ['product_id' => $productId],
                ]],
            ];
        }

        if ($toolName === 'stock.adjust') {
            if (!$confirm) {
                return [
                    'text' => 'Je suis prêt à ajuster le stock, mais j’ai besoin de votre confirmation explicite.',
                    'blocks' => $includeWidgets ? [[
                        'type' => 'actions',
                        'title' => 'Confirmation',
                        'actions' => [[
                            'label' => 'Confirmer ajustement',
                            'tool' => 'stock.adjust',
                            'confirm' => true,
                            'tool_args' => $args,
                        ]],
                    ]] : [],
                    'tool_trace' => [[
                        'name' => 'stock.adjust',
                        'status' => 'confirmation_required',
                        'input' => $args,
                    ]],
                ];
            }

            $productId = (int) ($args['product_id'] ?? 0);
            $movementType = (string) ($args['movement_type'] ?? 'in');
            $quantity = round((float) ($args['quantity'] ?? 0), 2);
            if ($productId <= 0 || $quantity <= 0) {
                return [
                    'text' => 'Parametres invalides pour ajuster le stock.',
                    'blocks' => [['type' => 'text', 'text' => 'product_id et quantite > 0 requis.']],
                    'tool_trace' => [[
                        'name' => 'stock.adjust',
                        'status' => 'error',
                        'input' => $args,
                        'output' => ['error' => 'invalid_params'],
                    ]],
                ];
            }

            $this->productModel->adjustStock($companyId, $productId, $userId, [
                'movement_type' => $movementType,
                'quantity' => $quantity,
                'reason' => (string) ($args['reason'] ?? 'Ajustement via agent IA'),
                'reference' => 'IA-ADJUST',
            ]);
            $product = $this->productModel->findByIdForCompany($companyId, $productId);

            return [
                'text' => 'Stock ajuste avec succes.',
                'blocks' => $includeWidgets ? [[
                    'type' => 'stats',
                    'title' => 'Nouveau niveau de stock',
                    'items' => [
                        ['label' => 'Produit', 'value' => (string) ($product['name'] ?? '')],
                        ['label' => 'SKU', 'value' => (string) ($product['sku'] ?? '-')],
                        ['label' => 'Stock', 'value' => number_format((float) ($product['quantity'] ?? 0), 2)],
                    ],
                ]] : [],
                'tool_trace' => [[
                    'name' => 'stock.adjust',
                    'status' => 'success',
                    'input' => $args,
                    'output' => [
                        'product_id' => $productId,
                        'new_quantity' => (float) ($product['quantity'] ?? 0),
                    ],
                ]],
            ];
        }

        if ($toolName === 'stock.summary') {
            $summary = $this->productModel->getSummary($companyId);
            return [
                'text' => sprintf(
                    'Stock: %d produits, valeur %s, low stock %d, lots expirés %d.',
                    (int) ($summary['product_count'] ?? 0),
                    '$' . number_format((float) ($summary['stock_value'] ?? 0), 2),
                    (int) ($summary['low_stock_count'] ?? 0),
                    (int) ($summary['expired_lot_count'] ?? 0)
                ),
                'blocks' => $includeWidgets ? [[
                    'type' => 'stats',
                    'title' => 'Résumé stock',
                    'items' => [
                        ['label' => 'Produits', 'value' => (string) (int) ($summary['product_count'] ?? 0)],
                        ['label' => 'Valeur', 'value' => '$' . number_format((float) ($summary['stock_value'] ?? 0), 2)],
                        ['label' => 'Low stock', 'value' => (string) (int) ($summary['low_stock_count'] ?? 0)],
                        ['label' => 'Lots expirés', 'value' => (string) (int) ($summary['expired_lot_count'] ?? 0)],
                    ],
                ]] : [],
                'tool_trace' => [[
                    'name' => 'stock.summary',
                    'status' => 'success',
                    'input' => $args,
                    'output' => $summary,
                ]],
            ];
        }

        if ($toolName === 'stock.low') {
            $state = trim((string) ($args['stock_state'] ?? 'low'));
            $limit = max(1, min(20, (int) ($args['limit'] ?? 10)));
            $filters = ['stock_state' => in_array($state, ['low', 'out'], true) ? $state : 'low'];
            $products = $this->productModel->getByCompany($companyId, $filters);
            $products = array_slice($products, 0, $limit);
            $items = [];
            foreach ($products as $p) {
                if (!is_array($p)) {
                    continue;
                }
                $items[] = [
                    'label' => (string) ($p['name'] ?? '-') . ' (stock ' . number_format((float) ($p['quantity'] ?? 0), 2) . ')',
                    'value' => 'min ' . number_format((float) ($p['min_stock'] ?? 0), 2),
                ];
            }
            return [
                'text' => $items === [] ? 'Aucun produit en stock bas pour le moment.' : 'Voici les produits en stock bas.',
                'blocks' => $includeWidgets ? [[
                    'type' => 'list',
                    'title' => 'Stock bas',
                    'items' => $items,
                ]] : [],
                'tool_trace' => [[
                    'name' => 'stock.low',
                    'status' => 'success',
                    'input' => ['stock_state' => $filters['stock_state'], 'limit' => $limit],
                    'output' => ['count' => count($items)],
                ]],
            ];
        }

        if ($toolName === 'stock.expiring') {
            $expirationDate = trim((string) ($args['expiration_date'] ?? ''));
            $limit = max(1, min(20, (int) ($args['limit'] ?? 10)));
            if ($expirationDate === '') {
                return [
                    'text' => 'expiration_date requis (YYYY-MM-DD).',
                    'blocks' => [],
                    'tool_trace' => [[
                        'name' => 'stock.expiring',
                        'status' => 'error',
                        'input' => $args,
                        'output' => ['error' => 'missing_expiration_date'],
                    ]],
                ];
            }
            $products = $this->productModel->getByCompany($companyId, ['expiration_date' => $expirationDate]);
            $products = array_slice($products, 0, $limit);
            $items = [];
            foreach ($products as $p) {
                if (!is_array($p)) {
                    continue;
                }
                $exp = (string) ($p['expiration_date'] ?? '');
                $items[] = [
                    'label' => (string) ($p['name'] ?? '-') . ($exp !== '' ? ' (exp ' . $exp . ')' : ''),
                    'value' => 'stock ' . number_format((float) ($p['quantity'] ?? 0), 2),
                ];
            }
            return [
                'text' => $items === [] ? 'Aucun produit/lot expirant sur cette période.' : 'Voici les produits/lots qui expirent.',
                'blocks' => $includeWidgets ? [[
                    'type' => 'list',
                    'title' => 'Expirations',
                    'items' => $items,
                ]] : [],
                'tool_trace' => [[
                    'name' => 'stock.expiring',
                    'status' => 'success',
                    'input' => ['expiration_date' => $expirationDate, 'limit' => $limit],
                    'output' => ['count' => count($items)],
                ]],
            ];
        }

        if ($toolName === 'invoices.register_payment') {
            if (!$confirm) {
                return [
                    'text' => 'Je peux enregistrer ce paiement facture, mais je dois d’abord obtenir votre confirmation.',
                    'blocks' => $includeWidgets ? [[
                        'type' => 'actions',
                        'title' => 'Confirmation',
                        'actions' => [[
                            'label' => 'Confirmer paiement',
                            'tool' => 'invoices.register_payment',
                            'confirm' => true,
                            'tool_args' => $args,
                        ]],
                    ]] : [],
                    'tool_trace' => [[
                        'name' => 'invoices.register_payment',
                        'status' => 'confirmation_required',
                        'input' => $args,
                    ]],
                ];
            }

            $invoiceId = (int) ($args['invoice_id'] ?? 0);
            $amount = round((float) ($args['amount'] ?? 0), 2);
            if ($invoiceId <= 0 || $amount <= 0) {
                return [
                    'text' => 'invoice_id et amount sont obligatoires.',
                    'blocks' => [['type' => 'text', 'text' => 'Fournissez un ID facture valide et un montant > 0.']],
                    'tool_trace' => [[
                        'name' => 'invoices.register_payment',
                        'status' => 'error',
                        'input' => $args,
                    ]],
                ];
            }

            try {
                (new \App\Models\Transaction())->createInvoicePaymentForInvoice(
                    $companyId,
                    $userId,
                    $invoiceId,
                    $amount,
                    date('Y-m-d')
                );
            } catch (\Throwable $exception) {
                return [
                    'text' => 'Paiement non applique (facture/statut/montant invalide).',
                    'blocks' => [['type' => 'text', 'text' => 'Verifiez la facture et son statut.']],
                    'tool_trace' => [[
                        'name' => 'invoices.register_payment',
                        'status' => 'error',
                        'input' => $args,
                    ]],
                ];
            }

            return [
                'text' => 'Paiement facture enregistre.',
                'blocks' => $includeWidgets ? [[
                    'type' => 'actions',
                    'title' => 'Actions',
                    'actions' => [
                        ['label' => 'Voir facture', 'href' => '/invoices?view=' . $invoiceId],
                        ['label' => 'Voir toutes les factures', 'href' => '/invoices'],
                    ],
                ]] : [],
                'tool_trace' => [[
                    'name' => 'invoices.register_payment',
                    'status' => 'success',
                    'input' => $args,
                ]],
            ];
        }

        if ($toolName === 'notes.create') {
            if (!$confirm) {
                return [
                    'text' => 'Je peux enregistrer cette note dans votre compte, mais je dois d’abord avoir votre confirmation.',
                    'blocks' => $includeWidgets ? [[
                        'type' => 'actions',
                        'title' => 'Confirmation',
                        'actions' => [[
                            'label' => 'Confirmer enregistrement note',
                            'tool' => 'notes.create',
                            'confirm' => true,
                            'tool_args' => $args,
                        ]],
                    ]] : [],
                    'tool_trace' => [[
                        'name' => 'notes.create',
                        'status' => 'confirmation_required',
                        'input' => $args,
                    ]],
                ];
            }

            $title = trim((string) ($args['title'] ?? ''));
            $content = trim((string) ($args['content'] ?? ''));
            if ($content === '') {
                return [
                    'text' => 'Contenu de note obligatoire.',
                    'blocks' => [['type' => 'text', 'text' => 'Fournissez content (et optionnellement title).']],
                    'tool_trace' => [[
                        'name' => 'notes.create',
                        'status' => 'error',
                        'input' => $args,
                    ]],
                ];
            }

            $noteId = $this->noteModel->create($companyId, $userId, $title, $content, 'ai');
            return [
                'text' => 'Note enregistree.',
                'blocks' => $includeWidgets ? [[
                    'type' => 'stats',
                    'title' => 'Note',
                    'items' => [
                        ['label' => 'ID', 'value' => (string) $noteId],
                        ['label' => 'Titre', 'value' => $title !== '' ? $title : '(sans titre)'],
                    ],
                ]] : [],
                'tool_trace' => [[
                    'name' => 'notes.create',
                    'status' => 'success',
                    'input' => $args,
                    'output' => ['note_id' => $noteId],
                ]],
            ];
        }

        if ($toolName === 'notes.list') {
            $limit = (int) ($args['limit'] ?? 10);
            $rows = $this->noteModel->listForUser($companyId, $userId, $limit);
            $items = [];
            foreach ($rows as $row) {
                $title = trim((string) ($row['title'] ?? ''));
                $content = trim((string) ($row['content'] ?? ''));
                $label = $title !== '' ? $title : substr($content, 0, 42);
                $items[] = [
                    'label' => $label !== '' ? $label : 'Note',
                    'value' => (string) ($row['created_at'] ?? ''),
                ];
            }

            return [
                'text' => $items === [] ? 'Aucune note enregistree pour le moment.' : 'Voici vos dernieres notes.',
                'blocks' => $includeWidgets ? [[
                    'type' => 'list',
                    'title' => 'Notes',
                    'items' => $items,
                ]] : [],
                'tool_trace' => [[
                    'name' => 'notes.list',
                    'status' => 'success',
                    'input' => $args,
                    'output' => ['count' => count($items)],
                ]],
            ];
        }

        if ($toolName === 'clients.search') {
            $query = trim((string) ($args['query'] ?? ''));
            $limit = max(1, min(12, (int) ($args['limit'] ?? 6)));
            $onlyDebtors = (bool) ($args['only_debtors'] ?? false);
            if ($query === '') {
                return [
                    'text' => 'query requis.',
                    'blocks' => [],
                    'tool_trace' => [[
                        'name' => 'clients.search',
                        'status' => 'error',
                        'input' => $args,
                        'output' => ['error' => 'missing_query'],
                    ]],
                ];
            }

            $matches = $this->invoiceModel->searchClientsForAutocomplete($companyId, $query, $limit, $onlyDebtors);
            $items = [];
            foreach ($matches as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $items[] = [
                    'label' => (string) ($row['customer_name'] ?? 'Client'),
                    'value' => (string) ($row['customer_phone'] ?? ''),
                    'meta' => (string) ($row['status'] ?? ''),
                ];
            }

            return [
                'text' => $items === [] ? 'Aucun client trouvé.' : 'Voici les clients correspondants.',
                'blocks' => $includeWidgets ? [[
                    'type' => 'list',
                    'title' => 'Clients',
                    'items' => $items,
                ]] : [],
                'tool_trace' => [[
                    'name' => 'clients.search',
                    'status' => 'success',
                    'input' => ['query' => $query, 'limit' => $limit, 'only_debtors' => $onlyDebtors],
                    'output' => ['count' => count($items)],
                ]],
            ];
        }

        return [
            'text' => 'Tool inconnu. Utilisez une action disponible.',
            'blocks' => [['type' => 'text', 'text' => 'Aucun tool correspondant.']],
            'tool_trace' => [[
                'name' => $toolName,
                'status' => 'error',
                'input' => $args,
            ]],
        ];
    }

    private function shouldIncludeWidgets(string $messageLower, string $toolName): bool
    {
        if ($toolName !== '') {
            return true;
        }

        $visualKeywords = [
            'graphique',
            'graphe',
            'widget',
            'tableau',
            'courbe',
            'diagramme',
            'affiche',
            'montre',
            'visualise',
        ];
        foreach ($visualKeywords as $keyword) {
            if (strpos($messageLower, $keyword) !== false) {
                return true;
            }
        }
        return false;
    }

    private function buildMemorySummary(int $companyId, int $userId, int $conversationId): string
    {
        $messages = $this->conversationModel->getMessages($companyId, $userId, $conversationId, 16);
        if ($messages === []) {
            return '';
        }

        $parts = [];
        foreach ($messages as $row) {
            $role = (string) ($row['role'] ?? 'assistant');
            $content = json_decode((string) ($row['content_json'] ?? ''), true);
            $text = trim((string) ($content['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $parts[] = ($role === 'user' ? 'U' : 'A') . ': ' . $text;
        }
        $summary = implode(' | ', array_slice($parts, -8));
        return substr($summary, 0, (int) (\Config::AI_MAX_MEMORY_SUMMARY ?? 500));
    }

    private function extractAmount(string $message): float
    {
        if (preg_match('/([0-9]+(?:[\\.,][0-9]{1,2})?)/', $message, $matches) === 1) {
            return (float) str_replace(',', '.', $matches[1]);
        }
        return 0.0;
    }

    private function rewriteTextWithGemini(int $companyId, string $fallbackText, string $userMessage, string $memorySummary, string $userDisplayName): string
    {
        $fallbackText = $this->normalizeProfessionalTone($fallbackText);
        if ($fallbackText === '') {
            return '';
        }
        $fallbackText = $this->injectUserName($fallbackText, $userDisplayName);

        $system = $this->getPrompt($companyId, 'accountant_agent', (string) (\Config::AI_SYSTEM_PROMPTS['accountant_agent'] ?? ''));
        $ux = $this->getPrompt($companyId, 'assistant_ux', (string) (\Config::AI_SYSTEM_PROMPTS['assistant_ux'] ?? ''));
        $protocol = $this->getPrompt($companyId, 'mcp_protocol', (string) (\Config::AI_SYSTEM_PROMPTS['mcp_protocol'] ?? ''));
        $knowledgeMap = $this->aiResourceModel->getContentMapByType($companyId, 'knowledge');
        $knowledgeContext = '';
        foreach ($knowledgeMap as $key => $content) {
            $trimmed = trim((string) $content);
            if ($trimmed === '') {
                continue;
            }
            $knowledgeContext .= '[' . $key . "]\n" . substr($trimmed, 0, 2500) . "\n\n";
        }

        $responseStyle = $this->resolveResponseStyle($userMessage);
        $styleInstruction = $responseStyle === 'detailed'
            ? "Donne une reponse detaillee en 4 a 7 phrases, pedagogique et actionnable."
            : "Donne une reponse concise en 1 a 3 phrases, claire et directe.";

        $prompt = "Contexte memoire: " . $memorySummary . "\n"
            . "Connaissances: " . $knowledgeContext . "\n"
            . "Nom utilisateur courant: " . ($userDisplayName !== '' ? $userDisplayName : 'Utilisateur') . "\n"
            . "Message utilisateur: " . $userMessage . "\n"
            . "Reponse interne: " . $fallbackText . "\n"
            . "Reformule en francais naturel, professionnel, pragmatique, rigoureux et ferme. "
            . "Tu dois parler comme un humain, rester strictement sur la finance, etre pedagogique si necessaire, "
            . "ne pas inventer de donnees ni changer les chiffres. "
            . $styleInstruction;

        $generated = $this->geminiProvider->generateText($system . "\n" . $ux . "\n" . $protocol, $prompt);
        if ($generated === null || trim($generated) === '') {
            $lastError = $this->geminiProvider->getLastError();
            $httpCode = (int) ($lastError['http_code'] ?? 0);
            $reason = $httpCode > 0 ? 'HTTP ' . $httpCode : 'indisponible';
            $this->lastAssistantWarning = [
                'code' => 'model_unavailable',
                'level' => 'warning',
                'message' => 'Le modele IA est inaccessible pour le moment. Reponse de secours activee.',
                'provider' => 'gemini',
                'reason' => $reason,
            ];
            return $fallbackText;
        }

        return $this->injectUserName($this->normalizeProfessionalTone($generated), $userDisplayName);
    }

    private function getPrompt(int $companyId, string $key, string $fallback = ''): string
    {
        $this->aiResourceModel->ensureDefaultsForCompany($companyId);
        return $this->aiResourceModel->getContent($companyId, 'prompt', $key, $fallback);
    }

    private function normalizeProfessionalTone(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }

        $text = preg_replace('/\s+/', ' ', $text) ?? $text;
        $text = str_replace(['!!', '???', '😊', '🙂', '😉', '😄'], ['.', '?', '', '', '', ''], $text);
        $text = trim($text);

        if ($text !== '' && !preg_match('/[.!?]$/', $text)) {
            $text .= '.';
        }

        return $text;
    }

    private function buildUserDisplayName(?array $user): string
    {
        if (!is_array($user)) {
            return '';
        }

        $firstName = trim((string) ($user['first_name'] ?? ''));
        $lastName = trim((string) ($user['last_name'] ?? ''));
        $fullName = trim($firstName . ' ' . $lastName);
        if ($fullName !== '') {
            return $fullName;
        }
        return trim((string) ($user['matricule'] ?? $user['email'] ?? ''));
    }

    private function resolveResponseStyle(string $userMessage): string
    {
        $normalized = strtolower(trim($userMessage));
        if ($normalized === '') {
            return 'concise';
        }

        $detailedHints = [
            'pourquoi',
            'comment',
            'explique',
            'detail',
            'détail',
            'etape',
            'étape',
            'apprendre',
            'guide',
            'former',
        ];
        foreach ($detailedHints as $hint) {
            if (strpos($normalized, $hint) !== false) {
                return 'detailed';
            }
        }

        $wordCount = count(array_filter(preg_split('/\s+/', $normalized) ?: []));
        if ($wordCount >= 18) {
            return 'detailed';
        }
        return 'concise';
    }

    private function isOffTopicMessage(string $messageLower): bool
    {
        $normalized = trim($messageLower);
        if ($normalized === '') {
            return false;
        }

        $financeHints = [
            'finance',
            'compta',
            'compta',
            'tva',
            'facture',
            'invoice',
            'transaction',
            'stock',
            'bon de commande',
            'achat',
            'vente',
            'depense',
            'dépense',
            'revenu',
            'tresorerie',
            'trésorerie',
            'fiscal',
            'impot',
            'impôt',
            'taxe',
            'dashboard',
            'rapport',
            'bilan',
        ];
        foreach ($financeHints as $hint) {
            if (strpos($normalized, $hint) !== false) {
                return false;
            }
        }

        $allowedSmallTalk = ['bonjour', 'bonsoir', 'salut', 'hello', 'merci', 'ok', 'oui', 'non'];
        foreach ($allowedSmallTalk as $word) {
            if ($normalized === $word) {
                return false;
            }
        }

        return true;
    }

    private function buildFinanceBoundaryMessage(string $userDisplayName): string
    {
        $prefix = $userDisplayName !== '' ? 'Monsieur/Madame ' . $userDisplayName . ', ' : '';
        return $prefix . "je suis votre agent financier. Je traite uniquement les sujets de finance, comptabilite, fiscalite, facturation, transactions et stock. Posez votre question sur l'un de ces domaines et je vous guide pas a pas.";
    }

    private function buildDefaultAssistantMessage(string $userDisplayName): string
    {
        $prefix = $userDisplayName !== '' ? 'Monsieur/Madame ' . $userDisplayName . ', ' : '';
        return $prefix . "je vous ecoute. Dites-moi votre besoin financier (comptabilite, TVA, factures, transactions, stock) et je vous repondrai clairement avec un niveau de detail adapte.";
    }

    private function injectUserName(string $text, string $userDisplayName): string
    {
        if ($userDisplayName === '') {
            return $text;
        }

        if (stripos($text, $userDisplayName) !== false) {
            return $text;
        }

        return 'Cher/Chère ' . $userDisplayName . ', ' . lcfirst($text);
    }
}
