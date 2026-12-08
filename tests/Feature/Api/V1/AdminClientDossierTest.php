<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\ClientMeasurement;
use App\Models\Company;
use App\Models\GarmentType;
use App\Models\MeasurementField;
use App\Models\Order;
use App\Models\OrderNote;
use App\Models\OrderPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

describe('Console — dossier client', function (): void {
    it('rassemble fiche, mensurations, commandes et montants', function (): void {
        $company = Company::factory()->create();
        $companyId = $company->getKey();
        $client = Client::query()->create(['company_id' => $companyId, 'name' => 'Awa Traoré', 'phone' => '+22670000000']);
        $garment = GarmentType::query()->create(['company_id' => $companyId, 'name' => 'Boubou']);
        $field = MeasurementField::query()->create(['company_id' => $companyId, 'name' => 'Tour de poitrine']);
        ClientMeasurement::query()->create([
            'company_id' => $companyId,
            'client_id' => $client->getKey(),
            'garment_type_id' => $garment->getKey(),
            'field_id' => $field->getKey(),
            'value' => '96',
        ]);
        $order = Order::query()->create([
            'company_id' => $companyId,
            'client_id' => $client->getKey(),
            'garment_type_id' => $garment->getKey(),
            'order_code' => 'AB-000001',
            'price' => 25000,
            'deposit' => 5000,
            'status' => 'in_progress',
        ]);
        OrderPayment::query()->create(['company_id' => $companyId, 'order_id' => $order->getKey(), 'amount' => 10000]);
        OrderNote::query()->create(['company_id' => $companyId, 'order_id' => $order->getKey(), 'content' => 'Tissu fourni']);

        $this->actingAs(superAdmin(), 'sanctum')
            ->getJson("/api/v1/admin/companies/{$companyId}/clients/{$client->getKey()}/dossier")
            ->assertOk()
            ->assertJsonPath('data.client.name', 'Awa Traoré')
            ->assertJsonPath('data.measurements.0.garment_type', 'Boubou')
            ->assertJsonPath('data.measurements.0.values.0.field', 'Tour de poitrine')
            ->assertJsonPath('data.measurements.0.values.0.value', '96')
            ->assertJsonPath('data.orders.0.order_code', 'AB-000001')
            ->assertJsonPath('data.orders.0.garment_type', 'Boubou')
            ->assertJsonPath('data.orders.0.notes.0.content', 'Tissu fourni')
            ->assertJsonPath('data.totals.orders', 1)
            ->assertJsonPath('data.totals.open', 1)
            ->assertJsonPath('data.orders.0.paid', 15000)
            ->assertJsonPath('data.orders.0.balance', 10000);
    });

    it("refuse un client d'un autre atelier", function (): void {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        $client = Client::query()->create(['company_id' => $other->getKey(), 'name' => 'Ailleurs']);

        $this->actingAs(superAdmin(), 'sanctum')
            ->getJson("/api/v1/admin/companies/{$company->getKey()}/clients/{$client->getKey()}/dossier")
            ->assertNotFound();
    });
});
