<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Models\Client;
use App\Models\ClientMeasurement;
use App\Models\Company;
use App\Models\MediaAsset;
use App\Models\Order;
use App\Models\OrderAssignment;
use App\Models\OrderMeasurement;
use App\Models\OrderNote;
use App\Models\OrderPayment;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

/**
 * Dossier complet d'un client, pour la console.
 *
 * Tout ce que l'atelier sait du client en un seul appel : la fiche, les
 * mensurations par vêtement, et chaque commande avec ses encaissements, notes,
 * mesures, affectations et médias. Les montants suivent la règle du mobile :
 * payé = acompte + versements, reste = prix − payé.
 */
final class ClientDossierController extends ApiController
{
    public function __invoke(Company $company, string $client): JsonResponse
    {
        $model = Client::query()
            ->where('company_id', $company->syncCompanyId())
            ->whereKey($client)
            ->first();

        if ($model === null) {
            return $this->notFound('Client introuvable dans cet atelier.');
        }

        $orders = Order::query()
            ->where('client_id', $model->getKey())
            ->with([
                'garmentType:id,name',
                'designModel:id,name,reference',
                'assignedEmployee:id,name',
                'payments' => fn ($query) => $query->latest('created_at'),
                'notes' => fn ($query) => $query->latest('created_at'),
                'measurements.field:id,name,category,sort_order',
                'assignments' => fn ($query) => $query->with('employee:id,name')->latest('assigned_at'),
            ])
            ->latest('created_at')
            ->get();

        $media = $this->media($orders);
        $rows = $orders->map(fn (Order $order): array => $this->order($order, $media))->all();

        return $this->success([
            'client' => $model->toArray(),
            'measurements' => $this->measurements($model),
            'orders' => $rows,
            'totals' => [
                'orders' => count($rows),
                'open' => count(array_filter($rows, fn (array $row): bool => ! in_array($row['status'], ['delivered', 'paid'], true))),
                'billed' => round(array_sum(array_column($rows, 'price')), 2),
                'paid' => round(array_sum(array_column($rows, 'paid')), 2),
                'balance' => round(array_sum(array_column($rows, 'balance')), 2),
            ],
        ]);
    }

    /**
     * Mensurations du client, regroupées par vêtement et triées comme sur le
     * téléphone (ordre du champ, puis nom).
     *
     * @return list<array<string, mixed>>
     */
    private function measurements(Client $client): array
    {
        return ClientMeasurement::query()
            ->where('client_id', $client->getKey())
            ->with(['garmentType:id,name', 'field:id,name,category,sort_order'])
            ->get()
            ->groupBy('garment_type_id')
            ->map(function (Collection $rows): array {
                /** @var ClientMeasurement $first */
                $first = $rows->first();

                return [
                    'garment_type_id' => $first->garment_type_id,
                    'garment_type' => $first->garmentType?->name,
                    'measured_at' => $rows->max('measured_at'),
                    'values' => $rows
                        ->sortBy(fn (ClientMeasurement $row): string => sprintf('%05d %s', $row->field?->sort_order ?? 99999, $row->field?->name))
                        ->map(fn (ClientMeasurement $row): array => [
                            'field' => $row->field?->name ?? 'Mesure supprimée',
                            'category' => $row->field?->category,
                            'value' => $row->value,
                        ])
                        ->values()
                        ->all(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Médias des commandes et de leurs notes, indexés par « type:id ».
     *
     * @param  Collection<int, Order>  $orders
     * @return Collection<string, Collection<int, MediaAsset>>
     */
    private function media(Collection $orders): Collection
    {
        $orderIds = $orders->modelKeys();
        $noteIds = $orders->flatMap(fn (Order $order) => $order->notes->modelKeys())->all();

        if ($orderIds === []) {
            return collect();
        }

        return MediaAsset::query()
            ->where(function ($query) use ($orderIds, $noteIds): void {
                $query->where(fn ($q) => $q->where('owner_type', 'order')->whereIn('owner_id', $orderIds));
                if ($noteIds !== []) {
                    $query->orWhere(fn ($q) => $q->where('owner_type', 'note')->whereIn('owner_id', $noteIds));
                }
            })
            ->orderBy('sort_order')
            ->get()
            ->groupBy(fn (MediaAsset $asset): string => "{$asset->owner_type}:{$asset->owner_id}");
    }

    /**
     * @param  Collection<string, Collection<int, MediaAsset>>  $media
     * @return array<string, mixed>
     */
    private function order(Order $order, Collection $media): array
    {
        $payments = (float) $order->payments->sum('amount');
        $paid = (float) $order->deposit + $payments;
        $price = (float) $order->price;
        $asset = fn (MediaAsset $item): array => [
            'id' => $item->getKey(),
            'type' => $item->type,
            'category' => $item->category,
            'file_name' => $item->file_name,
            'caption' => $item->caption,
            'uploaded' => $item->storage_path !== null,
        ];

        return [
            'id' => $order->getKey(),
            'order_code' => $order->order_code,
            'status' => $order->status,
            'description' => $order->description,
            'garment_type' => $order->garmentType?->name,
            'design_model' => $order->designModel ? mb_trim($order->designModel->name.' '.($order->designModel->reference ? "({$order->designModel->reference})" : '')) : null,
            'assigned_employee' => $order->assignedEmployee?->name,
            'price' => $price,
            'deposit' => (float) $order->deposit,
            'paid' => round($paid, 2),
            'balance' => round(max(0, $price - $paid), 2),
            'due_date' => $order->due_date?->toDateString(),
            'delivered_at' => $order->delivered_at?->toIso8601String(),
            'paid_at' => $order->paid_at?->toIso8601String(),
            'created_at' => $order->created_at?->toIso8601String(),
            'payments' => $order->payments->map(fn (OrderPayment $payment): array => [
                'id' => $payment->getKey(),
                'amount' => (float) $payment->amount,
                'note' => $payment->note,
                'created_at' => $payment->created_at?->toIso8601String(),
            ])->values()->all(),
            'notes' => $order->notes->map(fn (OrderNote $note): array => [
                'id' => $note->getKey(),
                'content' => $note->content,
                'created_at' => $note->created_at?->toIso8601String(),
                'media' => ($media->get("note:{$note->getKey()}") ?? collect())->map($asset)->values()->all(),
            ])->values()->all(),
            'measurements' => $order->measurements
                ->sortBy(fn (OrderMeasurement $row): string => sprintf('%05d %s', $row->field?->sort_order ?? 99999, $row->field?->name))
                ->map(fn (OrderMeasurement $row): array => [
                    'field' => $row->field?->name ?? 'Mesure supprimée',
                    'value' => $row->value,
                ])->values()->all(),
            'assignments' => $order->assignments->map(fn (OrderAssignment $assignment): array => [
                'employee' => $assignment->employee?->name,
                'status' => $assignment->status,
                'assigned_at' => $assignment->assigned_at?->toIso8601String(),
            ])->values()->all(),
            'media' => ($media->get("order:{$order->getKey()}") ?? collect())->map($asset)->values()->all(),
        ];
    }
}
