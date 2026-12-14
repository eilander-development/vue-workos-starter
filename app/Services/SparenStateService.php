<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\Budget;
use App\Models\BudgetMonthValue;
use App\Models\Category;
use App\Models\EnableBankingSession;
use App\Models\Forecast;
use App\Models\ImportRule;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Support\TransactionAllocations;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class SparenStateService
{
    public const MONTHS = [
        'jan' => 'Januari',
        'feb' => 'Februari',
        'mrt' => 'Maart',
        'apr' => 'April',
        'mei' => 'Mei',
        'jun' => 'Juni',
        'jul' => 'Juli',
        'aug' => 'Augustus',
        'sep' => 'September',
        'okt' => 'Oktober',
        'nov' => 'November',
        'dec' => 'December',
    ];

    public function __construct(
        protected ReportingPeriod $reportingPeriod,
        protected EnableBankingSessionStore $sessions,
        protected CheckingBalanceSnapshotService $snapshots,
        protected HistoricalSavingsGoalOverrides $savingsGoalOverrides,
    ) {}

    private ?bool $savingsGoalKeyColumnExists = null;

    private ?bool $transactionAllocationsColumnExists = null;

    private ?bool $importRuleAllocationsColumnExists = null;

    private ?bool $bankPayloadColumnExists = null;

    /** Historical evidence for a post, independent of the selected forecast year. */
    public function budgetItemRhythm(string $itemId): array
    {
        $budget = Budget::query()->where('key', $itemId)->firstOrFail();
        $current = $this->reportingPeriod->defaultSparenMonth();
        $anchor = CarbonImmutable::create($current['year'], array_search($current['monthId'], ReportingPeriod::SPAREN_MONTH_IDS, true) + 1, 1);
        $projection = new BudgetProjection;
        $today = CarbonImmutable::now('Europe/Amsterdam')->toDateString();
        $months = [];
        for ($offset = 11; $offset >= 0; $offset--) {
            $month = $anchor->subMonths($offset);
            $monthId = ReportingPeriod::SPAREN_MONTH_IDS[$month->month - 1];
            [$start, $end] = $this->reportingPeriod->periodForSparenMonth($monthId, $month->year);
            $resolved = $projection->resolve($budget, $month->format('Y-m'));
            $months[] = [
                'month' => $month->format('Y-m'), 'monthId' => $monthId, 'year' => $month->year,
                'amount' => $resolved['amount'], 'sourceMonth' => $resolved['sourceMonth'],
                'periodStart' => $start->toDateString(), 'periodEnd' => $end->toDateString(),
                'through' => min($today, $end->toDateString()), 'complete' => $end->toDateString() < $today,
            ];
        }

        return ['months' => $months];
    }

    public function build(?int $year = null): array
    {
        $year ??= $this->reportingPeriod->defaultSparenMonth()['year'];
        $this->savingsGoalOverrides->apply();

        $categories = Category::query()->orderBy('id')->get();
        $budgets = Budget::query()->with('category')->orderBy('sort_order')->orderBy('id')->get();
        $projection = new BudgetProjection;
        $transactions = Transaction::query()->with(['category', 'budget', 'importRule'])->orderByDesc('date')->orderByDesc('id')->get();
        $rules = ImportRule::query()->with(['category', 'budget'])->orderBy('id')->get();
        $goals = SavingsGoal::query()->orderBy('id')->get();
        $accounts = BankAccount::query()->orderByDesc('last_synced_at')->orderByDesc('id')->get();
        $checking = BankAccount::latestChecking();
        $snapshotByMonth = $this->snapshots->syncYear($year, $checking, $transactions);

        $txPayload = $transactions->map(fn (Transaction $tx) => $this->mapTransaction($tx))->values();
        $potBudgetKeys = $goals
            ->filter(fn (SavingsGoal $goal) => $goal->kind === 'pot')
            ->flatMap(fn (SavingsGoal $goal) => $goal->budgetKeys())
            ->filter()
            ->unique()
            ->all();

        $monthlyBudgets = [];
        foreach (self::MONTHS as $monthId => $monthName) {
            [$periodStart, $periodEnd] = $this->reportingPeriod->periodForSparenMonth($monthId, $year);
            $items = $budgets->map(function (Budget $budget) use ($projection, $monthId, $txPayload, $year, $potBudgetKeys) {
                $monthNumber = array_search($monthId, ReportingPeriod::SPAREN_MONTH_IDS, true) + 1;
                $resolved = $projection->resolve($budget, sprintf('%04d-%02d', $year, $monthNumber));
                $entries = collect($resolved['entries'])
                    ->filter(fn ($row) => is_array($row))
                    ->map(fn (array $row) => [
                        'id' => (string) ($row['id'] ?? uniqid('entry-', true)),
                        'description' => trim((string) ($row['description'] ?? '')),
                        'amount' => round((float) ($row['amount'] ?? 0), 2),
                    ])
                    ->filter(fn (array $row) => $row['description'] !== '' || $row['amount'] != 0.0)
                    ->values()
                    ->all();

                $estimatedFromEntries = round(collect($entries)->sum('amount'), 2);
                $estimated = $entries !== []
                    ? $estimatedFromEntries
                    : $resolved['amount'];

                $matching = $txPayload->filter(function (array $tx) use ($budget, $monthId, $year) {
                    return $this->transactionCountsTowardBudget($budget, $tx)
                        && $this->reportingPeriod->transactionInSparenMonth((string) $tx['date'], $monthId, $year);
                });
                $txPaid = round((float) $matching->sum(
                    fn (array $tx) => TransactionAllocations::amountToward(
                        $tx['allocations'] ?? [],
                        (string) $budget->key,
                        (float) $tx['amount']
                    )
                ), 2);
                $sparenType = $this->toSparenType($budget->category?->type);
                $isPotEnvelope = $sparenType === 'uitgaven' && in_array($budget->key, $potBudgetKeys, true);
                $paid = $isPotEnvelope
                    ? ($txPaid > 0 ? round((float) $estimated, 2) : 0.0)
                    : $txPaid;

                return [
                    'id' => $budget->key,
                    'name' => $budget->name,
                    'group' => $budget->category?->name ?? 'Overige Kosten',
                    'type' => $sparenType,
                    'estimated' => $estimated,
                    'actual' => $estimated,
                    'paidOrReceived' => $paid,
                    'shadowSpent' => $isPotEnvelope ? $txPaid : null,
                    'paymentCount' => $matching->count(),
                    'notes' => $budget->notes,
                    'forecastMode' => $budget->forecast_mode ?? 'auto',
                    'forecastBasis' => $budget->forecast_basis ?? 'latest',
                    'forecastMonthly' => $budget->forecast_monthly,
                    'isPaid' => $estimated > 0 && $paid >= $estimated,
                    'monthEntries' => $entries,
                ];
            })->values()->all();

            $isCurrent = $this->reportingPeriod->isCurrentSparenMonth($monthId, $year);
            $snap = $snapshotByMonth[$monthId] ?? ['balance' => null, 'captured' => false];
            $endBalance = $snap['balance'];
            $endBalanceCaptured = (bool) ($snap['captured'] ?? false);

            $monthlyBudgets[] = [
                'monthId' => $monthId,
                'monthName' => $monthName,
                'year' => $year,
                'periodStart' => $periodStart->toDateString(),
                'periodEnd' => $periodEnd->toDateString(),
                'opRekening' => $isCurrent && $checking
                    ? (float) $checking->balance
                    : (float) ($endBalanceCaptured ? $endBalance : 0),
                'endBalance' => $endBalance,
                'endBalanceCaptured' => $endBalanceCaptured,
                'items' => $items,
            ];
        }

        $defaultMonth = $this->reportingPeriod->defaultSparenMonth();
        $currentSession = $this->sessions->current();
        $latestSession = $this->sessions->latest();
        $connected = $currentSession !== null;

        return [
            'reporting' => [
                'startDayOfMonth' => $this->reportingPeriod->configuredStartDay(),
                'defaultMonthId' => $defaultMonth['monthId'],
                'defaultYear' => $defaultMonth['year'],
                'throughMonth' => $this->forecastThroughMonth(),
            ],
            'categories' => $categories->map(fn (Category $category) => [
                'id' => $category->key,
                'name' => $category->name,
                'type' => $this->toSparenType($category->type),
                'icon' => $category->icon,
                'color' => $category->color,
                'description' => $category->description,
                'isDefault' => (bool) $category->is_default,
            ])->values()->all(),
            'monthlyBudgets' => $monthlyBudgets,
            'transactions' => $txPayload->all(),
            'rules' => $rules->map(fn (ImportRule $rule) => [
                'id' => $rule->key,
                'name' => $rule->name,
                'keyword' => $rule->match_value,
                'matchField' => $rule->match_field ?: 'description',
                'targetGroup' => $rule->category?->name,
                'targetBudgetItemId' => $rule->budget?->key,
                'allocations' => $this->mapRuleAllocations($rule),
                'targetType' => $this->toSparenType($rule->category?->type),
                'isActive' => (bool) $rule->is_active,
                'matchedCount' => Transaction::query()->where('rule_id', $rule->id)->count(),
            ])->values()->all(),
            'bankAccounts' => $accounts->map(fn (BankAccount $account) => $this->mapAccount($account, $connected, $latestSession))->values()->all(),
            'savingsGoals' => $goals->map(function (SavingsGoal $goal) {
                $budgetKeys = $goal->budgetKeys();

                return [
                    'id' => $goal->key,
                    'name' => $goal->name,
                    'accountIban' => $goal->account_iban,
                    'bankName' => $goal->bank_name,
                    'targetAmount' => (float) $goal->target_amount,
                    'initialAmount' => (float) $goal->initial_amount,
                    'monthlyContribution' => (float) $goal->monthly_contribution,
                    'color' => $goal->color,
                    'iconName' => $goal->icon_name,
                    'notes' => $goal->notes,
                    'categoryBudgetItemId' => $budgetKeys[0] ?? null,
                    'categoryBudgetItemIds' => $budgetKeys,
                    'kind' => $goal->kind === 'pot' ? 'pot' : 'goal',
                ];
            })->values()->all(),
            'savingsHistory' => $this->savingsHistory($year, $txPayload, $goals),
            'enableBankingConnected' => $connected,
            'enableBankingConsent' => $latestSession?->toConsentPayload(),
        ];
    }

    public function persist(array $payload): void
    {
        // Bulk-snapshots schrijven geen data meer. Oude tabbladen mogen
        // geen collecties meer overschrijven of verwijderen.
    }

    public function persistTransactions(array $rows): void
    {
        DB::transaction(function () use ($rows) {
            foreach ($rows as $row) {
                $this->writeTransaction($row);
            }
        });
    }

    public function deleteTransaction(string $key): bool
    {
        $tx = Transaction::query()->where('key', $key)->first();
        if (! $tx) {
            return false;
        }

        $tx->delete();

        return true;
    }

    public function persistRule(array $row): void
    {
        $budget = Budget::query()->where('key', $row['targetBudgetItemId'] ?? '')->first()
            ?? Budget::query()->whereHas('category', fn ($query) => $query->where('name', $row['targetGroup'] ?? ''))->first()
            ?? Budget::query()->first();
        $category = Category::query()->where('name', $row['targetGroup'] ?? '')->first() ?? $budget?->category;

        $payload = [
            'name' => $row['name'],
            'type' => ($row['matchField'] ?? 'description') === 'counterparty' ? 'iban' : 'description',
            'match_value' => $row['keyword'],
            'match_field' => $row['matchField'] ?? 'description',
            'is_active' => (bool) ($row['isActive'] ?? true),
            'category_id' => $category?->id ?? Category::query()->value('id'),
            'budget_id' => $budget?->id,
        ];

        if ($this->hasImportRuleAllocationsColumn() && array_key_exists('allocations', $row)) {
            $payload['allocations'] = TransactionAllocations::normalize($row['allocations']) ?: null;
        }

        ImportRule::query()->updateOrCreate(
            ['key' => $row['id']],
            $payload
        );
    }

    public function deleteRule(string $key): bool
    {
        $rule = ImportRule::query()->where('key', $key)->first();
        if (! $rule) {
            return false;
        }

        Transaction::query()->where('rule_id', $rule->id)->update(['rule_id' => null]);
        $rule->delete();

        return true;
    }

    public function persistCategory(array $row): void
    {
        Category::query()->updateOrCreate(
            ['key' => $row['id']],
            [
                'name' => $row['name'],
                'slug' => Str::slug($row['name']).'-'.$row['id'],
                'type' => $this->fromSparenType($row['type'] ?? 'uitgaven'),
                'icon' => $row['icon'] ?? null,
                'color' => $row['color'] ?? null,
                'description' => $row['description'] ?? null,
                'is_default' => (bool) ($row['isDefault'] ?? false),
            ]
        );
    }

    public function deleteCategory(string $key): bool
    {
        $category = Category::query()->where('key', $key)->first();
        if (! $category) {
            return false;
        }

        $fallback = Category::query()->where('name', 'Overige Kosten')->where('id', '!=', $category->id)->first()
            ?? Category::query()->where('id', '!=', $category->id)->first();

        if ($fallback) {
            Budget::query()->where('category_id', $category->id)->update(['category_id' => $fallback->id]);
            ImportRule::query()->where('category_id', $category->id)->update(['category_id' => $fallback->id]);
            Transaction::query()->where('category_id', $category->id)->update(['category_id' => $fallback->id]);
        }

        $category->delete();

        return true;
    }

    public function persistSavingsGoal(array $row): void
    {
        $budgetKeys = collect($row['categoryBudgetItemIds'] ?? [])
            ->filter(fn ($key) => is_string($key) && $key !== '')
            ->values()
            ->all();

        if ($budgetKeys === [] && filled($row['categoryBudgetItemId'] ?? null)) {
            $budgetKeys = [(string) $row['categoryBudgetItemId']];
        }

        $budgetKeys = array_values(array_unique($budgetKeys));

        SavingsGoal::query()->updateOrCreate(
            ['key' => $row['id']],
            [
                'name' => $row['name'],
                'account_iban' => strtoupper(preg_replace('/\s+/', '', $row['accountIban'] ?? '') ?? ''),
                'bank_name' => $row['bankName'] ?? null,
                'target_amount' => $row['targetAmount'] ?? 0,
                'initial_amount' => $row['initialAmount'] ?? 0,
                'monthly_contribution' => $row['monthlyContribution'] ?? 0,
                'color' => $row['color'] ?? null,
                'icon_name' => $row['iconName'] ?? null,
                'notes' => $row['notes'] ?? null,
                'budget_key' => $budgetKeys[0] ?? null,
                'budget_keys' => $budgetKeys !== [] ? $budgetKeys : null,
                'kind' => ($row['kind'] ?? 'goal') === 'pot' ? 'pot' : 'goal',
            ]
        );
    }

    public function deleteSavingsGoal(string $key): bool
    {
        $goal = SavingsGoal::query()->where('key', $key)->first();
        if (! $goal) {
            return false;
        }

        $goal->delete();

        return true;
    }

    public function persistBudgetItem(array $item): void
    {
        DB::connection('catalog')->transaction(fn () => $this->writeBudgetItem($item));
    }

    private function writeBudgetItem(array $item): void
    {
        $category = Category::query()->where('name', $item['group'] ?? '')->first();
        $existing = Budget::query()->where('key', $item['id'])->lockForUpdate()->first();
        if ($existing && isset($item['scheduleRevision'])) {
            abort_unless(hash_equals(app(BudgetScheduleService::class)->revision($existing), $item['scheduleRevision']), 409,
                'Het begrotingsschema is ondertussen gewijzigd. Open de post opnieuw om de actuele bedragen te laden.');
        }
        $previousCategoryId = $existing?->category_id;
        $budget = Budget::query()->updateOrCreate(
            ['key' => $item['id']],
            [
                'category_id' => $category?->id ?? Category::query()->value('id'),
                'name' => $item['name'],
                // Year-specific edits must not change fallback amounts in earlier years.
                'budget' => $existing && (isset($item['monthlyAmounts']) || isset($item['monthId']))
                    ? $existing->budget : ($item['estimated'] ?? $item['actual'] ?? 0),
                'notes' => array_key_exists('notes', $item) ? $item['notes'] : $existing?->notes,
                ...(array_key_exists('forecastMode', $item) ? ['forecast_mode' => $item['forecastMode']] : []),
                ...(array_key_exists('forecastBasis', $item) ? ['forecast_basis' => $item['forecastBasis']] : []),
                ...(array_key_exists('forecastMonthly', $item) ? ['forecast_monthly' => $item['forecastMonthly']] : []),
            ]
        );
        $budget->load('category');

        if ($budget->category_id && $budget->category_id !== $previousCategoryId) {
            $txType = match ($budget->category?->type) {
                'income' => 'income',
                'saving' => 'saving',
                default => 'expense',
            };
            Transaction::query()->where('budget_id', $budget->id)->update([
                'category_id' => $budget->category_id,
                'type' => $txType,
            ]);
            ImportRule::query()->where('budget_id', $budget->id)->update([
                'category_id' => $budget->category_id,
            ]);
        }

        $year = (int) ($item['year'] ?? 2026);
        $projection = isset($item['scheduleRevision']) ? new BudgetProjection : null;
        $amounts = $item['monthlyAmounts'] ?? [];
        $entriesByMonth = $item['monthlyEntries'] ?? [];

        if ($amounts === [] && isset($item['monthId'])) {
            $amounts = [$item['monthId'] => $item['estimated'] ?? $item['actual'] ?? 0];
        }

        $monthIds = collect(array_keys($amounts))
            ->merge(array_keys($entriesByMonth))
            ->unique()
            ->values();

        foreach ($monthIds as $monthId) {
            $entries = collect($entriesByMonth[$monthId] ?? [])
                ->filter(fn ($row) => is_array($row))
                ->map(function (array $row) {
                    return [
                        'id' => (string) ($row['id'] ?? uniqid('entry-', true)),
                        'description' => trim((string) ($row['description'] ?? '')),
                        'amount' => round((float) ($row['amount'] ?? 0), 2),
                    ];
                })
                ->filter(fn (array $row) => $row['description'] !== '' || abs($row['amount']) > 0.00001)
                ->values()
                ->all();

            $estimated = $entries !== []
                ? round(collect($entries)->sum('amount'), 2)
                : (float) ($amounts[$monthId] ?? 0);

            // Merely saving an unchanged projected year must not create manual
            // overrides that would block a later forecast undo.
            if ($projection && in_array($monthId, ReportingPeriod::SPAREN_MONTH_IDS, true)) {
                $resolved = $projection->resolve($budget, sprintf('%04d-%02d', $year, array_search($monthId, ReportingPeriod::SPAREN_MONTH_IDS, true) + 1));
                $stored = BudgetMonthValue::query()->where('budget_id', $budget->id)->where('year', $year)->where('month_id', $monthId)->exists();
                if (! $stored && round($resolved['amount'], 2) === round($estimated, 2) && $resolved['entries'] == $entries) {
                    continue;
                }
            }

            BudgetMonthValue::query()->updateOrCreate(
                [
                    'budget_id' => $budget->id,
                    'month_id' => (string) $monthId,
                    'year' => $year,
                ],
                [
                    'estimated' => $estimated,
                    'entries' => $entries !== [] ? $entries : null,
                ]
            );
        }
    }

    public function deleteBudgetItem(string $key): bool
    {
        $budget = Budget::query()->where('key', $key)->first();
        if (! $budget) {
            return false;
        }

        Transaction::query()->where('budget_id', $budget->id)->update(['budget_id' => null]);
        $budget->monthValues()->delete();
        $budget->delete();

        return true;
    }

    private function writeTransaction(array $row): void
    {
        abort_if(Transaction::onlyHistory()->where('key', $row['id'] ?? '')->exists(), 409, 'Historie kan niet worden gewijzigd of opnieuw actief gemaakt.');
        $existing = Transaction::query()->where('key', $row['id'] ?? '')->first();
        $sourceType = $this->fromSparenSource($row['source'] ?? ($existing?->source_type === 'api' ? 'EnableBanking' : ($existing?->source_type === 'csv' ? 'CSV-import' : 'Handmatig')));

        // Bankmutaties komen alleen via de importer binnen.
        if (! $existing && $sourceType !== 'manual') {
            return;
        }

        $budget = Budget::query()->where('key', $row['budgetItemId'] ?? '')->first();
        $category = Category::query()->where('name', $row['categoryGroup'] ?? '')->first() ?? $budget?->category;
        $rule = ImportRule::query()->where('key', $row['matchedRuleId'] ?? '')->first();

        $payload = [
            'date' => $row['date'] ?? $existing?->date,
            'description' => $row['description'] ?? $existing?->description,
            'amount' => $row['amount'] ?? $existing?->amount,
            'type' => $this->fromSparenTxType($row['type'] ?? null) ?: ($existing?->type ?? 'expense'),
            'category_id' => $category?->id ?? $existing?->category_id,
            'budget_id' => array_key_exists('budgetItemId', $row)
                ? ($budget?->id ?? (empty($row['budgetItemId']) ? null : $existing?->budget_id))
                : $existing?->budget_id,
            'rule_id' => array_key_exists('matchedRuleId', $row)
                ? ($rule?->id ?? (empty($row['matchedRuleId']) ? null : $existing?->rule_id))
                : ($rule?->id ?? $existing?->rule_id),
            'account_iban' => $row['accountIban'] ?? $existing?->account_iban,
            'counterparty_iban' => $this->extractIban($row['counterparty'] ?? '') ?: $existing?->counterparty_iban,
            'counterparty_name' => array_key_exists('counterparty', $row)
                ? ($row['counterparty'] ?? null)
                : $existing?->counterparty_name,
            'is_pending' => (bool) ($row['isPending'] ?? $existing?->is_pending ?? false),
            'booked_time' => ! empty($row['time']) ? $row['time'] : $existing?->booked_time,
            'link_excluded' => array_key_exists('linkExcluded', $row)
                ? (bool) $row['linkExcluded']
                : ($existing?->link_excluded ?? false),
            'link_exclusion_reason' => array_key_exists('linkExclusionReason', $row)
                ? ($row['linkExclusionReason'] ?? null)
                : $existing?->link_exclusion_reason,
            'source_type' => $existing?->source_type ?? $sourceType,
        ];

        if ($this->hasSavingsGoalKeyColumn()) {
            $payload['savings_goal_key'] = array_key_exists('assignedSavingsGoalId', $row)
                ? ($row['assignedSavingsGoalId'] ?: null)
                : $existing?->savings_goal_key;
        }

        if ($this->hasTransactionAllocationsColumn() && array_key_exists('allocations', $row)) {
            $payload['allocations'] = TransactionAllocations::normalize($row['allocations']) ?: null;
        }

        // A stale browser may carry the old provisional date/status after finalization.
        // The bank owns these fields; the UI may still edit links and allocations.
        if ($existing?->source_type === 'api') {
            $payload = array_replace($payload, $existing->only(['date', 'amount', 'description', 'account_iban', 'is_pending', 'booked_time']));
        }
        Transaction::query()->updateOrCreate(
            ['key' => $row['id']],
            $payload
        );
    }

    public function mapTransaction(Transaction $tx): array
    {
        $type = match ($tx->type) {
            'income' => 'Inkomsten',
            'saving' => 'Sparen',
            default => 'Uitgave',
        };

        if ($tx->category?->type === 'saving') {
            $type = 'Sparen';
        }

        return [
            'id' => $tx->key ?: 'tx-'.$tx->id,
            'revision' => $tx->revision(),
            'bankReference' => \App\Support\BankTransactionIdentity::reference($tx->bank_payload),
            'date' => optional($tx->date)->format('Y-m-d'),
            'time' => $tx->booked_time ? substr((string) $tx->booked_time, 0, 5) : null,
            'description' => $tx->description,
            'amount' => (float) $tx->amount,
            'type' => $type,
            'categoryGroup' => ($tx->archived_at ? ($tx->lifecycle_metadata['categoryName'] ?? null) : null) ?? $tx->category?->name ?? 'Ongecategoriseerd',
            'budgetItemName' => ($tx->archived_at ? ($tx->lifecycle_metadata['budgetName'] ?? null) : null) ?? $tx->budget?->name,
            'budgetItemId' => $tx->budget?->key,
            'allocations' => $this->mapTransactionAllocations($tx),
            'accountIban' => $tx->account_iban ?? '',
            'counterparty' => $tx->counterparty_name ?: $tx->counterparty_iban,
            'counterpartyIban' => $tx->counterparty_iban,
            'isPending' => (bool) $tx->is_pending,
            'status' => $tx->archived_at ? 'history' : ($tx->is_pending ? 'reserved' : 'booked'),
            'archivedAt' => $tx->archived_at?->toIso8601String(),
            'archiveReason' => $tx->archive_reason,
            'supersededBy' => $tx->superseded_by_key,
            'matchedRuleId' => $tx->importRule?->key,
            'linkExcluded' => (bool) $tx->link_excluded,
            'linkExclusionReason' => $tx->link_exclusion_reason,
            'assignedSavingsGoalId' => $this->hasSavingsGoalKeyColumn()
                ? ($tx->savings_goal_key ?: null)
                : null,
            'importedAt' => $tx->created_at?->timezone('Europe/Amsterdam')->format('Y-m-d H:i'),
            'bankPayload' => $this->hasBankPayloadColumn()
                ? ($tx->bank_payload ?: null)
                : null,
            'source' => match ($tx->source_type) {
                'api' => 'EnableBanking',
                'csv' => 'CSV-import',
                default => 'Handmatig',
            },
        ];
    }

    private function mapAccount(BankAccount $account, bool $connected, ?EnableBankingSession $session): array
    {
        $consent = $session?->toConsentPayload();

        return [
            'id' => $account->key,
            'name' => $account->name,
            'bankName' => $account->bank_name,
            'iban' => $account->iban,
            'type' => $account->type === 'savings' ? 'savings' : 'checking',
            'balance' => (float) $account->balance,
            'availableBalance' => (float) $account->available_balance,
            'currency' => $account->currency ?: 'EUR',
            'lastSync' => $account->last_synced_at?->timezone('Europe/Amsterdam')->format('d-m-Y H:i') ?? '',
            'lastSyncedAt' => $account->last_synced_at?->timezone('Europe/Amsterdam')->toIso8601String(),
            'status' => $connected ? 'connected' : 'disconnected',
            'syncCountToday' => (int) $account->sync_count_today,
            'consentValidUntil' => $consent['validUntil'] ?? null,
            'consentDaysRemaining' => $consent['daysRemaining'] ?? null,
            'consentExpired' => (bool) ($consent['expired'] ?? true),
        ];
    }

    /**
     * Last month of an applied forecast. The screen shows twelve months from its start.
     */
    private function forecastThroughMonth(): ?string
    {
        if (! Schema::connection('catalog')->hasTable('forecasts')) {
            return null;
        }

        $latest = null;
        foreach (Forecast::query()->whereNotNull('applied_at')->whereNull('reverted_at')->get(['start_month']) as $forecast) {
            if (! is_string($forecast->start_month) || preg_match('/^\d{4}-\d{2}$/', $forecast->start_month) !== 1) {
                continue;
            }

            $end = CarbonImmutable::createFromFormat('!Y-m', $forecast->start_month)->addMonths(11)->format('Y-m');
            if ($latest === null || $end > $latest) {
                $latest = $end;
            }
        }

        return $latest;
    }

    private function savingsHistory(int $year, $transactions, $goals): array
    {
        $planned = (float) $goals->sum('monthly_contribution');
        $running = (float) $goals->sum('initial_amount');
        $rows = [];

        foreach (self::MONTHS as $monthId => $monthName) {
            $monthTx = $transactions->filter(
                fn (array $tx) => empty($tx['isPending']) && ($tx['type'] ?? '') === 'Sparen'
                    && $this->reportingPeriod->transactionInSparenMonth((string) $tx['date'], $monthId, $year)
            );
            $out = (float) $monthTx->filter(fn (array $tx) => $tx['amount'] < 0)->sum(fn (array $tx) => abs($tx['amount']));
            $in = (float) $monthTx->filter(fn (array $tx) => $tx['amount'] > 0)->sum('amount');
            $sparen = $planned > 0 ? min($out, $planned) : $out;
            $extra = max(0, $out - $sparen);
            $opening = $running;
            $running = $opening + $sparen + $extra - $in;
            $rows[] = [
                'month' => $monthName,
                'monthId' => $monthId,
                'opRekening' => round($opening, 2),
                'sparen' => round($sparen, 2),
                'extra' => round($extra, 2),
                'opgenomen' => round($in, 2),
                'totaal' => round($running, 2),
            ];
        }

        return $rows;
    }

    private function hasSavingsGoalKeyColumn(): bool
    {
        return $this->savingsGoalKeyColumnExists ??= Schema::hasColumn('transactions', 'savings_goal_key');
    }

    private function hasTransactionAllocationsColumn(): bool
    {
        return $this->transactionAllocationsColumnExists ??= Schema::hasColumn('transactions', 'allocations');
    }

    private function hasImportRuleAllocationsColumn(): bool
    {
        return $this->importRuleAllocationsColumnExists ??= Schema::connection('catalog')->hasColumn('import_rules', 'allocations');
    }

    private function hasBankPayloadColumn(): bool
    {
        return $this->bankPayloadColumnExists ??= Schema::hasColumn('transactions', 'bank_payload');
    }

    /**
     * @return list<array{budgetItemId: string, amount: float}>|null
     */
    private function mapRuleAllocations(ImportRule $rule): ?array
    {
        if (! $this->hasImportRuleAllocationsColumn()) {
            return null;
        }

        $rows = TransactionAllocations::normalize($rule->allocations);

        return $rows === [] ? null : $rows;
    }

    /**
     * @return list<array{budgetItemId: string, amount: float}>|null
     */
    private function mapTransactionAllocations(Transaction $tx): ?array
    {
        $stored = $this->hasTransactionAllocationsColumn()
            ? TransactionAllocations::scaleToAmount($tx->allocations, (float) $tx->amount)
            : [];

        if ($stored !== []) {
            return $stored;
        }

        if (! $tx->importRule) {
            return null;
        }

        $ruleRows = $this->mapRuleAllocations($tx->importRule);
        if (! $ruleRows) {
            return null;
        }

        $scaled = TransactionAllocations::scaleToAmount($ruleRows, (float) $tx->amount);

        return $scaled === [] ? null : $scaled;
    }

    private function monthNumber(string $monthId): int
    {
        return array_search($monthId, array_keys(self::MONTHS), true) + 1;
    }

    private function toSparenType(?string $type): string
    {
        return match ($type) {
            'income' => 'inkomsten',
            'saving' => 'sparen',
            default => 'uitgaven',
        };
    }

    private function fromSparenType(?string $type): string
    {
        return match ($type) {
            'inkomsten', 'income' => 'income',
            'sparen', 'saving' => 'saving',
            default => 'expense',
        };
    }

    private function fromSparenTxType(?string $type): string
    {
        return match ($type) {
            'Inkomsten', 'inkomsten' => 'income',
            'Sparen', 'sparen' => 'saving',
            default => 'expense',
        };
    }

    private function fromSparenSource(?string $source): string
    {
        return match ($source) {
            'EnableBanking' => 'api',
            'CSV-import' => 'csv',
            default => 'manual',
        };
    }

    private function transactionCountsTowardBudget(Budget $budget, array $tx): bool
    {
        if (! empty($tx['linkExcluded']) || ! empty($tx['isPending']) || ($tx['status'] ?? '') === 'history') {
            return false;
        }

        $linked = ($tx['budgetItemId'] ?? null) === $budget->key
            || TransactionAllocations::includes($tx['allocations'] ?? [], (string) $budget->key);

        if (! $linked) {
            return false;
        }

        $expectedType = match ($budget->category?->type) {
            'income' => 'Inkomsten',
            'saving' => 'Sparen',
            default => 'Uitgave',
        };

        $txType = $tx['type'] ?? '';

        return $txType === $expectedType
            || ($expectedType === 'Uitgave' && $txType === 'Sparen');
    }

    private function extractIban(?string $value): ?string
    {
        if (! $value) {
            return null;
        }

        $compact = strtoupper(str_replace(' ', '', $value));
        if (preg_match('/NL[0-9]{2}[A-Z]{4}[0-9]{10}/', $compact, $matches)) {
            return $matches[0];
        }

        return null;
    }
}
