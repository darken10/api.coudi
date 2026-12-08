<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\Company;
use App\Models\Order;
use App\Models\OrderPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

describe('Console — tableau de bord analytique', function (): void {
    it('renvoie les séries, totaux et classements de la période', function (): void {
        $admin = superAdmin();
        $company = Company::factory()->create(['name' => 'Atelier Tendance']);
        $client = Client::query()->create(['company_id' => $company->getKey(), 'name' => 'Awa']);
        $order = Order::query()->create([
            'company_id' => $company->getKey(),
            'client_id' => $client->getKey(),
            'order_code' => 'AN-0001',
            'price' => 20000,
            'status' => 'in_progress',
            'due_date' => now()->subDays(2)->toDateString(),
        ]);
        OrderPayment::query()->create([
            'company_id' => $company->getKey(),
            'order_id' => $order->getKey(),
            'amount' => 5000,
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/analytics?range=7')
            ->assertOk()
            ->assertJsonPath('data.range', 7)
            ->assertJsonCount(7, 'data.series')
            ->assertJsonPath('data.totals.orders', 1)
            ->assertJsonPath('data.orders.overdue', 1)
            ->assertJsonPath('data.top_companies.0.name', 'Atelier Tendance')
            ->assertJsonPath('data.top_companies.0.orders', 1);

        expect((float) $response->json('data.totals.payments'))->toBe(5000.0)
            ->and((float) $response->json('data.series.6.payments'))->toBe(5000.0)
            ->and($response->json('data.series.6.orders'))->toBe(1);
    });

    it('refuse une période non prévue', function (): void {
        $this->actingAs(superAdmin(), 'sanctum')
            ->getJson('/api/v1/admin/analytics?range=12')
            ->assertUnprocessable();
    });

    it('est réservé aux administrateurs', function (): void {
        $this->getJson('/api/v1/admin/analytics')->assertUnauthorized();
    });
});
