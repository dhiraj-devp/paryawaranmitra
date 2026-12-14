<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PaymentMode;
use App\Enums\WorkOrderStatus;
use App\Models\Client;
use App\Models\Enquiry;
use App\Models\IndustryUnit;
use App\Models\Invoice;
use App\Models\Receipt;
use App\Models\Service;
use App\Models\WorkOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithAccess;
use Tests\TestCase;

class InvoiceAndReceiptTest extends TestCase
{
    use InteractsWithAccess, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_can_create_full_invoice_for_work_order(): void
    {
        $accounts = $this->makeUser('accounts');
        [$workOrder, $client] = $this->workOrderForBilling();

        $this->actingAs($accounts, 'staff')
            ->get(route('staff.invoices.create', ['work_order_id' => $workOrder->id]))
            ->assertOk()
            ->assertSee($workOrder->number);

        $payload = [
            'work_order_id' => $workOrder->id,
            'invoice_date' => '2026-11-24',
            'due_date' => '2026-12-24',
            'invoice_type' => InvoiceType::Full->value,
            'lines' => [
                [
                    'description' => 'Pollution Consent Consultancy',
                    'quantity' => 1,
                    'rate' => 20000,
                    'tax_amount' => 3600,
                ],
                [
                    'description' => 'Site Inspection',
                    'quantity' => 2,
                    'rate' => 5000,
                    'tax_amount' => 1800,
                ],
            ],
            'notes' => 'Please clear within 30 days',
        ];

        $response = $this->actingAs($accounts, 'staff')
            ->post(route('staff.invoices.store'), $payload);

        $invoice = Invoice::query()->first();
        $this->assertNotNull($invoice);
        $response->assertRedirect(route('staff.invoices.show', $invoice));

        $this->assertStringStartsWith('INV-', $invoice->invoice_number);
        $this->assertSame(InvoiceType::Full, $invoice->invoice_type);
        $this->assertSame(InvoiceStatus::Issued, $invoice->status);
        $this->assertEquals(30000, $invoice->subtotal);
        $this->assertEquals(5400, $invoice->tax_amount);
        $this->assertEquals(35400, $invoice->grand_total);
        $this->assertEquals(0, $invoice->paid_amount);
        $this->assertEquals(35400, $invoice->balance_due);
        $this->assertCount(2, $invoice->lines);

        // Check show page renders properly
        $this->actingAs($accounts, 'staff')
            ->get(route('staff.invoices.show', $invoice))
            ->assertOk()
            ->assertSee($invoice->invoice_number)
            ->assertSee('35,400');
    }

    public function test_can_create_partial_invoice_for_work_order(): void
    {
        $accounts = $this->makeUser('accounts');
        [$workOrder, $client] = $this->workOrderForBilling();

        $payload = [
            'work_order_id' => $workOrder->id,
            'invoice_date' => '2026-11-24',
            'invoice_type' => InvoiceType::Partial->value,
            'partial_percentage' => 50,
            'lines' => [
                [
                    'description' => 'Pollution Consent Consultancy',
                    'quantity' => 1,
                    'rate' => 20000,
                    'tax_amount' => 0,
                ],
            ],
        ];

        $this->actingAs($accounts, 'staff')
            ->post(route('staff.invoices.store'), $payload)
            ->assertRedirect();

        $invoice = Invoice::query()->first();
        $this->assertNotNull($invoice);
        $this->assertSame(InvoiceType::Partial, $invoice->invoice_type);
        $this->assertEquals(10000, $invoice->grand_total);
        $this->assertEquals(10000, $invoice->balance_due);
        $this->assertStringContainsString('50% payment', $invoice->lines->first()->description);
    }

    public function test_record_receipt_and_status_transitions(): void
    {
        $accounts = $this->makeUser('accounts');
        [$workOrder, $client] = $this->workOrderForBilling();

        $invoice = new Invoice([
            'invoice_number' => 'INV-2026-0001',
            'work_order_id' => $workOrder->id,
            'client_id' => $client->id,
            'invoice_date' => '2026-11-24',
            'status' => InvoiceStatus::Issued,
            'invoice_type' => InvoiceType::Full,
            'subtotal' => 10000,
            'tax_amount' => 1800,
            'discount_amount' => 0,
            'grand_total' => 11800,
            'paid_amount' => 0,
            'balance_due' => 11800,
            'created_by' => $accounts->id,
            'updated_by' => $accounts->id,
        ]);
        $invoice->save();

        // 1. Partial payment receipt
        $this->actingAs($accounts, 'staff')
            ->post(route('staff.invoices.receipts.store', $invoice), [
                'receipt_date' => '2026-11-24',
                'amount' => 5000,
                'payment_mode' => PaymentMode::UPI->value,
                'reference_number' => 'UPI/123456789',
                'notes' => 'Advance token',
            ])
            ->assertRedirect();

        $receipt1 = Receipt::query()->first();
        $this->assertNotNull($receipt1);
        $this->assertStringStartsWith('REC-', $receipt1->receipt_number);
        $this->assertEquals(5000, $receipt1->amount);

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::PartiallyPaid, $invoice->status);
        $this->assertEquals(5000, $invoice->paid_amount);
        $this->assertEquals(6800, $invoice->balance_due);

        // 2. Final payment receipt
        $this->actingAs($accounts, 'staff')
            ->post(route('staff.invoices.receipts.store', $invoice), [
                'receipt_date' => '2026-11-25',
                'amount' => 6800,
                'payment_mode' => PaymentMode::BankTransfer->value,
                'reference_number' => 'NEFT/987654321',
            ])
            ->assertRedirect();

        $invoice->refresh();
        $this->assertSame(InvoiceStatus::Paid, $invoice->status);
        $this->assertEquals(11800, $invoice->paid_amount);
        $this->assertEquals(0, $invoice->balance_due);

        // 3. Receipt voucher view
        $this->actingAs($accounts, 'staff')
            ->get(route('staff.receipts.show', $receipt1))
            ->assertOk()
            ->assertSee($receipt1->receipt_number)
            ->assertSee('5,000');

        // 4. Receipts index view
        $this->actingAs($accounts, 'staff')
            ->get(route('staff.receipts.index'))
            ->assertOk()
            ->assertSee($receipt1->receipt_number);
    }

    public function test_cannot_delete_invoice_with_receipts_and_deleting_receipt_recalculates_balance(): void
    {
        $accounts = $this->makeUser('accounts');
        [$workOrder, $client] = $this->workOrderForBilling();

        $invoice = new Invoice([
            'invoice_number' => 'INV-2026-0002',
            'work_order_id' => $workOrder->id,
            'client_id' => $client->id,
            'invoice_date' => '2026-11-24',
            'status' => InvoiceStatus::Issued,
            'invoice_type' => InvoiceType::Full,
            'subtotal' => 10000,
            'tax_amount' => 0,
            'grand_total' => 10000,
            'paid_amount' => 0,
            'balance_due' => 10000,
            'created_by' => $accounts->id,
            'updated_by' => $accounts->id,
        ]);
        $invoice->save();

        $receipt = new Receipt([
            'receipt_number' => 'REC-2026-0005',
            'invoice_id' => $invoice->id,
            'client_id' => $client->id,
            'work_order_id' => $workOrder->id,
            'receipt_date' => '2026-11-24',
            'amount' => 4000,
            'payment_mode' => PaymentMode::Cheque,
            'received_by' => $accounts->id,
            'created_by' => $accounts->id,
        ]);
        $receipt->save();
        $invoice->recalculatePayments();

        // Trying to delete invoice fails
        $this->actingAs($accounts, 'staff')
            ->delete(route('staff.invoices.destroy', $invoice))
            ->assertSessionHasErrors('invoice');

        $this->assertDatabaseHas('invoices', ['id' => $invoice->id]);

        // Hard-deleting a receipt is blocked by ReceiptPolicy (no silent financial deletion)
        $this->actingAs($accounts, 'staff')
            ->delete(route('staff.receipts.destroy', $receipt))
            ->assertForbidden();

        $this->assertDatabaseHas('receipts', ['id' => $receipt->id]);

        $invoice->refresh();
        $this->assertEquals(4000, $invoice->paid_amount);
        $this->assertEquals(6000, $invoice->balance_due);
        $this->assertSame(InvoiceStatus::PartiallyPaid, $invoice->status);

        // An unlinked invoice (without receipts) can still be deleted
        $unlinkedInvoice = new Invoice([
            'invoice_number' => 'INV-2026-0002-B',
            'work_order_id' => $workOrder->id,
            'client_id' => $client->id,
            'invoice_date' => '2026-11-24',
            'status' => InvoiceStatus::Issued,
            'invoice_type' => InvoiceType::Full,
            'subtotal' => 5000,
            'tax_amount' => 0,
            'grand_total' => 5000,
            'paid_amount' => 0,
            'balance_due' => 5000,
            'created_by' => $accounts->id,
            'updated_by' => $accounts->id,
        ]);
        $unlinkedInvoice->save();

        $this->actingAs($accounts, 'staff')
            ->delete(route('staff.invoices.destroy', $unlinkedInvoice))
            ->assertRedirect(route('staff.invoices.index'));

        $this->assertDatabaseMissing('invoices', ['id' => $unlinkedInvoice->id]);
    }

    public function test_invoice_pdf_view_renders_correctly(): void
    {
        $accounts = $this->makeUser('accounts');
        [$workOrder, $client] = $this->workOrderForBilling();

        $invoice = new Invoice([
            'invoice_number' => 'INV-2026-0003',
            'work_order_id' => $workOrder->id,
            'client_id' => $client->id,
            'invoice_date' => '2026-11-24',
            'status' => InvoiceStatus::Issued,
            'invoice_type' => InvoiceType::Full,
            'subtotal' => 15000,
            'tax_amount' => 2700,
            'grand_total' => 17700,
            'paid_amount' => 0,
            'balance_due' => 17700,
            'created_by' => $accounts->id,
            'updated_by' => $accounts->id,
        ]);
        $invoice->save();

        $this->actingAs($accounts, 'staff')
            ->get(route('staff.invoices.pdf', $invoice))
            ->assertOk()
            ->assertSee($invoice->invoice_number)
            ->assertSee('17,700');
    }

    /**
     * @return array{0: WorkOrder, 1: Client}
     */
    private function workOrderForBilling(): array
    {
        $client = Client::factory()->create();
        $unit = IndustryUnit::factory()->for($client)->create(['industry_category' => 'chemical']);
        $service = Service::factory()->create();
        $service->industries()->create(['industry_category' => 'chemical']);

        $enquiry = Enquiry::factory()->create([
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $service->id,
        ]);

        $workOrder = WorkOrder::factory()->create([
            'enquiry_id' => $enquiry->id,
            'client_id' => $client->id,
            'industry_unit_id' => $unit->id,
            'service_id' => $service->id,
            'status' => WorkOrderStatus::Active,
        ]);

        return [$workOrder, $client];
    }
}
