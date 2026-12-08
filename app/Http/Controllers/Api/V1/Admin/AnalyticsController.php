<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Models\Client;
use App\Models\Company;
use App\Models\CompanySetting;
use App\Models\DiagnosticBundle;
use App\Models\LoginAudit;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Tableau de bord analytique de la console.
 *
 * Là où la vue d'ensemble dit ce qu'il faut traiter, celle-ci dit comment le
 * parc évolue : séries quotidiennes sur la période choisie, comparées à la
 * période précédente de même longueur, pour qu'un chiffre soit toujours lu
 * avec sa tendance.
 */
final class AnalyticsController extends ApiController
{
    /** Périodes proposées : au-delà, la série quotidienne devient illisible. */
    private const RANGES = [7, 30, 90];

    /** Une commande livrée ou payée n'est plus « en cours ». */
    private const CLOSED_STATUSES = ['delivered', 'paid'];

    private const FAILED_LOGINS = [
        LoginAudit::BAD_PASSWORD,
        LoginAudit::BAD_TWO_FACTOR,
        LoginAudit::FORBIDDEN,
        LoginAudit::LOCKED,
    ];

    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'range' => ['sometimes', 'integer', 'in:'.implode(',', self::RANGES)],
        ]);

        $range = (int) ($validated['range'] ?? 30);
        $today = CarbonImmutable::now()->startOfDay();
        $from = $today->subDays($range - 1);
        $previousFrom = $from->subDays($range);

        return $this->success([
            'range' => $range,
            'from' => $from->toDateString(),
            'to' => $today->toDateString(),
            'currency' => $this->currency(),
            'series' => $this->series($from, $range),
            'totals' => $this->totals($from, null),
            'previous' => $this->totals($previousFrom, $from),
            'orders' => $this->orders($today),
            'top_companies' => $this->topCompanies($from),
            'platforms' => $this->platforms($from),
            'logins' => [
                'success' => LoginAudit::query()->where('created_at', '>=', $from)->where('status', LoginAudit::SUCCESS)->count(),
                'failed' => LoginAudit::query()->where('created_at', '>=', $from)->whereIn('status', self::FAILED_LOGINS)->count(),
            ],
        ]);
    }

    /**
     * Devise commune du parc, ou null si les ateliers en utilisent plusieurs :
     * additionner des FCFA et des euros n'aurait pas de sens affiché tel quel.
     */
    private function currency(): ?string
    {
        $currencies = CompanySetting::query()->whereNotNull('currency')->distinct()->pluck('currency');

        return match ($currencies->count()) {
            0 => 'FCFA',
            1 => (string) $currencies->first(),
            default => null,
        };
    }

    /** @return list<array<string, int|float|string>> */
    private function series(CarbonImmutable $from, int $range): array
    {
        $daily = [
            'clients' => $this->dailyCounts(Client::query(), 'created_at', $from),
            'orders' => $this->dailyCounts(Order::query(), 'created_at', $from),
            'companies' => $this->dailyCounts(Company::query(), 'created_at', $from),
            'users' => $this->dailyCounts(User::query(), 'created_at', $from),
            'bundles' => $this->dailyCounts(DiagnosticBundle::query(), 'sent_at', $from),
            'logins_failed' => $this->dailyCounts(LoginAudit::query()->whereIn('status', self::FAILED_LOGINS), 'created_at', $from),
        ];
        $payments = $this->dailySums(OrderPayment::query(), 'created_at', 'amount', $from);
        $rows = [];

        for ($offset = 0; $offset < $range; $offset++) {
            $date = $from->addDays($offset)->toDateString();
            $row = ['date' => $date];

            foreach ($daily as $key => $counts) {
                $row[$key] = $counts[$date] ?? 0;
            }

            $row['payments'] = $payments[$date] ?? 0.0;
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return array<string, int|float> */
    private function totals(CarbonImmutable $from, ?CarbonImmutable $until): array
    {
        $window = static fn (Builder $query, string $column): Builder => $query
            ->where($column, '>=', $from)
            ->when($until !== null, fn (Builder $q) => $q->where($column, '<', $until));

        return [
            'clients' => $window(Client::query(), 'created_at')->count(),
            'orders' => $window(Order::query(), 'created_at')->count(),
            'companies' => $window(Company::query(), 'created_at')->count(),
            'users' => $window(User::query(), 'created_at')->count(),
            'bundles' => $window(DiagnosticBundle::query(), 'sent_at')->count(),
            'payments' => (float) $window(OrderPayment::query(), 'created_at')->sum('amount'),
        ];
    }

    /** @return array<string, mixed> */
    private function orders(CarbonImmutable $today): array
    {
        $open = fn (): Builder => Order::query()->whereNotIn('status', self::CLOSED_STATUSES);

        /** @var array<string, int> $counts */
        $counts = Order::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total): int => (int) $total)
            ->all();

        return [
            'total' => array_sum($counts),
            'open' => $open()->count(),
            'overdue' => $open()->whereNotNull('due_date')->where('due_date', '<', $today->toDateString())->count(),
            'due_soon' => $open()
                ->whereNotNull('due_date')
                ->whereBetween('due_date', [$today->toDateString(), $today->addDays(7)->toDateString()])
                ->count(),
            'average_price' => round((float) Order::query()->whereNotNull('price')->avg('price'), 2),
            'by_status' => array_map(
                fn (string $status): array => ['status' => $status, 'count' => $counts[$status] ?? 0],
                ['new', 'in_progress', 'fitting', 'done', 'delivered', 'paid']
            ),
        ];
    }

    /**
     * Les cinq ateliers les plus actifs de la période, en nombre de commandes.
     *
     * @return list<array<string, mixed>>
     */
    private function topCompanies(CarbonImmutable $from): array
    {
        /** @var array<string, int> $orders */
        $orders = Order::query()
            ->where('created_at', '>=', $from)
            ->selectRaw('company_id, COUNT(*) as total')
            ->groupBy('company_id')
            ->orderByDesc('total')
            ->limit(5)
            ->pluck('total', 'company_id')
            ->map(fn ($total): int => (int) $total)
            ->all();

        if ($orders === []) {
            return [];
        }

        $ids = array_keys($orders);
        $companies = Company::query()->whereKey($ids)->get(['id', 'name', 'status'])->keyBy('id');
        $payments = OrderPayment::query()
            ->whereIn('company_id', $ids)
            ->where('created_at', '>=', $from)
            ->selectRaw('company_id, SUM(amount) as total')
            ->groupBy('company_id')
            ->pluck('total', 'company_id');
        $clients = Client::query()
            ->whereIn('company_id', $ids)
            ->selectRaw('company_id, COUNT(*) as total')
            ->groupBy('company_id')
            ->pluck('total', 'company_id');

        $rows = [];

        foreach ($orders as $companyId => $total) {
            $company = $companies->get($companyId);
            $rows[] = [
                'id' => $companyId,
                'name' => $company?->name,
                'status' => $company?->status,
                'orders' => $total,
                'clients' => (int) ($clients[$companyId] ?? 0),
                'payments' => (float) ($payments[$companyId] ?? 0),
            ];
        }

        return $rows;
    }

    /** @return list<array{platform: string, count: int}> */
    private function platforms(CarbonImmutable $from): array
    {
        return DiagnosticBundle::query()
            ->where('sent_at', '>=', $from)
            ->selectRaw("COALESCE(platform, 'unknown') as platform, COUNT(*) as total")
            ->groupBy('platform')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row): array => ['platform' => (string) $row->platform, 'count' => (int) $row->total])
            ->all();
    }

    /** @return array<string, int> */
    private function dailyCounts(Builder $query, string $column, CarbonImmutable $from): array
    {
        return $query->where($column, '>=', $from)
            ->selectRaw("DATE({$column}) as day, COUNT(*) as total")
            ->groupBy('day')
            ->pluck('total', 'day')
            ->map(fn ($total): int => (int) $total)
            ->all();
    }

    /** @return array<string, float> */
    private function dailySums(Builder $query, string $column, string $sum, CarbonImmutable $from): array
    {
        return $query->where($column, '>=', $from)
            ->selectRaw("DATE({$column}) as day, SUM({$sum}) as total")
            ->groupBy('day')
            ->pluck('total', 'day')
            ->map(fn ($total): float => round((float) $total, 2))
            ->all();
    }
}
